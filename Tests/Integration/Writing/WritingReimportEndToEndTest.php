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

namespace CatalogAssistant\Tests\Integration\Writing;

use CatalogAssistant\Import\ImportLauncher;
use CatalogAssistant\Merge\DepositMerger;
use CatalogAssistant\Merge\ReaderFactoryWorkSourceOpener;
use CatalogAssistant\Merge\WorkFileBuilder;
use CatalogAssistant\Merge\WorkFileStore;
use CatalogAssistant\Merge\WorkTable;
use CatalogAssistant\Model\WritingRunQuery;
use CatalogAssistant\Profile\ProfileGenerator;
use CatalogAssistant\Sheet\SheetStateRepository;
use CatalogAssistant\Sheet\SheetStatus;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CatalogAssistant\Supplier\WritingMode;
use CatalogAssistant\Tests\Ai\ScriptedGateway;
use CatalogAssistant\Tests\Integration\RecordingJobStarter;
use CatalogAssistant\Tests\TemporaryDirectory;
use CatalogAssistant\Tests\Unit\Supplier\SupplierModelDefinitionTest;
use CatalogAssistant\Writing\WritingSheetRepository;
use CsvImporter\Admin\ImageArchiveExtractor;
use CsvImporter\Admin\UploadStore;
use CsvImporter\Import\CatalogImportRunner;
use CsvImporter\Job\ImportJobRepository;
use CsvImporter\Mapping\MappingValidator;
use CsvImporter\Model\CsvImporterJob;
use CsvImporter\Model\CsvImporterJobRowQuery;
use CsvImporter\Parsing\NumberParser;
use CsvImporter\Profile\ProfileRepository;
use CsvImporter\Reader\ReaderFactory;
use CsvImporter\Rule\RuleSetFactory;
use Propel\Runtime\ActiveQuery\Criteria;
use Thelia\Model\Map\ProductI18nTableMap;
use Thelia\Model\ProductI18nQuery;
use Thelia\Model\ProductQuery;
use Thelia\Test\IntegrationTestCase;

/**
 * The texts the assistant wrote, through the real import of the real files: the import, the writing, the same file
 * again, the file with other data, a text corrected by hand. Nothing here is simulated: the import runner of the
 * importer reads the file, writes the product and tells the module what it did.
 */
final class WritingReimportEndToEndTest extends IntegrationTestCase
{
    use TemporaryDirectory {
        tearDown as private removeTemporaryDirectory;
    }
    use WritingFixtures;

    private const TARIFF_HEADER = 'Référence;Désignation;Famille;Marque;Prix achat HT;Stock;Poids (g);EAN;Taille;Descriptif;Date MAJ';

    protected function setUp(): void
    {
        parent::setUp();
        $this->useFrenchAndGerman();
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
        $this->forgetTheLanguages();
    }

    private function exampleModel(WritingMode $mode = WritingMode::Rewrite): SupplierModelDefinition
    {
        $data = SupplierModelDefinitionTest::example();
        $data['files'][0]['pattern'] = 'acme_tarif_*.csv';
        $data['files'][0]['sheet'] = null;
        $data['profile']['columns']['Descriptif'] = ['field' => 'description', 'locale' => 'fr_FR'];
        $data['writing']['mode'] = $mode->value;

        return (new SupplierModelRepository())->save(SupplierModelDefinition::fromArray($data));
    }

    /**
     * The example model for a supplier whose file has no family column: the category comes from the reference of the
     * product.
     */
    private function modelWithoutFamilyColumn(string $category): SupplierModelDefinition
    {
        $data = SupplierModelDefinitionTest::example();
        $data['files'][0]['pattern'] = 'acme_tarif_*.csv';
        $data['files'][0]['sheet'] = null;
        $data['profile']['columns']['Descriptif'] = ['field' => 'description', 'locale' => 'fr_FR'];
        unset($data['profile']['columns']['Famille']);
        $data['profile']['rules'] = array_values(array_filter($data['profile']['rules'], static fn (array $rule): bool => 'Famille' !== $rule['column']));
        $data['dictionaries']['families'] = [];
        $data['dictionaries']['references'] = ['CA-100' => $category];
        $data['defaultCategory'] = 'Equipment';

        return (new SupplierModelRepository())->save(SupplierModelDefinition::fromArray($data));
    }

