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

namespace CatalogAssistant\Tests\Integration;

use CatalogAssistant\Import\ImportLauncher;
use CatalogAssistant\Profile\ProfileGenerator;
use CatalogAssistant\Supplier\InvalidSupplierModel;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CatalogAssistant\Tests\TemporaryDirectory;
use CatalogAssistant\Tests\Unit\Supplier\SupplierModelDefinitionTest;
use CsvImporter\Admin\ImageArchiveExtractor;
use CsvImporter\Admin\UploadRefused;
use CsvImporter\Admin\UploadStore;
use CsvImporter\Job\ImportJobRepository;
use CsvImporter\Job\JobStatus;
use CsvImporter\Mapping\ImportMapping;
use CsvImporter\Mapping\MappingValidator;
use CsvImporter\Model\CsvImporterJob;
use CsvImporter\Model\CsvImporterJobQuery;
use CsvImporter\Model\CsvImporterProfileQuery;
use CsvImporter\Parsing\NumberParser;
use CsvImporter\Profile\ImportProfile;
use CsvImporter\Profile\ProfileRepository;
use CsvImporter\Rule\RuleSetFactory;
use Propel\Runtime\Propel;
use Thelia\Test\IntegrationTestCase;

final class ImportLauncherTest extends IntegrationTestCase
{
    use TemporaryDirectory {
        tearDown as private removeTemporaryDirectory;
    }

    protected function tearDown(): void
    {
        if (null !== $this->temporaryDirectory && is_dir($this->temporaryDirectory.'/project')) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->temporaryDirectory.'/project', \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
                $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }

