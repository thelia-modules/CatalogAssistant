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
use CatalogAssistant\Merge\DepositSource;
use CatalogAssistant\Merge\ReaderFactoryWorkSourceOpener;
use CatalogAssistant\Merge\WorkFileBuilder;
use CatalogAssistant\Merge\WorkFileStore;
use CatalogAssistant\Merge\WorkTable;
use CatalogAssistant\Model\WorkRowQuery;
use CatalogAssistant\Supplier\FileDefinition;
use CatalogAssistant\Supplier\FileLayout;
use CatalogAssistant\Supplier\InvalidSupplierModel;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Tests\TemporaryDirectory;
use CsvImporter\Mapping\Grouping;
use CsvImporter\Reader\CsvFileReader;
use CsvImporter\Reader\ReaderFactory;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Thelia\Test\IntegrationTestCase;

final class DepositMergerTest extends IntegrationTestCase
{
    use TemporaryDirectory;

    private function builder(): WorkFileBuilder
    {
        $table = new WorkTable();

        return new WorkFileBuilder(new DepositMerger($table, new ReaderFactoryWorkSourceOpener(new ReaderFactory())), $table, new WorkFileStore($this->directory()));
    }

    private function model(FileDefinition ...$files): SupplierModelDefinition
    {
        return new SupplierModelDefinition('Test supplier', 1, [], array_values($files), 'REF', null, ['columns' => []], ['families' => [], 'attributeValues' => [], 'units' => []], '');
    }

    /**
     * @return list<array<string, string>>
     */
    private function rowsOf(string $path): array
    {
        return array_map(static fn ($row): array => $row->cells, iterator_to_array((new CsvFileReader($path))->rows(), false));
    }

    private function wide(string $role, string $pattern, string $key = 'REF'): FileDefinition
    {
        return new FileDefinition($role, FileLayout::Wide, $key, $pattern);
    }

    public function testTwoFilesJoinedByTheirReferenceGiveOneLinePerReferenceWithTheReferencesIntact(): void
    {
        $tarif = $this->writeFile('tarif.csv', "REF;PRIX\n06015162;12,50\nDS393701;8,00\n");
        $descriptif = $this->writeFile('descriptif.csv', "REF;TEXTE\nDS393701;Gants d'été\n06015162;Casque jet\n");

        $built = $this->builder()->build($this->model($this->wide('price', 'tarif.csv'), $this->wide('text', 'descriptif.csv')), [$tarif, $descriptif]);

        self::assertSame(
            [
                ['REF' => '06015162', 'PRIX' => '12,50', 'TEXTE' => 'Casque jet'],
                ['REF' => 'DS393701', 'PRIX' => '8,00', 'TEXTE' => "Gants d'été"],
            ],
            $this->rowsOf($built->path),
        );
        self::assertSame(['REF', 'PRIX', 'TEXTE'], (new CsvFileReader($built->path))->headers());
        self::assertSame(2, $built->articles);
    }

    public function testALongFileIsPivotedToOneColumnPerRetainedNameAndTheOthersAreDropped(): void
    {
        $tarif = $this->writeFile('tarif.csv', "REF;PRIX\nA1;10\nB2;20\n");
        $features = $this->writeFile('carac.csv', "REF;CARAC;VALEUR\nA1;Couleur;Noir\nA1;Matiere;Cuir\nA1;Poids interne;12\nB2;Couleur;Rouge\n");
        $long = new FileDefinition('features', FileLayout::Long, 'REF', 'carac.csv', null, 'CARAC', 'VALEUR', ['Couleur', 'Matiere']);

        $built = $this->builder()->build($this->model($this->wide('price', 'tarif.csv'), $long), [$tarif, $features]);

        self::assertSame(['REF', 'PRIX', 'Couleur', 'Matiere'], (new CsvFileReader($built->path))->headers());
        self::assertSame(
            [
                ['REF' => 'A1', 'PRIX' => '10', 'Couleur' => 'Noir', 'Matiere' => 'Cuir'],
                ['REF' => 'B2', 'PRIX' => '20', 'Couleur' => 'Rouge', 'Matiere' => ''],
            ],
            $this->rowsOf($built->path),
        );
        self::assertSame(1, $built->report->namesDropped);
    }

