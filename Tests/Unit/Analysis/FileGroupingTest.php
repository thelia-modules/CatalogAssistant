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

namespace CatalogAssistant\Tests\Unit\Analysis;

use CatalogAssistant\Analysis\DepositFiles;
use CatalogAssistant\Analysis\FileGrouping;
use CatalogAssistant\Recognition\SupplierRecognizer;
use PHPUnit\Framework\TestCase;

final class FileGroupingTest extends TestCase
{
    /**
     * @param list<string> $headers
     *
     * @return array{name: string, headers: list<string>, headerLines: int}
     */
    private static function file(string $name, array $headers, int $headerLines = 1): array
    {
        return ['name' => $name, 'headers' => $headers, 'headerLines' => $headerLines];
    }

    /**
     * @return list<string>
     */
    private static function sheet(string $family): array
    {
        return ['Ref', 'Name', 'Material', ...array_map(static fn (int $number): string => "$family $number", range(1, 40))];
    }

    public function testSheetsOfFamiliesGoTogetherAndATariffThatSharesTheirColumnsStaysApart(): void
    {
        $files = [
            self::file('boots.xlsx', self::sheet('boot')),
            self::file('tarif.csv', ['Ref', 'Name', 'Material', 'Price', 'Stock']),
            self::file('gloves.xlsx', self::sheet('glove')),
        ];

        self::assertSame([[0, 2], [1]], (new FileGrouping())->group($files));
    }

    public function testAWideTariffThatHoldsTheCommonColumnsStaysApartForItHoldsAPrice(): void
    {
        $files = [
            self::file('a.xlsx', self::sheet('a')),
            self::file('b.xlsx', self::sheet('b')),
            self::file('tarif.csv', ['Ref', 'Name', 'Material', 'Prix public', ...array_map(static fn (int $number): string => "price column $number", range(1, 30))]),
        ];

        self::assertSame([[0, 1], [2]], (new FileGrouping())->group($files));
    }

    public function testSmallFilesThatOnlyShareTheKeyStayApart(): void
    {
        $files = [self::file('a.csv', ['Ref', 'Name']), self::file('b.csv', ['Ref', 'Stock']), self::file('c.csv', ['Ref', 'Stock'])];

        self::assertSame([[0], [1, 2]], (new FileGrouping())->group($files));
    }

    public function testFilesReadOnTwoHeaderLinesStayApartFromThoseReadOnOne(): void
    {
        $files = [self::file('a.xlsx', ['Ref', 'A', 'B']), self::file('b.xlsx', ['Ref', 'A', 'B'], 2)];

        self::assertSame([[0], [1]], (new FileGrouping())->group($files));
    }

    public function testTheGroupsDoNotDependOnTheOrderTheFilesCameIn(): void
    {
        $files = [self::file('b.xlsx', self::sheet('b')), self::file('a.xlsx', self::sheet('a')), self::file('t.csv', ['Ref', 'Price'])];

        self::assertSame([[0, 1], [2]], (new FileGrouping())->group($files));
        self::assertSame([[0], [1, 2]], (new FileGrouping())->group([$files[2], $files[1], $files[0]]));
    }

    public function testFilesThatNameTheirArticlesByDifferentReferencesStayApart(): void
    {
        $files = [self::file('a.csv', ['Ref A', 'Designation', 'Marque', 'Code EAN']), self::file('b.csv', ['Ref B', 'Designation', 'Marque', 'Code EAN'])];

        self::assertSame([[0], [1]], (new FileGrouping())->group($files), 'a barcode is not the reference of the two');
    }

    public function testACommonReferenceKeepsTogetherFilesThatDifferOnOtherCodes(): void
    {
        $files = [self::file('a.csv', ['SKU', 'Designation', 'Code couleur']), self::file('b.csv', ['SKU', 'Designation', 'Code taille', 'Marque'])];

        self::assertSame([[0], [1]], (new FileGrouping())->group([self::file('a.csv', ['SKU', 'Designation', 'Code couleur']), self::file('b.csv', ['Other ref', 'Designation', 'Code taille'])]));
        self::assertSame([[0, 1]], (new FileGrouping())->group([self::file('a.csv', ['SKU', 'Designation', 'Marque', 'Code couleur']), self::file('b.csv', ['SKU', 'Designation', 'Marque', 'Code taille'])]));
        self::assertSame([[0], [1]], (new FileGrouping())->group($files), 'two shared columns are not enough');
    }

    /**
     * A tariff and fifty families of 8 to 60 columns that only share the reference and the name.
     *
     * @return list<array{name: string, headers: list<string>, headerLines: int}>
     */
    private static function unevenDeposit(): array
    {
        $files = [self::file('tarif.csv', ['Référence', 'Désignation', 'Taille', 'Prix vente', 'Stock'])];

        foreach (range(1, 50) as $family) {
            $width = 8 + intdiv(52 * ($family - 1), 49);
            $files[] = self::file(\sprintf('family %02d.xlsx', $family), ['Référence', 'Désignation', ...array_map(static fn (int $number): string => "f$family column $number", range(1, $width - 2))]);
        }

        return $files;
    }

    public function testBeyondTheMaximumTheClosestGroupsAreMergedAndTheTariffStaysAlone(): void
    {
        $groups = (new FileGrouping())->group(self::unevenDeposit());

        self::assertLessThanOrEqual(8, \count($groups));
        self::assertSame([0], $groups[0]);
        self::assertSame(range(1, 50), array_values(array_filter(range(1, 50), static fn (int $position): bool => \in_array($position, array_merge(...$groups), true))));
    }

    public function testOneFamilyWithAPriceColumnDoesNotMakeTheDepositRefused(): void
    {
        $files = [];

        foreach (range(1, 12) as $family) {
            $width = [8, 12, 30][$family % 3];
            $files[] = self::file(\sprintf('family %02d.xlsx', $family), ['Ref', ...(5 === $family ? ['Prix public'] : []), ...array_map(static fn (int $number): string => "f$family column $number", range(1, $width - 1))]);
        }

        self::assertLessThanOrEqual(8, \count((new FileGrouping())->group($files)));
    }

    public function testGroupsThatShareNoReferenceAreNeverMerged(): void
    {
        $files = array_map(static fn (int $kind): array => self::file("kind $kind.csv", ["Ref $kind", 'Designation', "Column $kind"]), range(1, 9));

        self::assertCount(9, (new FileGrouping())->group($files));
    }

    public function testTheExtensionStandsForAGroupOnlyWhenNoOtherFileHasIt(): void
    {
        self::assertSame(['tarif_*.csv', '*.xlsx/'], DepositFiles::patternsForGroups([['tarif_2026.csv'], ['boots.xlsx', 'gloves.xlsx']]));

        $patterns = DepositFiles::patternsForGroups([['tarif.xlsx'], ['boots 2026.xlsx', 'gloves 2026.xlsx']]);

        self::assertSame(['tarif.xlsx', 'boots *.xlsx/gloves *.xlsx/'], $patterns);
        self::assertTrue(SupplierRecognizer::matches($patterns[1], 'Gloves 2027.xlsx'));
        self::assertFalse(SupplierRecognizer::matches($patterns[1], 'tarif.xlsx'));
    }
}