    /**
     * @param array<string, string> $prices the purchase price of a reference, as the supplier writes it
     *
     * @return list<string> the two files of a deposit
     */
    private function deposit(string $tag, string $description = 'Jet helmet in ABS', string $updatedOn = '2026-01-01', array $prices = []): array
    {
        $line = static fn (string $reference, string $price, string $size, string $family = 'CASQUES JET'): string => implode(';', [$reference, 'CASQUE JET ABS', $family, 'Acme', $prices[$reference] ?? $price, '5', '1250', '', $size, $description, $updatedOn]);

        return [
            $this->writeFile("acme_tarif_$tag.csv", implode("\n", [
                self::TARIFF_HEADER,
                $line('CA-100-S', '40,00', 'S'),
                $line('CA-100-M', '40,00', 'M'),
                $line('CA-100-L', '42,00', 'L'),
            ])."\n"),
            $this->writeFile("acme_caracteristiques_$tag.csv", implode("\n", [
                'Référence;Caractéristique;Valeur',
                'CA-100-S;Couleur;NR',
                'CA-100-M;Couleur;NR',
                'CA-100-L;Couleur;NR',
                'CA-100-S;Matière;ABS',
                'CA-100-S;Poids interne;12',
            ])."\n"),
        ];
    }

    private function importLauncher(): ImportLauncher
    {
        return new ImportLauncher(
            new ProfileGenerator(new MappingValidator(), new RuleSetFactory(new NumberParser())),
            new ProfileRepository(),
            new ImportJobRepository(),
            new RecordingJobStarter(),
            new SupplierModelRepository(),
            new UploadStore($this->directory().'/project', new ImageArchiveExtractor()),
        );
    }

    /**
     * Merges the deposit, launches the import of the work file and runs the job it creates.
     *
     * @param list<string> $deposit
     */
    private function import(SupplierModelDefinition $model, array $deposit): CsvImporterJob
    {
        $table = new WorkTable();
        $work = (new WorkFileBuilder(new DepositMerger($table, new ReaderFactoryWorkSourceOpener(new ReaderFactory())), $table, new WorkFileStore($this->directory())))->build($model, $deposit);

        $job = $this->importLauncher()->launch($model, $work->path, false)['job'];
        static::getContainer()->get(CatalogImportRunner::class)->run($job);
        $job->reload();

        self::assertSame('done', $job->getStatus(), (string) $job->getError());

        return $job;
    }

    private function productId(): int
    {
        return ProductQuery::create()->findOneByRef('CA-100')->getId();
    }

    private function stored(int $productId): \Thelia\Model\ProductI18n
    {
        ProductI18nTableMap::clearInstancePool();

        return ProductI18nQuery::create()->filterById($productId)->filterByLocale('fr_FR')->findOne();
    }

    /**
     * Launches a writing run for the model and plays it with the answers given.
     */
    private function write(SupplierModelDefinition $model, ScriptedGateway $gateway): int
    {
        $launch = $this->launcher(new RecordingBus())->launch($model->id);
        $this->runner($gateway)->run($launch->progress->runId);

        return $launch->progress->total;
    }

    /**
     * @return list<string>
     */
    private function warnings(CsvImporterJob $job, ?bool $summary = null): array
    {
        $query = CsvImporterJobRowQuery::create()->filterByJobId($job->getId())->filterByOutcome('warning');

        if (null !== $summary) {
            $summary ? $query->filterByLineNumber(0) : $query->filterByLineNumber(0, Criteria::NOT_EQUAL);
        }

        return array_map(static fn ($line): string => (string) $line->getMessage(), $query->find()->getData());
    }

