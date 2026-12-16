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

use CatalogAssistant\Merge\DepositMerger;
use CatalogAssistant\Merge\ReaderFactoryWorkSourceOpener;
use CatalogAssistant\Merge\WorkFileBuilder;
use CatalogAssistant\Merge\WorkFileStore;
use CatalogAssistant\Merge\WorkSource;
use CatalogAssistant\Merge\WorkSourceOpener;
use CatalogAssistant\Merge\WorkTable;
use CatalogAssistant\Supplier\FileDefinition;
use CatalogAssistant\Supplier\FileLayout;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Tests\TemporaryDirectory;
use CsvImporter\Reader\CsvFileReader;
use CsvImporter\Reader\ReaderFactory;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer;
use Thelia\Test\IntegrationTestCase;

final class HeaderLinesMergeTest extends IntegrationTestCase
{
    use TemporaryDirectory;

    private const NAMES = ['REF', 'Dimensions Longueur', 'Dimensions Largeur', 'Dimensions Poids', 'Prix HT'];

    private function builder(?WorkSourceOpener $opener = null): WorkFileBuilder
    {
        $table = new WorkTable();

        return new WorkFileBuilder(new DepositMerger($table, $opener ?? new ReaderFactoryWorkSourceOpener(new ReaderFactory())), $table, new WorkFileStore($this->directory()));
    }

    private function model(int $headerLines, string $pattern): SupplierModelDefinition
    {
        $file = new FileDefinition('price', FileLayout::Wide, 'REF', $pattern, null, null, null, null, $headerLines);

        return new SupplierModelDefinition('Test supplier', 1, [], [$file], 'REF', null, ['columns' => []], ['families' => [], 'attributeValues' => [], 'units' => []], '');
    }

    private function csv(): string
    {
        return $this->writeFile('tarif.csv', "REF;Dimensions;;;Prix\n;Longueur;Largeur;Poids;HT\nA1;10;5;2,5;12,00\nB2;20;6;3,5;15,00\n");
    }

    private function mergedWorkbook(): string
    {
        $options = new Options();
        $options->mergeCells(1, 1, 3, 1);
        $path = $this->directory().'/tarif.xlsx';
        $writer = new Writer($options);
        $writer->openToFile($path);

        foreach ([['REF', 'Dimensions', '', '', 'Prix'], ['', 'Longueur', 'Largeur', 'Poids', 'HT'], ['A1', '10', '5', '2,5', '12,00'], ['B2', '20', '6', '3,5', '15,00']] as $line) {
            $writer->addRow(new Row(array_map(static fn (string $value): Cell => Cell::fromValue($value), $line)));
        }

        $writer->close();

        return $path;
    }

    /**
     * @return list<array<string, string>>
     */
    private function rowsOf(string $path): array
    {
        return array_map(static fn ($row): array => $row->cells, iterator_to_array((new CsvFileReader($path))->rows(), false));
    }

    public function testACsvWithAHeaderOnTwoLinesMergesIntoOneRowPerArticleUnderTheComposedNames(): void
    {
        $built = $this->builder()->build($this->model(2, 'tarif.csv'), [$this->csv()]);

        self::assertSame(self::NAMES, (new CsvFileReader($built->path))->headers());
        self::assertSame(
            [
                array_combine(self::NAMES, ['A1', '10', '5', '2,5', '12,00']),
                array_combine(self::NAMES, ['B2', '20', '6', '3,5', '15,00']),
            ],
            $this->rowsOf($built->path),
        );
        self::assertSame(2, $built->articles, 'the second header line is not an article');
    }

    public function testAWorkbookWithMergedGroupsMergesTheSameWay(): void
    {
        $built = $this->builder()->build($this->model(2, 'tarif.xlsx'), [$this->mergedWorkbook()]);

        self::assertSame(self::NAMES, (new CsvFileReader($built->path))->headers());
        self::assertSame(2, $built->articles);
        self::assertSame(array_combine(self::NAMES, ['A1', '10', '5', '2,5', '12,00']), $this->rowsOf($built->path)[0]);
    }

    public function testAModelOnOneHeaderLineKeepsReadingTheFileAsBefore(): void
    {
        $built = $this->builder()->build($this->model(1, 'tarif.csv'), [$this->csv()]);

        self::assertSame(['REF', 'Dimensions', 'Prix'], (new CsvFileReader($built->path))->headers());
        self::assertSame(2, $built->articles);
        self::assertSame(1, $built->report->rowsWithoutKey, 'the line of the columns is read as a row without a reference');
    }

    public function testTheDownstreamChainReadsTheComposedNamesWhateverAskedForTwoLines(): void
    {
        $real = new ReaderFactoryWorkSourceOpener(new ReaderFactory());
        $always = new class($real) implements WorkSourceOpener {
            public function __construct(private WorkSourceOpener $real)
            {
            }

            public function open(string $path, ?string $sheet = null, ?string $decimalSeparator = null, int $headerLines = 1): WorkSource
            {
                return $this->real->open($path, $sheet, $decimalSeparator, 2);
            }
        };

        $built = $this->builder($always)->build($this->model(2, 'tarif.csv'), [$this->csv()]);

        self::assertSame(self::NAMES, (new CsvFileReader($built->path))->headers());
        self::assertSame(2, $built->articles);
    }
}
