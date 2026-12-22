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

use CatalogAssistant\Analysis\Run\AnalysisRunRepository;
use CatalogAssistant\Deposit\Deposit;
use CatalogAssistant\Deposit\DepositRefused;
use CatalogAssistant\Deposit\DepositRepository;
use CatalogAssistant\Deposit\Run\DepositImportLauncher;
use CatalogAssistant\Deposit\Run\ImportRunProgress;
use CatalogAssistant\Deposit\Run\ImportRunRepository;
use CatalogAssistant\Import\ImportLauncher;
use CatalogAssistant\Profile\ProfileGenerator;
use CatalogAssistant\Supplier\ModelInUse;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CatalogAssistant\Tests\Integration\RecordingJobStarter;
use CatalogAssistant\Tests\Integration\Writing\RecordingBus;
use CatalogAssistant\Tests\Unit\Supplier\SupplierModelDefinitionTest;
use CsvImporter\Admin\ImageArchiveExtractor;
use CsvImporter\Admin\JobStarter;
use CsvImporter\Admin\UploadStore;
use CsvImporter\Job\ImportJobRepository;
use CsvImporter\Job\JobStatus;
use CsvImporter\Mapping\MappingValidator;
use CsvImporter\Model\CsvImporterJob;
use CsvImporter\Model\CsvImporterJobQuery;
use CsvImporter\Parsing\NumberParser;
use CsvImporter\Profile\ProfileRepository;
use CsvImporter\Rule\RuleSetFactory;
use Propel\Runtime\Propel;
use Thelia\Model\Lang;

/**
 * What protects a deposit and its supplier model while a simulation or an import is prepared, and what gives them back.
 */
final class DepositImportGuardTest extends DepositTestCase
{
    use PreparesImports;

    private const TARIFF = "Référence;Désignation;Famille;Marque;Prix achat HT;Stock;Poids (g);EAN;Taille;Descriptif\nCA-100-S;CASQUE JET ABS;CASQUES JET;Acme;40,00;5;1250;;S;Jet helmet\n";
    private const FEATURES = "Référence;Caractéristique;Valeur\nCA-100-S;Couleur;NR\nCA-100-S;Matière;ABS\n";

