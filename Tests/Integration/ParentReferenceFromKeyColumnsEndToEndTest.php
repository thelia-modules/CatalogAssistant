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
use CatalogAssistant\Merge\DepositMerger;
use CatalogAssistant\Merge\ReaderFactoryWorkSourceOpener;
use CatalogAssistant\Merge\WorkFileBuilder;
use CatalogAssistant\Merge\WorkFileStore;
use CatalogAssistant\Merge\WorkTable;
use CatalogAssistant\Profile\ProfileGenerator;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CatalogAssistant\Tests\TemporaryDirectory;
use CatalogAssistant\Tests\Unit\Supplier\SupplierModelDefinitionTest;
use CsvImporter\Admin\ImageArchiveExtractor;
use CsvImporter\Admin\UploadStore;
use CsvImporter\Import\CatalogImportRunner;
use CsvImporter\Job\ImportJobRepository;
use CsvImporter\Mapping\Grouping;
use CsvImporter\Mapping\MappingValidator;
use CsvImporter\Model\CsvImporterJob;
use CsvImporter\Model\CsvImporterJobRowQuery;
use CsvImporter\Parsing\NumberParser;
use CsvImporter\Profile\ProfileRepository;
use CsvImporter\Reader\ReaderFactory;
use CsvImporter\Rule\RuleSetFactory;
use Thelia\Model\CategoryQuery;
use Thelia\Model\Lang;
use Thelia\Model\ProductQuery;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Test\IntegrationTestCase;

/**
 * A model that gathers the lines into products by key columns and gives the category of a product by its parent
 * reference: the work file carries that reference, so the real import reads the dictionary.
 */
final class ParentReferenceFromKeyColumnsEndToEndTest extends IntegrationTestCase
{
    use TemporaryDirectory {
        tearDown as private removeTemporaryDirectory;
    }

    private const HEADER = 'Référence;Désignation;MODELE;DECOR;Marque;Prix achat HT;Stock;Poids (g);EAN;Taille;Descriptif';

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

    private function grouping(): Grouping
    {
        return new Grouping(null, ['MODELE', 'DECOR'], 'MD-');
    }

    private function parentOf(string $model, string $decor): string
    {
        return (string) $this->grouping()->parentReferenceOf(['MODELE' => $model, 'DECOR' => $decor]);
    }

    private function model(bool $withReferenceColumn = false): SupplierModelDefinition
    {
        $data = SupplierModelDefinitionTest::example();
        $data['files'] = [$data['files'][0]];
        $data['files'][0]['pattern'] = 'acme_tarif_*.csv';
        $data['files'][0]['sheet'] = null;
        $data['dictionaries']['features'] = [];
        $data['dictionaries']['families'] = [];
        $data['dictionaries']['references'] = [
            $this->parentOf('Alpha', 'Noir') => 'Helmets zz > Black zz',
            $this->parentOf('Alpha', 'Rouge') => 'Helmets zz > Red zz',
        ];
        $data['defaultCategory'] = 'Other zz';

        $profile = $data['profile'];
        unset($profile['columns']['Famille'], $profile['columns']['REF_PARENT'], $profile['columns']['Couleur'], $profile['columns']['Matière']);
        $profile['columns']['Descriptif'] = ['field' => 'description', 'locale' => 'fr_FR'];
        $profile['rules'] = array_values(array_filter($profile['rules'], static fn (array $rule): bool => !\in_array($rule['column'], ['Famille', 'REF'], true)));
        $profile['grouping'] = ['keyColumns' => ['MODELE', 'DECOR'], 'prefix' => 'MD-'];

        if ($withReferenceColumn) {
            $profile['columns']['Parent'] = ['field' => 'product_reference'];
        }

        $data['profile'] = json_decode(str_replace('fr_FR', Lang::getDefaultLanguage()->getLocale(), (string) json_encode($profile)), true, 32, \JSON_THROW_ON_ERROR);

        return (new SupplierModelRepository())->save(SupplierModelDefinition::fromArray($data));
    }

    private function file(): string
    {
        $line = static fn (string $reference, string $model, string $decor, string $size): string => implode(';', [$reference, 'CASQUE '.$model, $model, $decor, 'Acme', '40,00', '5', '1250', '', $size, 'Helmet']);

        return $this->writeFile('acme_tarif_a.csv', implode("\n", [
            self::HEADER,
            $line('AL-NO-S', 'Alpha', 'Noir', 'S'),
            $line('AL-NO-M', 'Alpha', 'Noir', 'M'),
            $line('AL-RO-S', 'Alpha', 'Rouge', 'S'),
            $line('BE-NO-M', 'Beta', 'Noir', 'M'),
        ])."\n");
    }

    /**
     * @param list<string>|null $workColumns the columns the profile is told the work file has
     */
    private function import(SupplierModelDefinition $model, ?array $workColumns = null, ?string $path = null): CsvImporterJob
    {
        $table = new WorkTable();
        $work = (new WorkFileBuilder(new DepositMerger($table, new ReaderFactoryWorkSourceOpener(new ReaderFactory())), $table, new WorkFileStore($this->directory())))->build($model, [$path ?? $this->file()]);
        $launcher = new ImportLauncher(
            new ProfileGenerator(new MappingValidator(), new RuleSetFactory(new NumberParser())),
            new ProfileRepository(),
            new ImportJobRepository(),
            new RecordingJobStarter(),
            new SupplierModelRepository(),
            new UploadStore($this->directory().'/project', new ImageArchiveExtractor()),
        );

        $job = $launcher->launch($model, $work->path, false, null, $workColumns)['job'];
        static::getContainer()->get(CatalogImportRunner::class)->run($job);
        $job->reload();

        return $job;
    }

