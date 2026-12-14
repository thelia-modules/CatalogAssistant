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

namespace CatalogAssistant\Tests\Integration\Analysis;

use CatalogAssistant\Import\ImportLauncher;
use CatalogAssistant\Merge\DepositMerger;
use CatalogAssistant\Merge\ReaderFactoryWorkSourceOpener;
use CatalogAssistant\Merge\WorkFileBuilder;
use CatalogAssistant\Merge\WorkFileStore;
use CatalogAssistant\Merge\WorkTable;
use CatalogAssistant\Profile\ProfileGenerator;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CatalogAssistant\Tests\Integration\RecordingJobStarter;
use CatalogAssistant\Tests\TemporaryDirectory;
use CatalogAssistant\Tests\Unit\Supplier\SupplierModelDefinitionTest;
use CsvImporter\Admin\ImageArchiveExtractor;
use CsvImporter\Admin\UploadStore;
use CsvImporter\Import\CatalogImportRunner;
use CsvImporter\Job\ImportJobRepository;
use CsvImporter\Mapping\MappingValidator;
use CsvImporter\Model\CsvImporterJob;
use CsvImporter\Model\CsvImporterJobRowQuery;
use CsvImporter\Parsing\NumberParser;
use CsvImporter\Profile\ProfileRepository;
use CsvImporter\Rule\RuleSetFactory;
use Thelia\Model\CategoryQuery;
use Thelia\Model\Lang;
use Thelia\Model\ProductQuery;
use Thelia\Test\IntegrationTestCase;

/**
 * The category of the products, from the model to the shop: what the dictionary of references and the default
 * category of a model say is what the real import writes.
 */
final class CategoryImportEndToEndTest extends IntegrationTestCase
{
    use TemporaryDirectory {
        tearDown as private removeTemporaryDirectory;
    }

    private const HEADER_WITHOUT_FAMILY = 'Référence;Désignation;Marque;Prix achat HT;Stock;Poids (g);EAN;Taille;Descriptif';
    private const HEADER_WITH_FAMILY = 'Référence;Désignation;Famille;Marque;Prix achat HT;Stock;Poids (g);EAN;Taille;Descriptif';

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
     * The example model reduced to its price file, writing in the default language of the shop.
     *
     * @return array<string, mixed>
     */
    private function data(): array
    {
        $data = SupplierModelDefinitionTest::example();
        $data['files'] = [$data['files'][0]];
        $data['files'][0]['pattern'] = 'acme_tarif_*.csv';
        $data['files'][0]['sheet'] = null;
        unset($data['profile']['columns']['Couleur'], $data['profile']['columns']['Matière']);
        $data['dictionaries']['features'] = [];
        $data['profile'] = json_decode(str_replace('fr_FR', Lang::getDefaultLanguage()->getLocale(), (string) json_encode($data['profile'])), true, 32, \JSON_THROW_ON_ERROR);
        $data['profile']['columns']['Descriptif'] = ['field' => 'description', 'locale' => Lang::getDefaultLanguage()->getLocale()];

        return $data;
    }

    /**
     * @return array<string, mixed> the model of a supplier whose file has no family column
     */
    private function dataWithoutFamilyColumn(): array
    {
        $data = $this->data();
        unset($data['profile']['columns']['Famille']);
        $data['profile']['rules'] = array_values(array_filter($data['profile']['rules'], static fn (array $rule): bool => 'Famille' !== $rule['column']));
        $data['dictionaries']['families'] = [];
        $data['dictionaries']['references'] = ['CA-100' => 'Helmets zz > Jet zz', 'CA-300' => 'Gloves zz'];
        $data['defaultCategory'] = 'Other zz';

        return $data;
    }

    private function import(array $data, string $content): CsvImporterJob
    {
        $model = (new SupplierModelRepository())->save(SupplierModelDefinition::fromArray($data));
        $table = new WorkTable();
        $deposit = [$this->writeFile('acme_tarif_a.csv', $content)];
        $work = (new WorkFileBuilder(new DepositMerger($table, new ReaderFactoryWorkSourceOpener(new \CsvImporter\Reader\ReaderFactory())), $table, new WorkFileStore($this->directory())))->build($model, $deposit);
        $launcher = new ImportLauncher(
            new ProfileGenerator(new MappingValidator(), new RuleSetFactory(new NumberParser())),
            new ProfileRepository(),
            new ImportJobRepository(),
            new RecordingJobStarter(),
            new SupplierModelRepository(),
            new UploadStore($this->directory().'/project', new ImageArchiveExtractor()),
        );

        $job = $launcher->launch($model, $work->path, false)['job'];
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

    public function testAFileWithoutFamilyColumnPutsEachProductInTheCategoryOfItsReferenceAndTheOthersInTheDefaultCategory(): void
    {
        $line = static fn (string $reference, string $size): string => implode(';', [$reference, 'CASQUE JET ABS', 'Acme', '40,00', '5', '1250', '', $size, 'Jet helmet']);

        $job = $this->import($this->dataWithoutFamilyColumn(), implode("\n", [self::HEADER_WITHOUT_FAMILY, $line('CA-100-S', 'S'), $line('CA-100-M', 'M'), $line('CA-300-M', 'M'), $line('CA-900-M', 'M')])."\n");

        self::assertSame('done', $job->getStatus(), (string) $job->getError());
        self::assertSame([], CsvImporterJobRowQuery::create()->filterByJobId($job->getId())->filterByOutcome('failed')->find()->getData());
        self::assertSame(4, $job->getCreatedRows());
        self::assertSame(['Jet zz', 'Helmets zz'], $this->categoryPathOf('CA-100'), 'the category of the reference, created by its path');
        self::assertSame(['Gloves zz'], $this->categoryPathOf('CA-300'));
        self::assertSame(['Other zz'], $this->categoryPathOf('CA-900'), 'a product no reference knows gets the default category');
    }

    public function testALineWhoseFamilyIsEmptyGetsTheDefaultCategoryAndAKnownFamilyKeepsItsOwn(): void
    {
        $data = $this->data();
        $data['defaultCategory'] = 'Other zz';
        $line = static fn (string $reference, string $family): string => implode(';', [$reference, 'CASQUE JET ABS', $family, 'Acme', '40,00', '5', '1250', '', 'M', 'Jet helmet']);

        $job = $this->import($data, implode("\n", [self::HEADER_WITH_FAMILY, $line('CA-100-M', 'CASQUES JET'), $line('CA-500-M', ''), $line('CA-600-M', '  ')])."\n");

        self::assertSame('done', $job->getStatus(), (string) $job->getError());
        self::assertSame([], CsvImporterJobRowQuery::create()->filterByJobId($job->getId())->filterByOutcome('failed')->find()->getData());
        self::assertSame(3, $job->getCreatedRows());
        self::assertSame(['Jet', 'Casques'], $this->categoryPathOf('CA-100'));
        self::assertSame(['Other zz'], $this->categoryPathOf('CA-500'));
        self::assertSame(['Other zz'], $this->categoryPathOf('CA-600'));
    }
}