    public function testSeveralLinesOfTheSameArticleAndNameJoinTheirValuesInTheOrderOfTheFileWithoutDuplicates(): void
    {
        $tarif = $this->writeFile('tarif.csv', "REF;PRIX\nA1;10\nB2;20\n");
        $features = $this->writeFile('carac.csv', "REF;CARAC;VALEUR\nA1;Couleur;Noir\nA1;Couleur;Rouge\nA1;Couleur;Noir\nA1;Couleur;Vert\nB2;Couleur;Rouge\n");
        $long = new FileDefinition('features', FileLayout::Long, 'REF', 'carac.csv', null, 'CARAC', 'VALEUR', ['Couleur']);

        $built = $this->builder()->build($this->model($this->wide('price', 'tarif.csv'), $long), [$tarif, $features]);

        self::assertSame(
            [
                ['REF' => 'A1', 'PRIX' => '10', 'Couleur' => 'Noir|Rouge|Vert'],
                ['REF' => 'B2', 'PRIX' => '20', 'Couleur' => 'Rouge'],
            ],
            $this->rowsOf($built->path),
        );
    }

    public function testLongValuesAreJoinedAcrossSlicesOfTheInsert(): void
    {
        $lines = ['REF;CARAC;VALEUR'];

        for ($line = 0; $line < WorkTable::INSERT_CHUNK + 5; ++$line) {
            $lines[] = 'A1;Couleur;V'.($line % 7);
        }

        $features = $this->writeFile('carac.csv', implode("\n", $lines)."\n");
        $tarif = $this->writeFile('tarif.csv', "REF;PRIX\nA1;10\n");
        $long = new FileDefinition('features', FileLayout::Long, 'REF', 'carac.csv', null, 'CARAC', 'VALEUR');

        $built = $this->builder()->build($this->model($this->wide('price', 'tarif.csv'), $long), [$tarif, $features]);

        self::assertSame([['REF' => 'A1', 'PRIX' => '10', 'Couleur' => 'V0|V1|V2|V3|V4|V5|V6']], $this->rowsOf($built->path));
    }

    public function testTheNumericCellsOfAWorkbookAreWrittenWithTheDecimalSeparatorOfTheModel(): void
    {
        $workbook = $this->directory().'/tarif.xlsx';
        $writer = new Writer();
        $writer->openToFile($workbook);
        $writer->addRow(Row::fromValues(['REF', 'PRIX']));
        $writer->addRow(new Row([Cell::fromValue('A1'), Cell::fromValue(0.125)]));
        $writer->close();
        $model = new SupplierModelDefinition('Test supplier', 1, [], [$this->wide('price', 'tarif.xlsx')], 'REF', ',', ['columns' => []], ['families' => [], 'attributeValues' => [], 'units' => []], '');

        $built = $this->builder()->build($model, [$workbook]);

        self::assertSame([['REF' => 'A1', 'PRIX' => '0,125']], $this->rowsOf($built->path));
    }

    public function testWithoutAWhitelistEveryNameBecomesAColumn(): void
    {
        $features = $this->writeFile('carac.csv', "REF;CARAC;VALEUR\nA1;Couleur;Noir\nA1;Poids;12\n");
        $tarif = $this->writeFile('tarif.csv', "REF;PRIX\nA1;10\n");
        $long = new FileDefinition('features', FileLayout::Long, 'REF', 'carac.csv', null, 'CARAC', 'VALEUR');

        $built = $this->builder()->build($this->model($this->wide('price', 'tarif.csv'), $long), [$tarif, $features]);

        self::assertSame(['REF', 'PRIX', 'Couleur', 'Poids'], (new CsvFileReader($built->path))->headers());
    }

    public function testARowTheFilterRejectsNeverReachesTheTableAndTheArticlesOfTheOtherFileAreLeftOut(): void
    {
        $tarif = $this->writeFile('tarif.csv', "REF;FAMILLE;PRIX\nA1;GANTS;10\nB2;PIECES;20\nC3;GANTS;30\n");
        $features = $this->writeFile('carac.csv', "REF;CARAC;VALEUR\nA1;Couleur;Noir\nB2;Couleur;Rouge\nZ9;Couleur;Vert\n");
        $long = new FileDefinition('features', FileLayout::Long, 'REF', 'carac.csv', null, 'CARAC', 'VALEUR');

        $built = $this->builder()->build(
            $this->model($this->wide('price', 'tarif.csv'), $long),
            [$tarif, $features],
            ['price' => static fn (array $cells): bool => 'PIECES' !== $cells['FAMILLE']],
        );

        self::assertSame(['A1', 'C3'], array_column($this->rowsOf($built->path), 'REF'));
        self::assertSame(1, $built->report->rowsFiltered);
        self::assertSame(2, $built->articlesWithoutKey, 'B2 and Z9 have features but no price line');
    }