    /**
     * @return list<string> the titles of the category of the product and of those above it, the leaf first
     */
    private function categoryPathOf(string $reference): array
    {
        $product = ProductQuery::create()->findOneByRef($reference);
        self::assertNotNull($product, "the product $reference is created");

        $titles = [];
        $category = CategoryQuery::create()->findPk($product->getDefaultCategoryId());

        while (null !== $category) {
            $titles[] = $category->setLocale(Lang::getDefaultLanguage()->getLocale())->getTitle();
            $category = $category->getParent() > 0 ? CategoryQuery::create()->findPk($category->getParent()) : null;
        }

        return $titles;
    }

    private function assertNoFailure(CsvImporterJob $job): void
    {
        self::assertSame('done', $job->getStatus(), (string) $job->getError());
        self::assertSame([], CsvImporterJobRowQuery::create()->filterByJobId($job->getId())->filterByOutcome('failed')->find()->getData());
    }

    public function testEachProductGoesInTheCategoryOfItsParentReferenceAndTheCombinationsStayOnTheirProduct(): void
    {
        $job = $this->import($this->model());

        $this->assertNoFailure($job);
        self::assertSame(4, $job->getCreatedRows());
        self::assertSame(3, ProductQuery::create()->filterByRef([$this->parentOf('Alpha', 'Noir'), $this->parentOf('Alpha', 'Rouge'), $this->parentOf('Beta', 'Noir')])->count(), 'one product per pair of key values, named as the grouping names it');
        self::assertSame(['Black zz', 'Helmets zz'], $this->categoryPathOf($this->parentOf('Alpha', 'Noir')));
        self::assertSame(['Red zz', 'Helmets zz'], $this->categoryPathOf($this->parentOf('Alpha', 'Rouge')));
        self::assertSame(['Other zz'], $this->categoryPathOf($this->parentOf('Beta', 'Noir')), 'a parent reference the dictionary does not know gets the default category');

        $black = ProductQuery::create()->findOneByRef($this->parentOf('Alpha', 'Noir'));
        self::assertSame(['AL-NO-M', 'AL-NO-S'], array_map(static fn ($saleElement): string => $saleElement->getRef(), ProductSaleElementsQuery::create()->filterByProductId($black->getId())->orderByRef()->find()->getData()));
    }

    public function testTheNextImportCreatesNoProductWhenTheCatalogWasImportedWithTheReferenceTheImporterComputed(): void
    {
        $model = $this->model();
        $withoutTheColumn = ['REF', 'Désignation', 'MODELE', 'DECOR', 'Marque', 'Prix achat HT', 'Stock', 'Poids (g)', 'EAN', 'Taille', 'Descriptif'];

        $first = $this->import($model, $withoutTheColumn);

        $this->assertNoFailure($first);
        self::assertSame(4, $first->getCreatedRows());
        $ids = ProductQuery::create()->filterByRef([$this->parentOf('Alpha', 'Noir'), $this->parentOf('Alpha', 'Rouge'), $this->parentOf('Beta', 'Noir')])->orderByRef()->select('Id')->find()->toArray();
        self::assertCount(3, $ids);

        $second = $this->import($model);

        $this->assertNoFailure($second);
        self::assertSame(0, $second->getCreatedRows(), 'no product and no combination is created again');
        self::assertSame($ids, ProductQuery::create()->filterByRef([$this->parentOf('Alpha', 'Noir'), $this->parentOf('Alpha', 'Rouge'), $this->parentOf('Beta', 'Noir')])->orderByRef()->select('Id')->find()->toArray());
        self::assertSame(4, ProductSaleElementsQuery::create()->filterByProductId($ids)->count());
        self::assertSame(['Red zz', 'Helmets zz'], $this->categoryPathOf($this->parentOf('Alpha', 'Rouge')), 'the category the dictionary gives is applied to the products that already exist');
    }

    public function testALineWithoutKeyValuesJoinsTheProductOfItsReferenceColumnAndTheNextImportCreatesNothing(): void
    {
        $model = $this->model(true);
        $line = static fn (string $reference, string $model, string $decor, string $parent, string $size = 'M'): string => implode(';', [$reference, 'CASQUE '.$reference, $model, $decor, 'Acme', '40,00', '5', '1250', '', $size, 'Helmet', $parent]);
        $path = $this->writeFile('acme_tarif_b.csv', implode("\n", [
            self::HEADER.';Parent',
            $line('AL-NO-S', 'Alpha', 'Noir', ''),
            $line('LOOSE-1', '', '', 'PX-1', 'S'),
            $line('LOOSE-2', '', '', 'PX-1'),
        ])."\n");

        $first = $this->import($model, null, $path);

        $this->assertNoFailure($first);
        self::assertSame(3, $first->getCreatedRows());
        $product = ProductQuery::create()->findOneByRef('PX-1');
        self::assertNotNull($product, 'the reference column of the file names the product');
        self::assertSame(['LOOSE-1', 'LOOSE-2'], array_map(static fn ($saleElement): string => $saleElement->getRef(), ProductSaleElementsQuery::create()->filterByProductId($product->getId())->orderByRef()->find()->getData()));
        self::assertNull(ProductQuery::create()->findOneByRef('LOOSE-1'));

        $second = $this->import($model, null, $path);

        $this->assertNoFailure($second);
        self::assertSame(0, $second->getCreatedRows());
        self::assertSame(1, ProductQuery::create()->filterByRef('PX-1')->count());
    }
}