    private function model(): SupplierModelDefinition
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
        return $this->store()->store([$this->upload('acme_tarif_2026.csv', self::TARIFF), $this->upload('acme_caracteristiques_2026.csv', self::FEATURES)], ($model ?? $this->model())->id, null, 3);
    }

    private function fresh(Deposit $deposit): Deposit
    {
        return (new DepositRepository())->find($deposit->id);
    }

    private function progress(int $runId): ImportRunProgress
    {
        return (new ImportRunRepository())->progress($runId);
    }

    private function loseTheWorkerOf(int $runId): void
    {
        self::assertNotNull((new ImportRunRepository())->claim($runId));
        Propel::getConnection()->prepare('UPDATE `catalog_assistant_import_run` SET `heartbeat_at` = ? WHERE `id` = ?')->execute([(new \DateTimeImmutable('-11 minutes'))->format('Y-m-d H:i:s'), $runId]);
    }

    private function simulated(): Deposit
    {
        $deposit = $this->deposited();
        $this->prepare(true, $deposit->id, 3)['job']->setStatus(JobStatus::Done->value)->setCreatedRows(1)->save();

        return $this->fresh($deposit);
    }

    private function refusal(callable $action): string
    {
        try {
            $action();
        } catch (DepositRefused $refused) {
            return $refused->getMessage();
        }

        self::fail('A refusal was expected');
    }

    private function importLauncher(): ImportLauncher
    {
        return new ImportLauncher(
            new ProfileGenerator(new MappingValidator(), new RuleSetFactory(new NumberParser())),
            new ProfileRepository(),
            new ImportJobRepository(),
            new RecordingJobStarter(),
            new SupplierModelRepository(),
            new UploadStore($this->projectDirectory(), new ImageArchiveExtractor()),
        );
    }

    private function workFile(): string
    {
        $path = $this->directory().'/work-'.bin2hex(random_bytes(4)).'.csv';
        file_put_contents($path, "REF;Designation\nA1;Chair\n");

        return $path;
    }

    public function testAModelIsNeitherChangedNorDeletedWhileOneOfItsDepositsIsPrepared(): void
    {
        $model = $this->model();
        $deposit = $this->deposited($model);
        $asked = $this->launcher()->simulate($deposit->id, 3);
        $models = new SupplierModelRepository();
        $refused = 0;

        foreach (['waits', 'runs'] as $state) {
            if ('runs' === $state) {
                self::assertNotNull((new ImportRunRepository())->claim($asked->runId));
            }

            foreach ([static fn () => $models->changeWhenIdle($model->id, static fn (SupplierModelDefinition $current): SupplierModelDefinition => $current), static fn () => $models->delete($model->id)] as $action) {
                try {
                    $action();
                    self::fail('The model is in use while its deposit '.$state);
                } catch (ModelInUse) {
                    ++$refused;
                }
            }
        }

        self::assertSame(4, $refused);

        Propel::getConnection()->prepare('UPDATE `catalog_assistant_import_run` SET `heartbeat_at` = ? WHERE `id` = ?')->execute([(new \DateTimeImmutable('-11 minutes'))->format('Y-m-d H:i:s'), $asked->runId]);
        $models->delete($model->id);
        self::assertNull($models->find($model->id), 'a lost worker holds nothing');
    }

    public function testTheLaunchOnlyLinksTheProfileAndKeepsWhatWasChangedSinceTheModelWasRead(): void
    {
        $models = new SupplierModelRepository();
        $read = $this->model();
        $models->save($read->withChanges(['instruction' => 'Keep the brand names']));

        $job = $this->importLauncher()->launch($read, $this->workFile(), true)['job'];

        $kept = $models->find($read->id);
        self::assertSame('Keep the brand names', $kept->instruction);
        self::assertSame($job->getProfileId(), $kept->profileId);
    }

    public function testTheLaunchNeverBringsBackAModelDeletedSinceItWasRead(): void
    {
        $models = new SupplierModelRepository();
        $read = $this->model();
        $models->delete($read->id);

        $this->importLauncher()->launch($read, $this->workFile(), true);

        self::assertSame([], $models->all());
    }

    public function testAPreparationTakenForLostHoldsNoFileAnyMore(): void
    {
        $deposit = $this->deposited();
        $asked = $this->launcher()->simulate($deposit->id, 3);
        $this->loseTheWorkerOf($asked->runId);

        self::assertFalse((new DepositRepository())->filesAreBeingRead($deposit->id), 'the mark is the one of the lost worker');
        self::assertFalse((new DepositRepository())->filesAreLocked($deposit->id));
        (new AnalysisRunRepository())->create($deposit->id, 'fr_FR', 3);
    }

    public function testAPreparationThatWaitsIsCancelledAndGivesTheDepositBack(): void
    {
        $deposit = $this->simulated();
        $previous = $deposit->importJobId;
        $bus = new RecordingBus();
        $asked = $this->launcher($bus)->import($deposit->id, 3);

        $this->launcher()->cancel($asked->runId);

        self::assertSame('cancelled', $this->progress($asked->runId)->status);
        self::assertSame($previous, $this->fresh($deposit)->importJobId);
        self::assertFalse($this->fresh($deposit)->importStarting);
        self::assertFalse((new DepositRepository())->filesAreBeingRead($deposit->id));
        self::assertFalse((new DepositRepository())->isBusy($deposit->id), 'the purge may take it again');

        $jobs = CsvImporterJobQuery::create()->count();
        $this->runner()->run($asked->runId);
        self::assertSame($jobs, CsvImporterJobQuery::create()->count(), 'its message, should it come, does nothing');
        self::assertSame('queued', $this->launcher()->import($deposit->id, 3)->status);
    }

    public function testAPreparationAWorkerTookIsNotCancelled(): void
    {
        $deposit = $this->simulated();
        $asked = $this->launcher()->import($deposit->id, 3);
        self::assertNotNull((new ImportRunRepository())->claim($asked->runId));

        self::assertSame(DepositImportLauncher::NOT_CANCELLABLE, $this->refusal(fn () => $this->launcher()->cancel($asked->runId)));
        self::assertSame('running', $this->progress($asked->runId)->status);
        self::assertTrue($this->fresh($deposit)->importStarting);
        self::assertTrue((new DepositRepository())->filesAreBeingRead($deposit->id));
    }

    /**
     * A worker killed while the job is handed over writes nothing more: the deposit already knows the job.
     */
    public function testTheDepositKnowsTheJobBeforeItIsHandedOverSoAKilledWorkerNeverAllowsASecondImport(): void
    {
        $seen = [];
        $deposit = $this->deposited();
        $starter = new class(function (CsvImporterJob $job) use ($deposit, &$seen): void {
            $seen[] = [(int) $job->getId(), (int) $this->columnOf($deposit->id, 1 === (int) $job->getDryRun() ? 'simulation_job_id' : 'import_job_id')];
        }) implements JobStarter {
            public function __construct(private \Closure $look)
            {
            }

            public function start(CsvImporterJob $job): bool
            {
                ($this->look)($job);

                return true;
            }
        };

        $bus = new RecordingBus();
        $this->launcher($bus)->simulate($deposit->id, 3);
        $this->runner($starter)->run($bus->messages[0]->runId);
        CsvImporterJobQuery::create()->findPk($this->fresh($deposit)->simulationJobId)->setStatus(JobStatus::Done->value)->setCreatedRows(1)->save();

        $bus = new RecordingBus();
        $asked = $this->launcher($bus)->import($deposit->id, 3);
        $this->runner($starter)->run($asked->runId);

        self::assertCount(2, $seen);

        foreach ($seen as [$job, $recorded]) {
            self::assertSame($job, $recorded);
        }

        // As a worker killed there leaves it: the preparation still says it runs, and beats no more
        Propel::getConnection()->prepare('UPDATE `catalog_assistant_import_run` SET `status` = \'running\', `heartbeat_at` = ? WHERE `id` = ?')->execute([(new \DateTimeImmutable('-11 minutes'))->format('Y-m-d H:i:s'), $asked->runId]);

        self::assertSame(DepositImportLauncher::ALREADY_STARTED, $this->refusal(fn () => $this->launcher()->import($deposit->id, 3)));
    }

    public function testAJobThatNothingTookIsEndedAndTheImportCanBeAskedAgain(): void
    {
        $deposit = $this->simulated();
        $bus = new RecordingBus();
        $asked = $this->launcher($bus)->import($deposit->id, 3);
        $failing = new class implements JobStarter {
            public function start(CsvImporterJob $job): bool
            {
                throw new \RuntimeException('nothing takes it');
            }
        };

        try {
            $this->runner($failing)->run($asked->runId);
            self::fail('The starter fails');
        } catch (\RuntimeException $failure) {
            self::assertSame('nothing takes it', $failure->getMessage());
        }

        self::assertSame(JobStatus::Failed->value, CsvImporterJobQuery::create()->findPk($this->fresh($deposit)->importJobId)->getStatus());
        self::assertSame('queued', $this->launcher()->import($deposit->id, 3)->status);
    }

    private function columnOf(int $depositId, string $column): mixed
    {
        $statement = Propel::getConnection()->prepare('SELECT `'.$column.'` FROM `catalog_assistant_deposit` WHERE `id` = ?');
        $statement->execute([$depositId]);

        return $statement->fetchColumn();
    }
}