    public function testKeysThatDifferOnlyByCaseAreTwoArticlesAndTheOrderIsByByte(): void
    {
        $tarif = $this->writeFile('tarif.csv', "REF;PRIX\nds393701;1\nDS393701;2\n10;3\n9;4\n");

        $built = $this->builder()->build($this->model($this->wide('price', 'tarif.csv')), [$tarif]);

        self::assertSame(['10', '9', 'DS393701', 'ds393701'], array_column($this->rowsOf($built->path), 'REF'));
    }

    public function testAKeyNamedDifferentlyInAFileIsRenamedToTheJoinKey(): void
    {
        $tarif = $this->writeFile('tarif.csv', "Référence;PRIX\nA1;10\n");

        $built = $this->builder()->build($this->model($this->wide('price', 'tarif.csv', 'Référence')), [$tarif]);

        self::assertSame(['REF', 'PRIX'], (new CsvFileReader($built->path))->headers());
        self::assertSame('A1', $this->rowsOf($built->path)[0]['REF']);
    }

    public function testMoreLinesThanASliceAreMergedAndExportedWithoutLosingOrSplittingAnArticle(): void
    {
        $lines = ['REF;PRIX;STOCK'];
        $features = ['REF;CARAC;VALEUR'];

        for ($index = 1; $index <= 1300; ++$index) {
            $reference = \sprintf('%07d', $index);
            $lines[] = $reference.';'.$index.';'.($index % 7);
            $features[] = $reference.';Couleur;C'.$index;
            $features[] = $reference.';Matiere;M'.$index;
        }

        $tarif = $this->writeFile('tarif.csv', implode("\n", $lines)."\n");
        $caracteristiques = $this->writeFile('carac.csv', implode("\n", $features)."\n");
        $long = new FileDefinition('features', FileLayout::Long, 'REF', 'carac.csv', null, 'CARAC', 'VALEUR');

        $built = $this->builder()->build($this->model($this->wide('price', 'tarif.csv'), $long), [$tarif, $caracteristiques]);
        $rows = $this->rowsOf($built->path);

        self::assertCount(1300, $rows);
        self::assertSame('0000001', $rows[0]['REF']);
        self::assertSame('0000500', $rows[499]['REF']);
        self::assertSame('0000501', $rows[500]['REF']);
        self::assertSame(['REF' => '0001300', 'PRIX' => '1300', 'STOCK' => (string) (1300 % 7), 'Couleur' => 'C1300', 'Matiere' => 'M1300'], $rows[1299]);
        self::assertSame(1300 * 3 + 1300 * 2, $built->report->cellsWritten);
        self::assertGreaterThan(WorkTable::INSERT_CHUNK, $built->report->cellsWritten);
    }

    public function testTheWorkFileIsReadableByItsOwnerOnlyAndTheBatchIsPurged(): void
    {
        $tarif = $this->writeFile('tarif.csv', "REF;PRIX\nA1;10\n");

        $built = $this->builder()->build($this->model($this->wide('price', 'tarif.csv')), [$tarif]);

        self::assertSame(0o600, fileperms($built->path) & 0o777);
        self::assertSame($this->directory().'/var/catalog-assistant/work', \dirname($built->path));
        self::assertSame(0, WorkRowQuery::create()->count());
    }

    public function testTheBatchIsPurgedEvenWhenAFileIsMissingAColumn(): void
    {
        $tarif = $this->writeFile('tarif.csv', "REFERENCE;PRIX\nA1;10\n");

        try {
            $this->builder()->build($this->model($this->wide('price', 'tarif.csv')), [$tarif]);
            self::fail('The key column is missing');
        } catch (InvalidSupplierModel $invalid) {
            self::assertStringContainsString('has no column "REF"', $invalid->getMessage());
        }

        self::assertSame(0, WorkRowQuery::create()->count());
    }

    public function testTheMessagesOfAFileStoredUnderAGeneratedNameCiteTheNameItWasDroppedUnder(): void
    {
        $stored = $this->writeFile('9f2c41.csv', "REFERENCE;PRIX\nA1;10\n");

        try {
            $this->builder()->build($this->model($this->wide('price', 'tarif.csv')), [$stored], [], [$stored => 'tarif.csv']);
            self::fail('The key column is missing');
        } catch (InvalidSupplierModel $invalid) {
            self::assertStringContainsString('The file "tarif.csv" has no column "REF"', $invalid->getMessage());
        }
    }

