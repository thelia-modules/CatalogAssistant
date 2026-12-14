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

namespace CatalogAssistant\Tests\Unit\FeatureReference;

use CatalogAssistant\FeatureReference\InvalidMappingTable;
use CatalogAssistant\FeatureReference\MappingTableReader;
use CatalogAssistant\Merge\ReaderFactoryWorkSourceOpener;
use CatalogAssistant\Tests\TemporaryDirectory;
use CsvImporter\Reader\ReaderFactory;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use PHPUnit\Framework\TestCase;

final class MappingTableReaderTest extends TestCase
{
    use TemporaryDirectory;

    private function read(string $path): \CatalogAssistant\FeatureReference\MappingTable
    {
        return (new MappingTableReader(new ReaderFactoryWorkSourceOpener(new ReaderFactory())))->read($path, 'fr_FR');
    }

    public function testTwoColumnsGiveTheNameInTheDefaultLanguage(): void
    {
        $table = $this->read($this->writeFile('table.csv', "Supplier;Shop\nColor;Teinte\nMaterial;Matière\n"));

        self::assertSame(2, $table->count());
        self::assertSame(['fr_FR' => 'Teinte'], $table->namesOf('Color', ['fr_FR']));
        self::assertSame(['fr_FR' => 'Matière'], $table->namesOf(' material ', ['fr_FR']), 'the supplier name is compared without case and spaces');
        self::assertNull($table->namesOf('Other', ['fr_FR']));
        self::assertTrue($table->has('COLOR'));
    }

    public function testEveryColumnAfterTheSecondIsALanguage(): void
    {
        $table = $this->read($this->writeFile('table.csv', "Supplier;Shop;de_DE;en_US\nColor;Teinte;Farbe;\nMaterial;Matière;Material;Material\n"));

        self::assertSame(['fr_FR' => 'Teinte', 'de_DE' => 'Farbe'], $table->namesOf('Color', ['fr_FR', 'de_DE', 'en_US']), 'an empty cell leaves the language without a name');
        self::assertSame(['fr_FR' => 'Matière', 'en_US' => 'Material'], $table->namesOf('Material', ['fr_FR', 'en_US']), 'a language that is not asked for is left out');
    }

    public function testACommaSeparatedFileAndBlankLinesAreRead(): void
    {
        $table = $this->read($this->writeFile('table.csv', "Supplier,Shop,de_DE\nColor,Teinte,Farbe\n,,\nMaterial,Matière,Material\n"));

        self::assertSame(2, $table->count());
    }

    public function testAWorkbookIsRead(): void
    {
        $path = $this->directory().'/table.xlsx';
        $writer = new Writer();
        $writer->openToFile($path);
        $writer->addRow(Row::fromValues(['Supplier', 'Shop', 'de_DE']));
        $writer->addRow(Row::fromValues(['Color', 'Teinte', 'Farbe']));
        $writer->close();

        self::assertSame(['fr_FR' => 'Teinte', 'de_DE' => 'Farbe'], $this->read($path)->namesOf('Color', ['fr_FR', 'de_DE']));
    }

    public function testATableWithoutRowsBelowItsHeadersIsRefusedAsALikelyMissingHeaderRow(): void
    {
        $this->expectException(InvalidMappingTable::class);
        $this->expectExceptionMessage('no row below its headers');

        $this->read($this->writeFile('table.csv', "Color;Teinte\n"));
    }

    public function testAColumnAfterTheSecondThatIsNotALocaleIsRefused(): void
    {
        try {
            $this->read($this->writeFile('table.csv', "Supplier;Shop;German\nColor;Teinte;Farbe\n"));
            self::fail('The table must be refused');
        } catch (InvalidMappingTable $refused) {
            self::assertSame(['%column%' => 'German'], $refused->parameters);
            self::assertStringContainsString('named by their locale', $refused->template);
        }
    }

    public function testALanguageTwiceOrTheDefaultLanguageInTheLanguageColumnsIsRefused(): void
    {
        $this->expectException(InvalidMappingTable::class);

        $this->read($this->writeFile('table.csv', "Supplier;Shop;fr_FR\nColor;Teinte;Couleur\n"));
    }

    public function testARowWithoutANameIsRefusedWithItsLine(): void
    {
        try {
            $this->read($this->writeFile('table.csv', "Supplier;Shop\nColor;Teinte\nMaterial;\n"));
            self::fail('The table must be refused');
        } catch (InvalidMappingTable $refused) {
            self::assertSame(['%line%' => '3'], $refused->parameters);
        }
    }

    public function testASupplierFeatureTwiceOrTwoFeaturesWithTheSameNameAreRefused(): void
    {
        foreach (["Supplier;Shop\nColor;Teinte\ncolor;Autre\n", "Supplier;Shop\nColor;Teinte\nColour;teinte\n"] as $number => $content) {
            try {
                $this->read($this->writeFile("table$number.csv", $content));
                self::fail('The table must be refused');
            } catch (InvalidMappingTable $refused) {
                self::assertSame(['%line%' => '3'], $refused->parameters);
            }
        }
    }

    public function testAFileThatIsNotAWorkbookIsRefusedClearly(): void
    {
        $this->expectException(InvalidMappingTable::class);
        $this->expectExceptionMessage('cannot be read');

        $this->read($this->writeFile('table.xlsx', 'not a workbook'));
    }
}