    public function testATextTheAssistantWroteSurvivesTheSameFileImportedAgainAndTheSecondImportWritesNothing(): void
    {
        $model = $this->exampleModel();
        $this->import($model, $this->deposit('a'));
        $id = $this->productId();

        $gateway = new ScriptedGateway([$this->answer([$id])]);
        self::assertSame(1, $this->write($model, $gateway));
        self::assertSame('<p>Written description '.$id.'</p>', $this->stored($id)->getDescription());

        $job = $this->import($model, $this->deposit('a'));

        $stored = $this->stored($id);
        self::assertSame('<p>Written description '.$id.'</p>', $stored->getDescription(), 'the description of the assistant is not given back to the text of the supplier');
        self::assertSame('Written title '.$id, $stored->getTitle());
        self::assertSame('Written short description '.$id, $stored->getChapo());
        self::assertSame(0, $job->getUpdatedRows());
        self::assertSame([], array_filter($this->warnings($job, false), static fn (string $warning): bool => str_contains($warning, 'written by the assistant')), 'no warning per row for a text the assistant wrote');
        self::assertCount(1, array_filter($this->warnings($job, true), static fn (string $warning): bool => str_contains($warning, 'written by the assistant')), 'one summary line says why the texts of the file were not taken');

        self::assertSame(0, $this->write($model, $gateway), 'nothing waits for a second writing');
        self::assertCount(1, $gateway->requests);
    }

    public function testAFileWhoseTextChangedPutsTheSheetBackInTheQueueAndTheNewWritingReadsTheNewText(): void
    {
        $model = $this->exampleModel();
        $this->import($model, $this->deposit('a'));
        $id = $this->productId();
        $this->write($model, new ScriptedGateway([$this->answer([$id])]));

        $this->import($model, $this->deposit('b', 'Jet helmet in carbon'));

        self::assertSame('<p>Written description '.$id.'</p>', $this->stored($id)->getDescription(), 'the import left the text alone');
        self::assertSame([$id], (new WritingSheetRepository())->waitingFor($model->id), 'the sheet waits for a new writing');

        $second = ScriptedGateway::structured(['sheets' => [[
            'id' => $id,
            'title' => 'Second title',
            'chapo' => 'Second short description',
            'description' => '<p>Second description</p>',
            'meta_title' => 'Second meta title',
            'meta_description' => 'Second meta description',
        ]]]);
        $gateway = new ScriptedGateway([$second]);

        self::assertSame(1, $this->write($model, $gateway));
        self::assertStringContainsString('Jet helmet in carbon', $gateway->requests[0]->untrustedContents[0]->content, 'the AI reads the new text of the supplier');
        self::assertSame('<p>Second description</p>', $this->stored($id)->getDescription());
        self::assertSame('Second title', $this->stored($id)->getTitle());
        self::assertSame(0, $this->write($model, new ScriptedGateway([])), 'and the queue is empty again');
    }

    public function testATextCorrectedByHandAfterTheWritingIsNeverOverwrittenNeitherByTheImportNorByTheNextWriting(): void
    {
        $model = $this->exampleModel();
        $this->import($model, $this->deposit('a'));
        $id = $this->productId();
        $this->write($model, new ScriptedGateway([$this->answer([$id])]));
        $this->stored($id)->setDescription('<p>Corrected by hand</p>')->save();

        $this->import($model, $this->deposit('a'));
        self::assertSame('<p>Corrected by hand</p>', $this->stored($id)->getDescription(), 'the same file again');

        $this->import($model, $this->deposit('b', 'Jet helmet in carbon'));
        self::assertSame('<p>Corrected by hand</p>', $this->stored($id)->getDescription(), 'a file with another text');

        $this->write($model, new ScriptedGateway([ScriptedGateway::structured(['sheets' => [[
            'id' => $id,
            'title' => 'Second title',
            'chapo' => 'Second short description',
            'description' => '<p>Second description</p>',
            'meta_title' => 'Second meta title',
            'meta_description' => 'Second meta description',
        ]]])]));

        self::assertSame('<p>Corrected by hand</p>', $this->stored($id)->getDescription(), 'the writing that follows');
        self::assertSame('Second title', $this->stored($id)->getTitle(), 'the fields nobody touched are written again');
        self::assertSame(SheetStatus::ToReview, (new SheetStateRepository())->statusOf($id));
        self::assertSame(['fr_FR.description' => 'manually edited'], (new SheetStateRepository())->reasonsOf($id));
    }

