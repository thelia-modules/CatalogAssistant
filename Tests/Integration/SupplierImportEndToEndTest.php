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

use CatalogAssistant\Fingerprint\FingerprintRepository;
use CatalogAssistant\Import\ImportLauncher;
use CatalogAssistant\Import\SimulationCreations;
use CatalogAssistant\Merge\DepositMerger;
use CatalogAssistant\Merge\ReaderFactoryWorkSourceOpener;
use CatalogAssistant\Merge\WorkFileBuilder;
use CatalogAssistant\Merge\WorkFileStore;
use CatalogAssistant\Merge\WorkTable;
use CatalogAssistant\Profile\ProfileGenerator;
use CatalogAssistant\Sheet\Review\SheetCorrection;
use CatalogAssistant\Sheet\SheetStateRepository;
use CatalogAssistant\Sheet\SheetStatus;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CatalogAssistant\Tests\TemporaryDirectory;
use CatalogAssistant\Tests\Unit\Supplier\SupplierModelDefinitionTest;
use CatalogAssistant\Writing\ShopLanguages;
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
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Domain\Catalog\Product\ProductFacade;
use Thelia\Model\Brand;
use Thelia\Model\Lang;
use Thelia\Model\Map\ProductTableMap;
use Thelia\Model\ProductI18nQuery;
use Thelia\Model\ProductPriceQuery;
use Thelia\Model\ProductQuery;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Test\IntegrationTestCase;

/**
 * The example supplier model, from the two files of a deposit to the products of the shop: the deposit is
 * merged into a work file, the profile of the model imports it, and what an administrator corrected by hand
 * survives the next import.
 */
final class SupplierImportEndToEndTest extends IntegrationTestCase
{
    use TemporaryDirectory {
        tearDown as private removeTemporaryDirectory;
    }

    private const TARIFF_HEADER = 'Référence;Désignation;Famille;Marque;Prix achat HT;Stock;Poids (g);EAN;Taille;Descriptif';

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

    /**
     * The example model, read from CSV files (it names a workbook) and writing its texts in the default language of the shop.
     */
    private function model(bool $workbook = false, array $extraColumns = []): SupplierModelDefinition
    {
        $model = SupplierModelDefinitionTest::example();

        if (!$workbook) {
            $model['files'][0]['pattern'] = 'acme_tarif_*.csv';
            $model['files'][0]['sheet'] = null;
        }

        $profile = json_decode(str_replace('fr_FR', Lang::getDefaultLanguage()->getLocale(), (string) json_encode($model['profile'])), true, 32, \JSON_THROW_ON_ERROR);
        $profile['columns']['Descriptif'] = ['field' => 'description', 'locale' => Lang::getDefaultLanguage()->getLocale()];
        $profile['columns'] += $extraColumns;
        $model['profile'] = $profile;

        return (new SupplierModelRepository())->save(SupplierModelDefinition::fromArray($model));
    }