    public function testAFileOfTheDepositThatNoPatternMatchesIsRefused(): void
    {
        $tarif = $this->writeFile('tarif.csv', "REF;PRIX\nA1;10\n");

        $this->expectException(InvalidSupplierModel::class);
        $this->expectExceptionMessageMatches('/descriptif/');

        $this->builder()->build($this->model($this->wide('price', 'tarif.csv'), $this->wide('text', 'descriptif.csv')), [$tarif]);
    }

    public function testALineThatCannotBeReadIsCountedAndTheOthersAreKept(): void
    {
        $tarif = $this->writeFile('tarif.csv', "REF;PRIX\nA1;10\nB2\nC3;30\n");

        $built = $this->builder()->build($this->model($this->wide('price', 'tarif.csv')), [$tarif]);

        self::assertSame(['A1', 'C3'], array_column($this->rowsOf($built->path), 'REF'));
        self::assertSame(1, $built->report->rowsUnreadable);
        self::assertStringContainsString('line 3', $built->report->problems[0]);
    }

    public function testAColumnTwoFilesGiveStaysTheOneOfTheFirstFileOfTheModel(): void
    {
        $first = $this->writeFile('a.csv', "REF;PRIX\nA1;10\n");
        $second = $this->writeFile('b.csv', "REF;PRIX\nA1;11\n");
        $table = new WorkTable();
        $batch = $table->newBatch();
        $merger = new DepositMerger($table, new ReaderFactoryWorkSourceOpener(new ReaderFactory()));

        $report = $merger->merge($batch, 'REF', [new DepositSource($first, $this->wide('a', 'a.csv')), new DepositSource($second, $this->wide('b', 'b.csv'))]);
        $path = $this->directory().'/out.csv';
        $table->export($batch, $path, $report->columns);
        $table->purge($batch);

        self::assertSame([['REF' => 'A1', 'PRIX' => '10']], $this->rowsOf($path));
    }

    public function testAWorkbookTabIsJoinedWithATextFileAndAReferenceStoredAsTextKeepsItsZeros(): void
    {
        $workbook = $this->directory().'/acme_tarif_2026.xlsx';
        $writer = new Writer();
        $writer->openToFile($workbook);
        $writer->getCurrentSheet()->setName('Other');
        $writer->addRow(Row::fromValues(['Référence', 'Prix']));
        $writer->addRow(new Row([Cell::fromValue('ZZ'), Cell::fromValue('1')]));
        $writer->addNewSheetAndMakeItCurrent()->setName('Tarif');
        $writer->addRow(Row::fromValues(['Référence', 'Prix']));
        $writer->addRow(new Row([Cell::fromValue('06015162'), Cell::fromValue('12,50')]));
        $writer->addRow(new Row([Cell::fromValue('DS393701'), Cell::fromValue('8,00')]));
        $writer->close();
        $features = $this->writeFile('acme_caracteristiques_2026.csv', "Référence;Caractéristique;Valeur\n06015162;Couleur;Noir\n");
        $long = new FileDefinition('features', FileLayout::Long, 'Référence', 'acme_caracteristiques_*.csv', null, 'Caractéristique', 'Valeur');

        $built = $this->builder()->build(
            $this->model(new FileDefinition('price', FileLayout::Wide, 'Référence', 'acme_tarif_*.xlsx', 'Tarif'), $long),
            [$workbook, $features],
        );

        self::assertSame(
            [
                ['REF' => '06015162', 'Prix' => '12,50', 'Couleur' => 'Noir'],
                ['REF' => 'DS393701', 'Prix' => '8,00', 'Couleur' => ''],
            ],
            $this->rowsOf($built->path),
        );
    }

    /**
     * @param array<string, mixed> $grouping
     */
    private function modelGroupedBy(array $grouping, FileDefinition ...$files): SupplierModelDefinition
    {
        return new SupplierModelDefinition('Test supplier', 1, [], array_values($files), 'REF', null, ['columns' => [], 'grouping' => $grouping], ['families' => [], 'attributeValues' => [], 'units' => []], '');
    }

