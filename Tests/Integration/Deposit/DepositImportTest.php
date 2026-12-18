<?php

declare(strict_types=1);

/*
 * This file is part of the Thelia package.
 * http://www.thelia.net
 *
 * (c) OpenStudio <info@thelia.net>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace CatalogAssistant\Tests\Integration\Deposit;

use CatalogAssistant\Deposit\Deposit;
use CatalogAssistant\Deposit\DepositImport;
use CatalogAssistant\Deposit\DepositRefused;
use CatalogAssistant\Deposit\DepositRepository;
use CatalogAssistant\Import\ImportLauncher;
use CatalogAssistant\Merge\DepositMerger;
use CatalogAssistant\Merge\ReaderFactoryWorkSourceOpener;
use CatalogAssistant\Merge\WorkFileBuilder;
use CatalogAssistant\Merge\WorkFileStore;
use CatalogAssistant\Merge\WorkTable;
use CatalogAssistant\Profile\ProfileGenerator;
use CatalogAssistant\Supplier\InvalidSupplierModel;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CatalogAssistant\Tests\Integration\RecordingJobStarter;
use CatalogAssistant\Tests\Unit\Supplier\SupplierModelDefinitionTest;
use CsvImporter\Admin\ImageArchiveExtractor;
use CsvImporter\Admin\JobStarter;
use CsvImporter\Admin\UploadStore;
use CsvImporter\Image\ImagePass;
use CsvImporter\Job\ImportJobRepository;
use CsvImporter\Job\JobStatus;
use CsvImporter\Mapping\MappingValidator;
use CsvImporter\Model\CsvImporterJob;
use CsvImporter\Model\CsvImporterJobQuery;
use CsvImporter\Parsing\NumberParser;
use CsvImporter\Profile\ProfileRepository;
use CsvImporter\Reader\ReaderFactory;
use CsvImporter\Report\ReportMessage;
use CsvImporter\Rule\RuleSetFactory;
use Thelia\Model\Lang;

final class DepositImportTest extends DepositTestCase
{
    private const TARIFF = "Référence;Désignation;Famille;Marque;Prix achat HT;Stock;Poids (g);EAN;Taille;Descriptif\nCA-100-S;CASQUE JET ABS;CASQUES JET;Acme;40,00;5;1250;;S;Jet helmet\nCA-100-M;CASQUE JET ABS;CASQUES JET;Acme;40,00;5;1250;;M;Jet helmet\n";
    private const FEATURES = "Référence;Caractéristique;Valeur\nCA-100-S;Couleur;NR\nCA-100-M;Couleur;NR\nCA-100-S;Matière;ABS\n";

    private RecordingJobStarter $starter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->starter = new RecordingJobStarter();
    }

    /**
     * The example model, read from CSV files (it names a workbook) and writing in the default language of the shop.
     */
    protected function savedModel(): SupplierModelDefinition
    {
        $model = SupplierModelDefinitionTest::example();
        $model['files'][0]['pattern'] = 'acme_tarif_*.csv';
        $model['files'][0]['sheet'] = null;
        $locale = Lang::getDefaultLanguage()->getLocale();
        $profile = json_decode(str_replace('fr_FR', $locale, (string) json_encode($model['profile'])), true, 32, \JSON_THROW_ON_ERROR);
        $profile['columns']['Descriptif'] = ['field' => 'description', 'locale' => $locale];
        $model['profile'] = $profile;

        return (new SupplierModelRepository())->save(SupplierModelDefinition::fromArray($model));
    }

    private function deposited(?SupplierModelDefinition $model = null): Deposit
    {
        return $this->store()->store([
            $this->upload('acme_tarif_2026.csv', self::TARIFF),
            $this->upload('acme_caracteristiques_2026.csv', self::FEATURES),
        ], ($model ?? $this->savedModel())->id, null, 3);
    }

    private function importer(?JobStarter $starter = null): DepositImport
    {
        $table = new WorkTable();
        $models = new SupplierModelRepository();

        return new DepositImport(
            new DepositRepository(),
            $models,
            new WorkFileBuilder(new DepositMerger($table, new ReaderFactoryWorkSourceOpener(new ReaderFactory())), $table, new WorkFileStore($this->directory())),
            new ImportLauncher(
                new ProfileGenerator(new MappingValidator(), new RuleSetFactory(new NumberParser())),
                new ProfileRepository(),
                new ImportJobRepository(),
                $starter ?? $this->starter,
                $models,
                new UploadStore($this->projectDirectory(), new ImageArchiveExtractor()),
            ),
            new ImportJobRepository(),
        );
    }

    private function finish(CsvImporterJob $job, JobStatus $status = JobStatus::Done, int $created = 1): void
    {
        $job->setStatus($status->value)->setCreatedRows($created)->save();
    }

    private function assertRefused(string $message, callable $action): void
    {
        $started = \count($this->starter->started);

        try {
            $action();
            self::fail('The import should be refused');
        } catch (DepositRefused $refused) {
            self::assertSame($message, $refused->getMessage());
        }

        self::assertSame($started, \count($this->starter->started), 'no job was started');
    }

    private function simulated(Deposit $deposit, JobStatus $status = JobStatus::Done): CsvImporterJob
    {
        $job = $this->importer()->simulate($deposit->id, 3)['job'];
        $this->finish($job, $status);

        return $job;
    }

    private function fresh(Deposit $deposit): Deposit
    {
        return (new DepositRepository())->find($deposit->id);
    }

    public function testASimulationIsADryRunOfTheMergedFilesAndRemembersWhatItSaw(): void
    {
        $model = $this->savedModel();
        $deposit = $this->deposited($model);

        $launched = $this->importer()->simulate($deposit->id, 3);

        self::assertTrue($launched['started']);
        self::assertSame([$launched['job']], $this->starter->started);
        self::assertSame(1, $launched['job']->getDryRun());
        self::assertSame(3, $launched['job']->getAdminId());
        self::assertSame(JobStatus::Queued->value, $launched['job']->getStatus());
        self::assertStringContainsString('CA-100-S', (string) file_get_contents($launched['job']->getSourcePath()));

        $recorded = $this->fresh($deposit);
        self::assertSame($launched['job']->getId(), $recorded->simulationJobId);
        self::assertNotNull($recorded->simulatedAt);
        self::assertNull($recorded->importJobId);
        self::assertFalse((new DepositRepository())->filesAreBeingRead($deposit->id), 'the mark of the merge is given back, the simulation keeps the files shut');
        self::assertTrue((new DepositRepository())->filesAreLocked($deposit->id));

        $hashes = hash_file('sha256', $deposit->files[0]->path).hash_file('sha256', $deposit->files[1]->path);
        $expected = hash('sha256', $hashes.json_encode((new SupplierModelRepository())->find($model->id)->toArray(), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_PRESERVE_ZERO_FRACTION));
        self::assertSame($expected, $recorded->simulationFingerprint);

        foreach ($deposit->files as $file) {
            self::assertFileExists($file->path, 'the files stay for the import that follows');
        }

        self::assertSame([], glob($this->directory().'/var/catalog-assistant/work/*') ?: [], 'the work file was consumed by the launch');
    }

    public function testWorkbooksAddedToADepositAreMergedWithTheOnesDepositedFirst(): void
    {
        $data = SupplierModelDefinitionTest::example();
        $data['files'][0]['pattern'] = 'acme_tarif_*.csv';
        $data['files'][0]['sheet'] = null;
        $data['files'][1]['pattern'] = 'acme_caracteristiques_*.xlsx';
        $data['files'][1]['sheet'] = 'Tarif';
        $locale = Lang::getDefaultLanguage()->getLocale();
        $data['profile'] = json_decode(str_replace('fr_FR', $locale, (string) json_encode($data['profile'])), true, 32, \JSON_THROW_ON_ERROR);
        $data['profile']['columns']['Descriptif'] = ['field' => 'description', 'locale' => $locale];
        $model = (new SupplierModelRepository())->save(SupplierModelDefinition::fromArray($data));

        $tariff = "Référence;Désignation;Famille;Marque;Prix achat HT;Stock;Poids (g);EAN;Taille;Descriptif\n";

        foreach (range(1, 5) as $number) {
            $tariff .= "CA-$number-S;CASQUE JET ABS $number;CASQUES JET;Acme;40,00;5;1250;;S;Jet helmet\n";
        }

        $workbook = fn (int $number) => $this->workbookUpload("acme_caracteristiques_$number.xlsx", [['Référence', 'Caractéristique', 'Valeur'], ["CA-$number-S", 'Couleur', "Shade $number"], ["CA-$number-S", 'Matière', "Fibre $number"]]);
        $deposit = $this->store()->store([$this->upload('acme_tarif_2026.csv', $tariff), $workbook(1), $workbook(2), $workbook(3)], $model->id, null, 3);
        $deposit = $this->store()->add($deposit->id, [$workbook(4), $workbook(5)]);

        self::assertCount(6, $deposit->files);

        $workFile = (string) file_get_contents($this->importer()->simulate($deposit->id, 3)['job']->getSourcePath());

        foreach (range(1, 5) as $number) {
            self::assertStringContainsString("Shade $number", $workFile, "the workbook $number is in the work file");
        }

        $this->assertRefused('Files can no longer be added to this deposit.', fn () => $this->store()->add($deposit->id, [$workbook(6)]));
        self::assertCount(6, $this->fresh($deposit)->files);
    }

    public function testTheNamesTheMerchantGaveTheFilesChooseTheFilesOfTheModelNotTheNamesOnDisk(): void
    {
        $deposit = $this->store()->store([
            $this->upload('acme_caracteristiques_2026.csv', self::FEATURES),
            $this->upload('acme_tarif_2026.csv', self::TARIFF),
        ], $this->savedModel()->id, null, null);

        self::assertDoesNotMatchRegularExpression('/acme/', implode('', $deposit->paths()));
        self::assertStringContainsString('CA-100-M', (string) file_get_contents($this->importer()->simulate($deposit->id, null)['job']->getSourcePath()));
    }

    public function testADepositThatMatchesNoFileOfTheModelCannotBeSimulatedAndLeavesNoWorkFile(): void
    {
        $deposit = $this->store()->store([$this->upload('other.csv', self::TARIFF)], $this->savedModel()->id, null, null);

        try {
            $this->importer()->simulate($deposit->id, null);
            self::fail('No file matches the model');
        } catch (InvalidSupplierModel) {
            self::assertNull($this->fresh($deposit)->simulationJobId);
            self::assertSame([], $this->starter->started);
        }
    }

    public function testASimulationTheProfileRefusesLeavesNoWorkFileNoJobAndNoTraceInTheDeposit(): void
    {
        $deposit = $this->store()->store([
            $this->upload('acme_tarif_2026.csv', self::TARIFF),
            $this->upload('acme_caracteristiques_2026.csv', "Référence;Caractéristique;Valeur\nCA-100-S;Couleur;NR\n"),
        ], $this->savedModel()->id, null, null);

        try {
            $this->importer()->simulate($deposit->id, null);
            self::fail('The profile names a column the work file does not hold');
        } catch (InvalidSupplierModel $refused) {
            self::assertStringContainsString('Matière', $refused->getMessage());
        }

        self::assertSame([], glob($this->directory().'/var/catalog-assistant/work/*') ?: []);
        self::assertSame([], $this->starter->started);
        self::assertSame(0, CsvImporterJobQuery::create()->count());
        self::assertNull($this->fresh($deposit)->simulationJobId);
    }

    public function testSimulatingNeedsASupplierModelAndADepositThatExists(): void
    {
        $deposit = $this->store()->store([$this->upload('acme_tarif_2026.csv', self::TARIFF)], null, 'New supplier', null);

        try {
            $this->importer()->simulate($deposit->id, null);
            self::fail('A deposit for a new supplier has no model yet');
        } catch (InvalidSupplierModel) {
            self::assertNull($this->fresh($deposit)->simulationJobId);
        }

        $this->assertRefused('The deposit does not exist or was removed', fn () => $this->importer()->simulate(999999, null));
        $this->assertRefused('The deposit does not exist or was removed', fn () => $this->importer()->import(999999, null));
    }

    public function testWithoutASimulationTheImportIsRefused(): void
    {
        $deposit = $this->deposited();

        $this->assertRefused('This deposit has not been simulated: simulate it first', fn () => $this->importer()->import($deposit->id, 3));
        self::assertNull($this->fresh($deposit)->importJobId);
    }

    public function testASimulationThatCreatesAndUpdatesNothingIsNotImported(): void
    {
        $deposit = $this->deposited();
        $job = $this->importer()->simulate($deposit->id, 3)['job'];
        $this->finish($job, JobStatus::Done, 0);

        $this->assertRefused('The simulation creates and updates nothing: there is nothing to import', fn () => $this->importer()->import($deposit->id, 3));
    }

    public function testASimulationThatOnlyAddsImagesIsImported(): void
    {
        $deposit = $this->deposited();
        $job = $this->importer()->simulate($deposit->id, 3)['job'];
        $this->finish($job, JobStatus::Done, 0);
        (new ImportJobRepository())->addLine($job, 0, 'info', null, new ReportMessage('Images: %remote addresses would be downloaded, %refused refused', ['%remote' => '1', '%refused' => '0', ImagePass::TO_WRITE => '1']));

        $launched = $this->importer()->import($deposit->id, 3);

        self::assertTrue($launched['started'], 'the images the file gives are written by the import');
    }

    public function testASimulationThatWritesNothingIsRefusedAfterTheChecksOfTheFilesAndTheModel(): void
    {
        $deposit = $this->deposited();
        $job = $this->importer()->simulate($deposit->id, 3)['job'];
        $this->finish($job, JobStatus::Done, 0);
        $model = (new SupplierModelRepository())->find($deposit->supplierModelId);
        (new SupplierModelRepository())->save($model->withChanges(['instruction' => 'Changed after the simulation']));

        $this->assertRefused('The files or the supplier model changed since the simulation: simulate again', fn () => $this->importer()->import($deposit->id, 3));
    }

    public function testASimulationThatIsNotDoneIsNotEnough(): void
    {
        $model = $this->savedModel();

        foreach ([JobStatus::Queued, JobStatus::Running, JobStatus::Failed] as $status) {
            $deposit = $this->deposited($model);
            $this->simulated($deposit, $status);

            $this->assertRefused('The simulation is not finished, or it failed: wait for it, or simulate again', fn () => $this->importer()->import($deposit->id, 3));
        }
    }

    public function testASimulationOfTwentyFiveHoursIsTooOldAndOneOfTwentyThreeIsNot(): void
    {
        $deposit = $this->deposited();
        $job = $this->simulated($deposit);

        $job->setCreatedAt(new \DateTimeImmutable('-25 hours'))->save();
        $this->assertRefused('The simulation is too old: simulate again', fn () => $this->importer()->import($deposit->id, 3));

        $job->setCreatedAt(new \DateTimeImmutable('-23 hours'))->save();
        self::assertSame(0, $this->importer()->import($deposit->id, 3)['job']->getDryRun());
    }

    public function testAFileChangedAfterTheSimulationIsRefused(): void
    {
        $deposit = $this->deposited();
        $this->simulated($deposit);

        file_put_contents($deposit->files[0]->path, self::TARIFF."CA-999-S;CASQUE;CASQUES JET;Acme;1,00;1;1;;S;x\n");

        $this->assertRefused('The files or the supplier model changed since the simulation: simulate again', fn () => $this->importer()->import($deposit->id, 3));
    }

    public function testAFileRemovedAfterTheSimulationIsRefused(): void
    {
        $deposit = $this->deposited();
        $this->simulated($deposit);
        unlink($deposit->files[1]->path);

        $this->assertRefused('The files of the deposit are no longer available: deposit them again', fn () => $this->importer()->import($deposit->id, 3));
    }

    public function testAModelEditedAfterTheSimulationIsRefused(): void
    {
        $model = $this->savedModel();
        $deposit = $this->deposited($model);
        $this->simulated($deposit);

        (new SupplierModelRepository())->save((new SupplierModelRepository())->find($model->id)->withChanges(['instruction' => 'Write short texts']));

        $this->assertRefused('The files or the supplier model changed since the simulation: simulate again', fn () => $this->importer()->import($deposit->id, 3));
    }

    public function testASimulationRunAgainAfterTheChangeIsAcceptedAgain(): void
    {
        $model = $this->savedModel();
        $deposit = $this->deposited($model);
        $this->simulated($deposit);
        (new SupplierModelRepository())->save((new SupplierModelRepository())->find($model->id)->withChanges(['instruction' => 'Write short texts']));
        $this->simulated($deposit);

        self::assertSame(0, $this->importer()->import($deposit->id, 3)['job']->getDryRun());
    }

    public function testAnImportAfterASimulationCreatesTheRealJobAndRecordsIt(): void
    {
        $deposit = $this->deposited();
        $simulation = $this->simulated($deposit);

        $launched = $this->importer()->import($deposit->id, 4);

        self::assertTrue($launched['started']);
        self::assertSame(0, $launched['job']->getDryRun());
        self::assertSame(4, $launched['job']->getAdminId());
        self::assertSame($simulation->getProfileId(), $launched['job']->getProfileId());
        self::assertNotSame($simulation->getId(), $launched['job']->getId());
        self::assertSame($launched['job'], $this->starter->started[1]);
        self::assertStringContainsString('CA-100-M', (string) file_get_contents($launched['job']->getSourcePath()), 'the merge was made again from the files of the deposit');

        $recorded = $this->fresh($deposit);
        self::assertSame($launched['job']->getId(), $recorded->importJobId);
        self::assertFalse($recorded->importStarting);
        self::assertSame($simulation->getId(), $recorded->simulationJobId);
        self::assertSame(1, CsvImporterJobQuery::create()->filterByDryRun(0)->filterByProfileId($simulation->getProfileId())->count());
    }

    public function testAnImportCannotBeLaunchedTwice(): void
    {
        $deposit = $this->deposited();
        $this->simulated($deposit);
        $first = $this->importer()->import($deposit->id, 3);

        $this->assertRefused('The import of this deposit has already started', fn () => $this->importer()->import($deposit->id, 3));
        self::assertSame($first['job']->getId(), $this->fresh($deposit)->importJobId);

        $this->finish($first['job']);
        $this->assertRefused('The import of this deposit has already started', fn () => $this->importer()->import($deposit->id, 3));
    }

    public function testAnImportThatFailedCanBeLaunchedAgain(): void
    {
        $deposit = $this->deposited();
        $this->simulated($deposit);
        $first = $this->importer()->import($deposit->id, 3);
        $this->finish($first['job'], JobStatus::Failed);

        $second = $this->importer()->import($deposit->id, 3);

        self::assertNotSame($first['job']->getId(), $second['job']->getId());
        self::assertSame($second['job']->getId(), $this->fresh($deposit)->importJobId);
    }

    public function testAnImportThatIsBeingClaimedIsRefusedUntilItsClaimIsOld(): void
    {
        $deposit = $this->deposited();
        $this->simulated($deposit);
        self::assertTrue((new DepositRepository())->claimImport($deposit->id, null));

        $claimed = $this->fresh($deposit);
        self::assertTrue($claimed->importStarting);
        self::assertNull($claimed->importJobId);
        $this->ageClaim($deposit, '-1 minute');
        $this->assertRefused('The import of this deposit has already started', fn () => $this->importer()->import($deposit->id, 3));
        self::assertFalse((new DepositRepository())->claimImport($deposit->id, null), 'a second claim of the same state fails');

        $this->ageClaim($deposit, '-11 minutes');

        self::assertSame(0, $this->importer()->import($deposit->id, 3)['job']->getDryRun());
    }

    private function ageClaim(Deposit $deposit, string $age): void
    {
        $row = \CatalogAssistant\Model\DepositQuery::create()->findPk($deposit->id);
        $row->keepUpdateDateUnchanged();
        $row->setUpdatedAt(new \DateTimeImmutable($age))->save();
        \CatalogAssistant\Model\Map\DepositTableMap::clearInstancePool();
    }

    public function testOfTwoImportsTakingOverTheSameOldClaimOnlyOneWins(): void
    {
        $deposit = $this->deposited();
        $repository = new DepositRepository();
        self::assertTrue($repository->claimImport($deposit->id, null));

        $this->ageClaim($deposit, '-11 minutes');
        $seen = $this->fresh($deposit);

        self::assertTrue($repository->claimImport($deposit->id, null, $seen->updatedAt));
        $this->ageClaim($deposit, '-5 minutes');
        self::assertFalse($repository->claimImport($deposit->id, null, $seen->updatedAt), 'the second import saw the claim as it was before the first took it over');
    }

    public function testAnImportThatCannotBeStartedGivesTheDepositBack(): void
    {
        $deposit = $this->deposited();
        $this->simulated($deposit);
        $failing = new class implements JobStarter {
            public function start(CsvImporterJob $job): bool
            {
                throw new \RuntimeException('The queue is down');
            }
        };

        try {
            $this->importer($failing)->import($deposit->id, 3);
            self::fail('The queue is down');
        } catch (\RuntimeException $failure) {
            self::assertSame('The queue is down', $failure->getMessage());
        }

        $after = $this->fresh($deposit);
        self::assertNull($after->importJobId);
        self::assertFalse($after->importStarting);
        self::assertSame(0, $this->importer()->import($deposit->id, 3)['job']->getDryRun());
    }
}