    /**
     * @param array<string, string> $prices the purchase price of a reference, as the supplier writes it
     *
     * @return list<string> the two files of a deposit
     */
    private function deposit(string $tag, string $description = 'Jet helmet in ABS', array $prices = []): array
    {
        $line = static fn (string $reference, string $price, string $size, string $family = 'CASQUES JET'): string => implode(';', [$reference, 'CASQUE JET ABS', $family, 'Acme', $prices[$reference] ?? $price, '5', '1250', '', $size, $description]);

        return [
            $this->writeFile("acme_tarif_$tag.csv", implode("\n", [
                self::TARIFF_HEADER,
                $line('CA-100-S', '40,00', 'S'),
                $line('CA-100-M', '40,00', 'M'),
                $line('CA-100-L', '42,00', 'L'),
                $line('CA-900-S', '3,00', 'S', 'PIECES DETACHEES'),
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

    /**
     * The tariff as the supplier ships it: a workbook whose prices and weights are numeric cells, next to the features file.
     *
     * @return list<string>
     */
    private function workbookDeposit(string $tag): array
    {
        $path = $this->directory()."/acme_tarif_$tag.xlsx";
        $writer = new Writer();
        $writer->openToFile($path);
        $writer->getCurrentSheet()->setName('Tarif');
        $writer->addRow(Row::fromValues(explode(';', self::TARIFF_HEADER)));

        foreach ([['CA-100-S', 41.25, 5, 125.0, 'S'], ['CA-100-M', 40.0, 5, 1250.5, 'M']] as [$reference, $price, $stock, $weight, $size]) {
            $writer->addRow(new Row([
                Cell::fromValue($reference), Cell::fromValue('CASQUE JET ABS'), Cell::fromValue('CASQUES JET'), Cell::fromValue('Acme'),
                Cell::fromValue($price), Cell::fromValue($stock), Cell::fromValue($weight), Cell::fromValue(''), Cell::fromValue($size), Cell::fromValue('Jet helmet in ABS'),
            ]));
        }

        $writer->close();

        return [$path, $this->deposit($tag)[1]];
    }

    private function launcher(): ImportLauncher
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
     */
    private function import(SupplierModelDefinition $model, array $deposit, bool $dryRun): CsvImporterJob
    {
        $table = new WorkTable();
        $work = (new WorkFileBuilder(new DepositMerger($table, new ReaderFactoryWorkSourceOpener(new ReaderFactory())), $table, new WorkFileStore($this->directory())))->build($model, $deposit);

        $job = $this->launcher()->launch($model, $work->path, $dryRun)['job'];
        static::getContainer()->get(CatalogImportRunner::class)->run($job);
        $job->reload();

        return $job;
    }

    /**
     * @return list<CsvImporterJobRow>
     */
    private function lines(CsvImporterJob $job, string $outcome): array
    {
        return CsvImporterJobRowQuery::create()->filterByJobId($job->getId())->filterByOutcome($outcome)->orderByLineNumber()->find()->getData();
    }

    private function product(): ?\Thelia\Model\Product
    {
        $product = ProductQuery::create()->findOneByRef('CA-100');
        $product?->setLocale(Lang::getDefaultLanguage()->getLocale());

        return $product;
    }

    private function priceOf(string $reference): string
    {
        return (string) (float) ProductPriceQuery::create()->filterByProductSaleElementsId(ProductSaleElementsQuery::create()->findOneByRef($reference)->getId())->findOne()->getPrice();
    }

    public function testTheSimulationOfTheExampleModelEndsWithoutErrorAndWritesNothing(): void
    {
        $job = $this->import($model = $this->model(), $this->deposit('a'), true);

        self::assertSame('done', $job->getStatus(), (string) $job->getError());
        self::assertSame(1, $job->getDryRun());
        self::assertSame([], $this->lines($job, 'failed'));
        self::assertSame(3, $job->getCreatedRows());
        self::assertSame(1, $job->getSkippedRows());
        self::assertNull($this->product());
        self::assertSame('Family not sold', json_decode((string) $this->lines($job, 'skipped')[0]->getMessage(), true)['parameters']['%reason']);
    }

    public function testTheReportOfTheSimulationTellsEachThingTheImportWillCreateOnce(): void
    {
        $job = $this->import($this->model(), $this->deposit('a'), true);

        $creations = (new SimulationCreations())->ofJob((int) $job->getId());

        self::assertSame(\count($creations['items']), $creations['total']);
        self::assertContains(['kind' => 'brand', 'name' => 'Acme'], $creations['items']);
        self::assertContains('attribute', array_column($creations['items'], 'kind'));
        self::assertContains('attribute value', array_column($creations['items'], 'kind'));
        self::assertSame($creations['items'], array_values(array_unique($creations['items'], \SORT_REGULAR)));
    }

    public function testTheImportCreatesTheProductMarksItsSheetAndKeepsTheFingerprintsOfWhatItWrote(): void
    {
        $job = $this->import($this->model(), $this->deposit('a'), false);

        self::assertSame('done', $job->getStatus(), (string) $job->getError());
        self::assertSame(3, $job->getCreatedRows());

        $product = $this->product();
        self::assertNotNull($product);
        self::assertSame(3, ProductSaleElementsQuery::create()->filterByProductId($product->getId())->count());
        self::assertSame('72.9', $this->priceOf('CA-100-S'));
        self::assertSame('75.9', $this->priceOf('CA-100-L'));
        self::assertSame(SheetStatus::Imported, (new SheetStateRepository())->statusOf($product->getId()));

        $locale = Lang::getDefaultLanguage()->getLocale();
        $fingerprints = new FingerprintRepository();

        foreach ([['title', null], ['description', null], ['category', null], ['feature', 'Couleur'], ['feature', 'Matière']] as [$field, $name]) {
            self::assertNotNull($fingerprints->find($product->getId(), null, $field, $name, 'category' === $field ? null : $locale), "$field $name");
        }
    }

    public function testADescriptionCorrectedByHandSurvivesTheNextImportWhileTheOtherFieldsFollowTheFile(): void
    {
        $model = $this->model();
        $this->import($model, $this->deposit('a'), false);
        $product = $this->product();
        $locale = Lang::getDefaultLanguage()->getLocale();

        ProductI18nQuery::create()->filterById($product->getId())->filterByLocale($locale)->findOne()->setDescription('Corrected by hand')->save();

        $job = $this->import($model, $this->deposit('b', 'Jet helmet, new text', ['CA-100-L' => '45,00']), false);

        self::assertSame('done', $job->getStatus(), (string) $job->getError());
        self::assertSame(1, $job->getUpdatedRows());
        self::assertSame(2, $job->getUnchangedRows());
        self::assertSame('Corrected by hand', $this->product()->getDescription(), 'the correction is kept');
        self::assertSame('81.9', $this->priceOf('CA-100-L'), 'the price follows the file');

        $warnings = array_map(static fn ($line): string => (string) $line->getMessage(), $this->lines($job, 'warning'));
        self::assertCount(3, array_filter($warnings, static fn (string $warning): bool => str_contains($warning, 'The field %field was kept') && str_contains($warning, 'manually edited')), 'each line of the product reads the refusal');
    }

    public function testATextWrittenBeforeAnyImportSurvivesAndAnEmptyOneFollowsTheFile(): void
    {
        $model = $this->model();
        $this->import($model, $this->deposit('a'), false);
        $product = $this->product();
        $locale = Lang::getDefaultLanguage()->getLocale();
        // as for a sheet the shop held before the module knew the supplier: no fingerprint
        \CatalogAssistant\Model\FingerprintQuery::create()->filterByProductId($product->getId())->delete();
        ProductI18nQuery::create()->filterById($product->getId())->filterByLocale($locale)->findOne()->setDescription('Cuir pleine fleur, cousu main')->save();
        ProductTableMap::clearInstancePool();

        foreach ([true, false] as $dryRun) {
            $job = $this->import($model, $this->deposit($dryRun ? 'b' : 'c', 'Blouson cuir'), $dryRun);

            self::assertSame('done', $job->getStatus(), (string) $job->getError());
            $warnings = array_map(static fn ($line): string => (string) $line->getMessage(), $this->lines($job, 'warning'));
            self::assertCount(3, array_filter($warnings, static fn (string $warning): bool => str_contains($warning, '"%field":"description') && str_contains($warning, 'already filled in the shop')), 'each line of the product says it');
        }

        ProductI18nQuery::create()->filterById($product->getId())->filterByLocale($locale)->findOne()->reload();
        self::assertSame('Cuir pleine fleur, cousu main', $this->product()->getDescription());
        self::assertNull((new FingerprintRepository())->find($product->getId(), null, 'description', null, $locale));

        ProductI18nQuery::create()->filterById($product->getId())->filterByLocale($locale)->findOne()->setDescription('')->save();
        ProductTableMap::clearInstancePool();

        foreach (['d' => 'Blouson cuir', 'e' => 'Blouson cuir doublé'] as $tag => $description) {
            $job = $this->import($model, $this->deposit($tag, $description), false);

            self::assertSame([], $this->lines($job, 'warning'), 'the empty field is filled, then follows the file');
            \Thelia\Model\Map\ProductI18nTableMap::clearInstancePool();
            ProductTableMap::clearInstancePool();
            self::assertStringContainsString($description, (string) $this->product()->getDescription());
        }
    }

    private function correction(): SheetCorrection
    {
        $container = static::getContainer();

        return new SheetCorrection($container->get(ProductFacade::class), new SheetStateRepository(), new SupplierModelRepository(), new ShopLanguages(), $container->get(EventDispatcherInterface::class));
    }

    /**
     * @return list<string> a deposit whose tariff names a template for the products
     */
    private function templatedDeposit(string $tag, string $template): array
    {
        $line = static fn (string $reference, string $size): string => implode(';', [$reference, 'CASQUE JET ABS', 'CASQUES JET', 'Acme', '40,00', '5', '1250', '', $size, 'Jet helmet in ABS', $template]);

        $features = $this->deposit($tag)[1];

        return [
            $this->writeFile("acme_tarif_$tag.csv", implode("\n", [self::TARIFF_HEADER.';Gabarit', $line('CA-100-S', 'S'), $line('CA-100-M', 'M')])."\n"),
            $features,
        ];
    }

    private function brandOf(int $productId): ?int
    {
        ProductTableMap::clearInstancePool();

        return ProductQuery::create()->findPk($productId)->getBrandId();
    }

    private function keptWarnings(CsvImporterJob $job, string $field): int
    {
        return \count(array_filter(
            array_map(static fn ($line): string => (string) $line->getMessage(), $this->lines($job, 'warning')),
            static fn (string $warning): bool => str_contains($warning, 'The field %field was kept') && str_contains($warning, '"%field":"'.$field.'"') && str_contains($warning, 'manually edited'),
        ));
    }

    public function testABrandCorrectedByHandSurvivesTheNextImportAndAFileThatDidNotChangeRaisesNoAlert(): void
    {
        $model = $this->model();
        $this->import($model, $this->deposit('a'), false);
        $product = $this->product();
        $imported = $this->brandOf($product->getId());
        self::assertNotNull($imported);
        self::assertNotNull((new FingerprintRepository())->find($product->getId(), null, 'brand', null, null), 'the import keeps the fingerprint of the brand it wrote');

        $unchanged = $this->import($model, $this->deposit('b'), false);

        self::assertSame('done', $unchanged->getStatus(), (string) $unchanged->getError());
        self::assertSame([], $this->lines($unchanged, 'warning'), 'nothing was corrected: nothing is refused');
        self::assertSame($imported, $this->brandOf($product->getId()));

        $corrected = (new Brand())->setVisible(1)->setLocale('fr_FR')->setTitle('Corrected brand');
        $corrected->save();
        $this->correction()->brand($product->getId(), $corrected->getId());

        $job = $this->import($model, $this->deposit('c'), false);

        self::assertSame('done', $job->getStatus(), (string) $job->getError());
        self::assertSame($corrected->getId(), $this->brandOf($product->getId()), 'the correction is kept');
        self::assertGreaterThan(0, $this->keptWarnings($job, 'brand'));
    }

    public function testAProductTakenOutOfItsTemplateByHandStaysOutAndAFileThatDidNotChangeRaisesNoAlert(): void
    {
        $model = $this->model(false, ['Gabarit' => ['field' => 'template']]);
        $this->import($model, $this->templatedDeposit('a', 'Helmets'), false);
        $product = $this->product();
        ProductTableMap::clearInstancePool();
        $template = ProductQuery::create()->findPk($product->getId())->getTemplateId();
        self::assertNotNull($template);
        self::assertNotNull((new FingerprintRepository())->find($product->getId(), null, 'template', null, null), 'the import keeps the fingerprint of the template it wrote');

        $unchanged = $this->import($model, $this->templatedDeposit('b', 'Helmets'), false);

        self::assertSame('done', $unchanged->getStatus(), (string) $unchanged->getError());
        self::assertSame([], $this->lines($unchanged, 'warning'));

        $this->correction()->template($product->getId(), null);
        ProductTableMap::clearInstancePool();
        self::assertNull(ProductQuery::create()->findPk($product->getId())->getTemplateId());

        $job = $this->import($model, $this->templatedDeposit('c', 'Helmets'), false);

        self::assertSame('done', $job->getStatus(), (string) $job->getError());
        ProductTableMap::clearInstancePool();
        self::assertNull(ProductQuery::create()->findPk($product->getId())->getTemplateId(), 'the correction is kept');
        self::assertGreaterThan(0, $this->keptWarnings($job, 'template'));
    }

    public function testADescriptionNobodyTouchedFollowsTheFile(): void
    {
        $model = $this->model();
        $this->import($model, $this->deposit('a'), false);

        $job = $this->import($model, $this->deposit('b', 'Jet helmet, new text'), false);

        self::assertSame('done', $job->getStatus(), (string) $job->getError());
        self::assertSame(1, $job->getUpdatedRows());
        self::assertStringContainsString('Jet helmet, new text', (string) $this->product()->getDescription());
        self::assertSame([], $this->lines($job, 'warning'));
    }

    public function testTheExampleModelImportsItsWorkbookWithNumericCellsAndTheDecimalCommaOfTheModel(): void
    {
        $job = $this->import($this->model(true), $this->workbookDeposit('a'), false);

        self::assertSame('done', $job->getStatus(), (string) $job->getError());
        self::assertSame([], $this->lines($job, 'failed'));
        self::assertSame(2, $job->getCreatedRows());
        self::assertSame('74.9', $this->priceOf('CA-100-S'), '41.25 x 1.8 = 74.25, ending 0.90');
        self::assertSame('72.9', $this->priceOf('CA-100-M'));
        self::assertEqualsWithDelta(0.125, (float) ProductSaleElementsQuery::create()->findOneByRef('CA-100-S')->getWeight(), 0.0000001, '125 g are 0.125 kg');
        self::assertEqualsWithDelta(1.2505, (float) ProductSaleElementsQuery::create()->findOneByRef('CA-100-M')->getWeight(), 0.0000001);
    }

    public function testTheSheetsAnImportOfTheModelCreatesAreOfflineAndASheetAlreadyOnlineStaysOnline(): void
    {
        $model = $this->model();
        $this->import($model, $this->deposit('a'), false);
        $product = $this->product();

        ProductTableMap::clearInstancePool();
        self::assertSame(0, ProductQuery::create()->findPk($product->getId())->getVisible(), 'created offline');

        ProductQuery::create()->filterById($product->getId())->update(['Visible' => 1]);
        ProductTableMap::clearInstancePool();
        $this->import($model, $this->deposit('b', 'Jet helmet, new text'), false);

        ProductTableMap::clearInstancePool();
        self::assertSame(1, ProductQuery::create()->findPk($product->getId())->getVisible(), 'an update leaves it online');
    }

    public function testTheWorkFileIsRemovedOnceTheJobHasItsOwnCopy(): void
    {
        $table = new WorkTable();
        $model = $this->model();
        $work = (new WorkFileBuilder(new DepositMerger($table, new ReaderFactoryWorkSourceOpener(new ReaderFactory())), $table, new WorkFileStore($this->directory())))->build($model, $this->deposit('a'));

        $job = $this->launcher()->launch($model, $work->path, true)['job'];

        self::assertFileDoesNotExist($work->path);
        self::assertFileExists($job->getSourcePath());
    }
}