    public function testTheVerbatimModeKeepsItsWrittenTextsThroughTheSameFileAndFollowsAFileThatChanged(): void
    {
        $model = $this->exampleModel(WritingMode::Verbatim);
        $this->import($model, $this->deposit('a', '<p>Jet helmet in ABS</p>'));
        $id = $this->productId();
        $gateway = new ScriptedGateway([]);
        $this->write($model, $gateway);

        $this->import($model, $this->deposit('a', '<p>Jet helmet in ABS</p>'));
        self::assertSame('<p>Jet helmet in ABS</p>', $this->stored($id)->getDescription());
        self::assertSame(0, $this->write($model, $gateway));

        $this->import($model, $this->deposit('b', '<p>Jet helmet in carbon</p>'));
        self::assertSame('<p>Jet helmet in ABS</p>', $this->stored($id)->getDescription(), 'the import leaves it to the writing');
        self::assertSame([$id], (new WritingSheetRepository())->waitingFor($model->id));

        self::assertSame(1, $this->write($model, $gateway));
        self::assertSame('<p>Jet helmet in carbon</p>', $this->stored($id)->getDescription());
        self::assertSame([], $gateway->requests, 'no AI call in this mode');
    }

    public function testAColumnTheProfileDoesNotMapThatChangesWithAPriceWritesNothingAgain(): void
    {
        $model = $this->exampleModel();
        $this->import($model, $this->deposit('a'));
        $id = $this->productId();
        $gateway = new ScriptedGateway([$this->answer([$id])]);
        $this->write($model, $gateway);

        $job = $this->import($model, $this->deposit('b', 'Jet helmet in ABS', '2026-03-01', ['CA-100-L' => '45,00']));

        self::assertSame(1, $job->getUpdatedRows(), 'the price of one combination moved');
        self::assertSame(0, $this->write($model, $gateway), 'neither the price nor the date of update asks for a new text');
        self::assertCount(1, $gateway->requests);
        self::assertSame(0, WritingRunQuery::create()->filterByStatus('queued')->count());
    }

    public function testTheCategoryTheProfileGivesFromTheReferenceIsInTheRequestOfTheWritingAndAChangeOfCategoryPutsTheSheetBackInTheQueue(): void
    {
        $model = $this->modelWithoutFamilyColumn('Helmets > Jet');
        $this->import($model, $this->deposit('a'));
        $id = $this->productId();

        $gateway = new ScriptedGateway([$this->answer([$id]), $this->answer([$id])]);
        self::assertSame(1, $this->write($model, $gateway));
        self::assertStringContainsString('Helmets > Jet', $gateway->requests[0]->untrustedContents[0]->content, 'the file has no family column: the category of the profile is read by the writing');
        self::assertSame(0, $this->write($model, $gateway), 'nothing waits');

        $this->import($model, $this->deposit('a'));
        self::assertSame([], (new WritingSheetRepository())->waitingFor($model->id), 'the same file, the same category');

        $moved = (new SupplierModelRepository())->save($model->withChanges(['dictionaries' => ['references' => ['CA-100' => 'Helmets > Full face']] + $model->dictionaries]));
        $this->import($moved, $this->deposit('a'));

        self::assertSame([$id], (new WritingSheetRepository())->waitingFor($model->id), 'the category changed: the sheet waits for a new writing');
        self::assertSame(1, $this->write($moved, $gateway));
        self::assertStringContainsString('Helmets > Full face', $gateway->requests[1]->untrustedContents[0]->content);
    }
}