            rmdir($this->temporaryDirectory.'/project');
        }

        $this->removeTemporaryDirectory();
    }

    private function uploads(): UploadStore
    {
        return new UploadStore($this->directory().'/project', new ImageArchiveExtractor());
    }

    private function workFile(string $name = 'work.csv'): string
    {
        return $this->writeFile($name, "REF;Designation\nA1;Chair\n");
    }

    private function launcher(RecordingJobStarter $starter): ImportLauncher
    {
        return new ImportLauncher(
            new ProfileGenerator(new MappingValidator(), new RuleSetFactory(new NumberParser())),
            new ProfileRepository(),
            new ImportJobRepository(),
            $starter,
            new SupplierModelRepository(),
            $this->uploads(),
        );
    }

    private function savedModel(): SupplierModelDefinition
    {
        return (new SupplierModelRepository())->save(SupplierModelDefinition::fromArray(SupplierModelDefinitionTest::example()));
    }

    public function testTheWorkFileIsImportedByTheProfileOfTheModelThroughTheServicesOfCsvImporter(): void
    {
        $starter = new RecordingJobStarter();
        $model = $this->savedModel();

        $launched = $this->launcher($starter)->launch($model, $work = $this->workFile('0123456789abcdef.csv'), false, 7);

        self::assertTrue($launched['started']);
        self::assertSame([$launched['job']], $starter->started);
        self::assertSame(JobStatus::Queued->value, $launched['job']->getStatus());
        self::assertNotSame($work, $launched['job']->getSourcePath(), 'the job reads a copy the import screens own');
        self::assertTrue($this->uploads()->owns($launched['job']->getSourcePath()));
        self::assertSame("REF;Designation\nA1;Chair\n", file_get_contents($launched['job']->getSourcePath()));
        self::assertSame('0123456789abcdef.csv', $launched['job']->getSourceName());
        self::assertSame(0, $launched['job']->getDryRun());
        self::assertSame(7, $launched['job']->getAdminId());

        $profile = (new ProfileRepository())->find($launched['job']->getProfileId());
        self::assertSame('Catalog assistant: Acme Distribution', $profile->name);
        self::assertSame(';', $profile->delimiter);
        self::assertSame('UTF-8', $profile->encoding);
        self::assertSame(',', $profile->decimalSeparator);
        self::assertSame($profile->id, (new SupplierModelRepository())->find($model->id)->profileId, 'the model remembers its profile');
    }

    public function testASimulationIsAJobMarkedAsSuch(): void
    {
        $launched = $this->launcher(new RecordingJobStarter())->launch($this->savedModel(), $this->workFile('a.csv'), true);

        self::assertSame(1, $launched['job']->getDryRun());
    }

    public function testLaunchingAgainReusesTheProfileTheModelIsLinkedToAndNeverOneFoundByName(): void
    {
        $starter = new RecordingJobStarter();
        $launcher = $this->launcher($starter);
        $first = $launcher->launch($this->savedModel(), $this->workFile('a.csv'), true);
        $second = $launcher->launch((new SupplierModelRepository())->findByName('Acme Distribution'), $this->workFile('b.csv'), true);

        self::assertSame($first['job']->getProfileId(), $second['job']->getProfileId());

        $homonym = (new ProfileRepository())->save(new ImportProfile(null, 'Catalog assistant: Beta Distribution', ';', 'UTF-8', null, ImportMapping::fromJson('{"REF":{"field":"reference"}}')));
        $beta = SupplierModelDefinitionTest::example();
        $beta['name'] = 'Beta Distribution';
        $third = $launcher->launch((new SupplierModelRepository())->save(SupplierModelDefinition::fromArray($beta)), $this->workFile('c.csv'), true);

        self::assertNotSame($homonym->id, $third['job']->getProfileId(), 'a manual profile of the same name is not taken over');
        self::assertSame('Catalog assistant: Beta Distribution (2)', (new ProfileRepository())->find($third['job']->getProfileId())->name);
        self::assertSame(['REF'], (new ProfileRepository())->find($homonym->id)->mapping->headers(), 'the manual profile is left as it was');
    }

    public function testTheWorkFileIsRemovedOnceTheJobIsCreatedAndKeptWhenTheLaunchFailsBefore(): void
    {
        $model = $this->savedModel();
        $launched = $this->launcher(new RecordingJobStarter())->launch($model, $work = $this->workFile('a.csv'), false);

        self::assertFileDoesNotExist($work);
        self::assertFileExists($launched['job']->getSourcePath(), 'the staged copy stays for the job');

        $refused = $this->workFile('b.csv');

        try {
            $this->launcher(new RecordingJobStarter())->launch($model, $refused, false, null, ['REF']);
            self::fail('The work file lacks columns');
        } catch (InvalidSupplierModel) {
        }

        self::assertFileExists($refused, 'the work file is left for another attempt');
    }

    public function testAModelWhoseProfileCarriesASuffixedNameIsLaunchedAgainUnderTheSameName(): void
    {
        $manual = (new ProfileRepository())->save(new ImportProfile(null, 'Catalog assistant: Beta Distribution', ';', 'UTF-8', null, ImportMapping::fromJson('{"REF":{"field":"reference"}}')));
        $beta = SupplierModelDefinitionTest::example();
        $beta['name'] = 'Beta Distribution';
        $model = (new SupplierModelRepository())->save(SupplierModelDefinition::fromArray($beta));
        $launcher = $this->launcher(new RecordingJobStarter());
        $profiles = [];

        foreach (['a.csv', 'b.csv', 'c.csv'] as $name) {
            $launched = $launcher->launch((new SupplierModelRepository())->find($model->id), $this->workFile($name), true);
            $profiles[] = $launched['job']->getProfileId();
        }

        self::assertSame([$profiles[0], $profiles[0], $profiles[0]], $profiles);
        self::assertNotSame($manual->id, $profiles[0]);
        self::assertSame('Catalog assistant: Beta Distribution (2)', (new ProfileRepository())->find($profiles[0])->name, 'the linked profile is never renamed');
        self::assertSame('Catalog assistant: Beta Distribution', (new ProfileRepository())->find($manual->id)->name);
    }

    public function testAModelWhoseProfileWasDeletedGetsANewProfileUnderAFreeName(): void
    {
        $launcher = $this->launcher(new RecordingJobStarter());
        $first = $launcher->launch($this->savedModel(), $this->workFile('a.csv'), true);
        Propel::getConnection()->exec('UPDATE csv_importer_job SET profile_id = NULL WHERE id = '.(int) $first['job']->getId());
        CsvImporterProfileQuery::create()->filterById($first['job']->getProfileId())->delete();
        (new ProfileRepository())->save(new ImportProfile(null, 'Catalog assistant: Acme Distribution', ';', 'UTF-8', null, ImportMapping::fromJson('{"REF":{"field":"reference"}}')));

        $second = $launcher->launch((new SupplierModelRepository())->findByName('Acme Distribution'), $this->workFile('b.csv'), true);
        $third = $launcher->launch((new SupplierModelRepository())->findByName('Acme Distribution'), $this->workFile('c.csv'), true);

        self::assertSame('Catalog assistant: Acme Distribution (2)', (new ProfileRepository())->find($second['job']->getProfileId())->name);
        self::assertSame($second['job']->getProfileId(), $third['job']->getProfileId());
    }

    public function testAFailureAfterTheStagingIsAReadableModelErrorAndLeavesTheWorkFileAndNoCopy(): void
    {
        $work = $this->workFile('a.csv');

        try {
            $this->launcher(new RecordingJobStarter())->launch($this->savedModel(), $work, false, 4_000_000_000);
            self::fail('The administrator id does not fit the job');
        } catch (InvalidSupplierModel $refused) {
            self::assertStringContainsString('could not be prepared', $refused->getMessage());
            self::assertStringNotContainsString('SQLSTATE', $refused->getMessage(), 'the detail of the database is for the log');
            self::assertStringNotContainsString('admin_id', $refused->getMessage());
        }

        self::assertFileExists($work);
        self::assertSame([], glob($this->directory().'/project/var/csv-importer/uploads/*') ?: []);
    }

    public function testARuleThatFailsOnTheFirstLinesOfTheWorkFileRefusesTheLaunchWithAReadableReason(): void
    {
        $header = 'REF;Désignation;Famille;Marque;Prix achat HT;Stock;Poids (g);EAN;Taille;Couleur;Matière';
        $work = $this->writeFile('bad.csv', "$header\nA1-S;CASQUE;CASQUES JET;Acme;not a price;5;1250;;S;NR;ABS\n");
        $starter = new RecordingJobStarter();
        $profiles = \count((new ProfileRepository())->all());

        try {
            $this->launcher($starter)->launch($this->savedModel(), $work, false);
            self::fail('The coefficient rule cannot read the price');
        } catch (InvalidSupplierModel $refused) {
            self::assertStringContainsString('Sample line 1', $refused->getMessage());
        }

        self::assertSame([], $starter->started);
        self::assertCount($profiles, (new ProfileRepository())->all());
    }

    public function testOnlyTheFirstTwentyLinesAreTried(): void
    {
        $header = 'REF;Désignation;Famille;Marque;Prix achat HT;Stock;Poids (g);EAN;Taille;Couleur;Matière';
        $lines = [];

        for ($line = 1; $line <= 20; ++$line) {
            $lines[] = "A$line-S;CASQUE;CASQUES JET;Acme;10,00;5;1250;;S;NR;ABS";
        }

        $lines[] = 'A21-S;CASQUE;CASQUES JET;Acme;not a price;5;1250;;S;NR;ABS';
        $launched = $this->launcher(new RecordingJobStarter())->launch($this->savedModel(), $this->writeFile('long.csv', $header."\n".implode("\n", $lines)."\n"), true);

        self::assertNotNull($launched['job']->getId());
    }

    public function testAJobTheQueueCouldNotTakeStaysQueuedAndIsReported(): void
    {
        $launched = $this->launcher(new RecordingJobStarter(false))->launch($this->savedModel(), $this->workFile('a.csv'), false);

        self::assertFalse($launched['started']);
        self::assertSame(JobStatus::Queued->value, $launched['job']->getStatus());
    }

    public function testAProfileNamingAColumnTheWorkFileLacksCreatesNeitherProfileNorJob(): void
    {
        $model = $this->savedModel();
        $starter = new RecordingJobStarter();
        $profiles = \count((new ProfileRepository())->all());

        try {
            $this->launcher($starter)->launch($model, $this->workFile('a.csv'), false, null, ['REF', 'Désignation']);
            self::fail('The work file lacks columns');
        } catch (InvalidSupplierModel) {
        }

        self::assertSame([], $starter->started);
        self::assertCount($profiles, (new ProfileRepository())->all());
    }

    public function testAWorkFileTheImportRefusesCreatesNeitherProfileNorJob(): void
    {
        $model = $this->savedModel();
        $starter = new RecordingJobStarter();
        $profiles = \count((new ProfileRepository())->all());

        try {
            $this->launcher($starter)->launch($model, $this->directory().'/missing.csv', false);
            self::fail('The work file does not exist');
        } catch (UploadRefused) {
        }

        self::assertSame([], $starter->started);
        self::assertCount($profiles, (new ProfileRepository())->all());
        self::assertSame([], glob($this->directory().'/project/var/csv-importer/uploads/*') ?: []);
    }

    public function testAJobThatCouldNotBeRecordedIsEndedAndNeverStarted(): void
    {
        $starter = new RecordingJobStarter();
        $created = null;

        try {
            $this->launcher($starter)->launch($this->savedModel(), $this->workFile('a.csv'), false, null, null, static function (CsvImporterJob $job) use (&$created): void {
                $created = $job;

                throw new \RuntimeException('The deposit could not be written');
            });
            self::fail('The failure goes up');
        } catch (\RuntimeException) {
        }

        self::assertSame([], $starter->started);
        self::assertSame(JobStatus::Failed->value, CsvImporterJobQuery::create()->findPk($created->getId())->getStatus());
    }

    /**
     * The category of each product is a rule of the profile: a supplier of thousands of references makes a large one.
     */
    public function testTheProfileOfAModelOfThousandsOfReferencesIsSavedWhole(): void
    {
        $column = Propel::getConnection()->prepare('SELECT `DATA_TYPE` FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = \'csv_importer_profile\' AND `COLUMN_NAME` = \'mapping\'');
        $column->execute();

        if ('text' === $column->fetchColumn()) {
            self::markTestSkipped('CsvImporter holds a mapping of 64 KB at most before its version 2.1.1');
        }

        $data = SupplierModelDefinitionTest::example();
        $data['dictionaries']['references'] = [];

        foreach ($data['profile']['columns'] as $column => $target) {
            if ('category' === $target['field']) {
                unset($data['profile']['columns'][$column]);
            }
        }

        for ($reference = 1; $reference <= 3000; ++$reference) {
            $data['dictionaries']['references'][\sprintf('REF-%06d', $reference)] = 'Casques > Modulables';
        }

        $model = (new SupplierModelRepository())->save(SupplierModelDefinition::fromArray($data));

        $launched = $this->launcher(new RecordingJobStarter())->launch($model, $this->workFile('large.csv'), true);

        $stored = CsvImporterProfileQuery::create()->findPk($launched['job']->getProfileId())->getMapping();
        self::assertGreaterThan(65535, \strlen($stored));
        $maps = array_filter((new ProfileRepository())->find($launched['job']->getProfileId())->mapping->rules, static fn (array $rule): bool => isset($rule['values']['REF-003000']));
        self::assertCount(1, $maps, 'the profile is read back whole');
    }
}