    public function testALineWhoseKeyColumnsAreEmptyTakesTheReferenceColumnOfTheFileForItsParent(): void
    {
        $tarif = $this->writeFile('tarif.csv', "REF;MODELE;DECOR;PARENT\nA-S;Alpha;Noir;P-1\nB-S;;;P-2\nC-S;;;\n");
        $model = new SupplierModelDefinition('Test supplier', 1, [], [$this->wide('price', 'tarif.csv')], 'REF', null, ['columns' => ['PARENT' => ['field' => 'product_reference']], 'grouping' => ['keyColumns' => ['MODELE', 'DECOR'], 'prefix' => 'M-']], ['families' => [], 'attributeValues' => [], 'units' => []], '');

        $rows = $this->rowsOf($this->builder()->build($model, [$tarif])->path);

        self::assertStringStartsWith('M-', $rows[0][WorkFileBuilder::PARENT_REFERENCE_COLUMN]);
        self::assertSame('P-2', $rows[1][WorkFileBuilder::PARENT_REFERENCE_COLUMN], 'the reference column of the file stands in for the missing key');
        self::assertSame('', $rows[2][WorkFileBuilder::PARENT_REFERENCE_COLUMN], 'without it, the reference of the variant is used by the importer as before');
    }

    public function testKeyColumnsAddTheParentReferenceTheImporterWouldComputeToEachLine(): void
    {
        $tarif = $this->writeFile('tarif.csv', "REF;MODELE;DECOR\nA-S;Alpha ;Noir\nA-M;ALPHA;noir\nB-S;Beta;Noir\nC-S;;\n");
        $grouping = ['keyColumns' => ['MODELE', 'DECOR'], 'prefix' => 'M-'];

        $built = $this->builder()->build($this->modelGroupedBy($grouping, $this->wide('price', 'tarif.csv')), [$tarif]);

        $expected = new Grouping(null, ['MODELE', 'DECOR'], 'M-');
        $rows = $this->rowsOf($built->path);

        self::assertSame(['REF', 'MODELE', 'DECOR', WorkFileBuilder::PARENT_REFERENCE_COLUMN], (new CsvFileReader($built->path))->headers());
        self::assertSame(['REF', 'MODELE', 'DECOR', WorkFileBuilder::PARENT_REFERENCE_COLUMN], $built->report->columns);
        self::assertSame($expected->parentReferenceOf(['MODELE' => 'Alpha', 'DECOR' => 'Noir']), $rows[0][WorkFileBuilder::PARENT_REFERENCE_COLUMN]);
        self::assertSame($rows[0][WorkFileBuilder::PARENT_REFERENCE_COLUMN], $rows[1][WorkFileBuilder::PARENT_REFERENCE_COLUMN], 'the formula ignores case and surrounding blanks, as the importer does');
        self::assertStringStartsWith('M-', $rows[0][WorkFileBuilder::PARENT_REFERENCE_COLUMN]);
        self::assertNotSame($rows[0][WorkFileBuilder::PARENT_REFERENCE_COLUMN], $rows[2][WorkFileBuilder::PARENT_REFERENCE_COLUMN]);
        self::assertSame('', $rows[3][WorkFileBuilder::PARENT_REFERENCE_COLUMN], 'a line that names no parent has none');
    }

    public function testNoParentReferenceColumnWithoutKeyColumns(): void
    {
        $tarif = $this->writeFile('tarif.csv', "REF;MODELE\nA-S;Alpha\n");

        foreach ([null, ['parentColumn' => 'MODELE']] as $grouping) {
            $model = null === $grouping ? $this->model($this->wide('price', 'tarif.csv')) : $this->modelGroupedBy($grouping, $this->wide('price', 'tarif.csv'));

            self::assertSame(['REF', 'MODELE'], (new CsvFileReader($this->builder()->build($model, [$tarif])->path))->headers());
        }
    }

    public function testAFileThatHasTheReservedParentReferenceColumnIsRefusedWhenKeyColumnsAreUsed(): void
    {
        $tarif = $this->writeFile('tarif.csv', 'REF;MODELE;'.WorkFileBuilder::PARENT_REFERENCE_COLUMN."\nA-S;Alpha;X\n");

        $this->expectException(InvalidSupplierModel::class);
        $this->expectExceptionMessage('reserved');

        $this->builder()->build($this->modelGroupedBy(['keyColumns' => ['MODELE'], 'prefix' => ''], $this->wide('price', 'tarif.csv')), [$tarif]);
    }
}
