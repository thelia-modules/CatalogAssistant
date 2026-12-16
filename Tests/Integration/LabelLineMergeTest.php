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
use CatalogAssistant\Merge\WorkTable;
use CatalogAssistant\Supplier\FileDefinition;
use CatalogAssistant\Supplier\FileLayout;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Tests\TemporaryDirectory;
use CsvImporter\Reader\CsvFileReader;
use CsvImporter\Reader\ReaderFactory;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Thelia\Test\IntegrationTestCase;

/**
 * A file of a supplier can carry, under its header, a line that names what each column holds: "(article code)" under the
 * reference, "(text)" under the others. It is part of the header, not an article, whether or not the model says the header
 * has two lines.
 */
final class LabelLineMergeTest extends IntegrationTestCase
{
    use TemporaryDirectory;

    private function build(string $descriptions, int $headerLines = 1): \CatalogAssistant\Merge\BuiltDeposit
    {
        $table = new WorkTable();
        $builder = new WorkFileBuilder(new DepositMerger($table, new ReaderFactoryWorkSourceOpener(new ReaderFactory())), $table, new WorkFileStore($this->directory()));
        $model = new SupplierModelDefinition(
            'Test supplier',
            1,
            [],
            [
                new FileDefinition('price', FileLayout::Wide, 'REF', 'tarif.csv'),
                new FileDefinition('descriptions', FileLayout::Wide, 'REF', 'descriptifs.xlsx', null, null, null, null, $headerLines),
            ],
            'REF',
            null,
            ['columns' => []],
            ['families' => [], 'attributeValues' => [], 'units' => []],
            '',
        );

        return $builder->build($model, [$this->writeFile('tarif.csv', "REF;Prix\nA1;10\nB2;20\nC3;30\n"), $descriptions]);
    }

    /**
     * @param list<list<string>> $lines
     */
    private function workbook(array $lines): string
    {
        $path = $this->directory().'/descriptifs.xlsx';
        $writer = new Writer();
        $writer->openToFile($path);

        foreach ($lines as $line) {
            $writer->addRow(new Row(array_map(static fn (string $value): Cell => Cell::fromValue($value), $line)));
        }

        $writer->close();

        return $path;
    }

    /**
     * @return array<string, array<string, string>> the rows of the work file by reference
     */
    private function rowsOf(string $path): array
    {
        $rows = [];

        foreach ((new CsvFileReader($path))->rows() as $row) {
            $rows[$row->cells['REF']] = $row->cells;
        }

        return $rows;
    }

    public function testTheLineThatNamesWhatTheColumnsHoldIsNotAnArticle(): void
    {
        $built = $this->build($this->workbook([['REF', 'Couleur', 'Matière'], ['(code article)', '(texte)', '(texte)'], ['A1', 'Rouge', 'Textile'], ['B2', 'Bleu', '']]));

        self::assertSame(['A1', 'B2', 'C3'], array_keys($this->rowsOf($built->path)), 'no line is lost, and the line of labels is not one of them');
        self::assertSame(3, $built->articles);
        self::assertSame(1, $built->report->rowsOfLabels);
        self::assertSame(0, $built->report->rowsWithoutKey);
        self::assertSame('Rouge', $this->rowsOf($built->path)['A1']['Couleur']);
        self::assertSame('Textile', $this->rowsOf($built->path)['A1']['Matière']);
    }

    public function testAnArticleWhoseReferenceIsInBracketsIsKept(): void
    {
        $built = $this->build($this->workbook([['REF', 'Couleur'], ['(A1)', 'Rouge'], ['B2', 'Bleu']]));

        self::assertContains('(A1)', array_keys($this->rowsOf($built->path)));
        self::assertSame(0, $built->report->rowsOfLabels);
    }

    public function testAFirstLineWhoseReferenceIsNotInBracketsIsAnArticleWhateverItsOtherCells(): void
    {
        $built = $this->build($this->workbook([['REF', 'Couleur'], ['A1', '(variable)'], ['B2', 'Bleu']]));

        self::assertSame('(variable)', $this->rowsOf($built->path)['A1']['Couleur']);
        self::assertSame(0, $built->report->rowsOfLabels);
    }

    public function testALineWithoutReferenceIsNotALineOfLabels(): void
    {
        $built = $this->build($this->workbook([['REF', 'Couleur'], ['', '(texte)'], ['A1', 'Rouge']]));

        self::assertSame(0, $built->report->rowsOfLabels);
        self::assertSame(1, $built->report->rowsWithoutKey, 'it stays what it was: a line without reference');
    }

    public function testOnlyTheLineUnderTheHeaderIsTakenForLabels(): void
    {
        $built = $this->build($this->workbook([['REF', 'Couleur'], ['A1', 'Rouge'], ['(code article)', '(texte)']]));

        self::assertContains('(code article)', array_keys($this->rowsOf($built->path)));
        self::assertSame(0, $built->report->rowsOfLabels);
    }

    public function testTheLineLeftOutIsReportedWithItsFileItsLineAndItsReference(): void
    {
        $built = $this->build($this->workbook([['REF', 'Couleur'], ['(code article)', '(texte)'], ['A1', 'Rouge']]));

        self::assertSame([['descriptifs.xlsx', 2, '(code article)']], array_map(static fn ($labels): array => [$labels->file, $labels->line, $labels->key], $built->report->labelLines()));
    }

    public function testAnArticleWhoseCellsAreAllInBracketsIsKeptWhenOneOfThemHoldsADigit(): void
    {
        foreach ([['(A1)', '(promo)'], ['(code article)', '(texte 255)']] as $line) {
            $built = $this->build($this->workbook([['REF', 'Couleur'], $line, ['B2', 'Bleu']]));

            self::assertContains($line[0], array_keys($this->rowsOf($built->path)), $line[1]);
            self::assertSame(0, $built->report->rowsOfLabels, $line[1]);
            self::assertSame([], $built->report->labelLines(), $line[1]);
        }
    }

    public function testAFileWhoseDefinitionSpansTwoLinesOfHeaderNeverLosesItsFirstLine(): void
    {
        $built = $this->build($this->workbook([['', 'Détail'], ['REF', 'Couleur'], ['(code article)', '(texte)'], ['A1', 'Rouge']]), 2);

        self::assertContains('(code article)', array_keys($this->rowsOf($built->path)));
        self::assertSame(0, $built->report->rowsOfLabels);
    }
}
