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

namespace CatalogAssistant\Tests\Unit\Recognition;

use CatalogAssistant\Recognition\DepositFile;
use CatalogAssistant\Recognition\Recognition;
use CatalogAssistant\Recognition\RecognitionStatus;
use CatalogAssistant\Recognition\SupplierRecognizer;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use PHPUnit\Framework\TestCase;

/**
 * A model whose main file stands for a group of files: the three columns all of them hold say little about who sent a
 * file, so each file is also compared with every column the group was seen with.
 */
final class GroupRecognitionTest extends TestCase
{
    private const COMMON = ['Reference', 'Designation', 'Marque'];

    /**
     * @return list<string>
     */
    private static function columns(string $prefix, int $count): array
    {
        return array_map(static fn (int $number): string => "$prefix $number", range(1, $count));
    }

    /**
     * The three common columns and 37 columns of characteristics.
     *
     * @return list<string>
     */
    private static function seen(): array
    {
        return [...self::COMMON, ...self::columns('A', 37)];
    }

    private static function group(): SupplierModelDefinition
    {
        return SupplierModelDefinition::fromArray([
            'name' => 'A',
            'recognition' => ['headers' => self::COMMON],
            'files' => [['role' => 'characteristics', 'layout' => 'wide', 'key' => 'Reference', 'pattern' => '*.xlsx/', 'seenColumns' => self::seen()]],
            'joinKey' => 'Reference',
            'profile' => ['columns' => []],
        ], 1);
    }

    private static function other(): SupplierModelDefinition
    {
        return SupplierModelDefinition::fromArray([
            'name' => 'B',
            'recognition' => ['headers' => [...self::COMMON, ...self::columns('B', 20)]],
            'files' => [['role' => 'articles', 'layout' => 'wide', 'key' => 'Reference']],
            'joinKey' => 'Reference',
            'profile' => ['columns' => []],
        ], 2);
    }

    /**
     * @return list<DepositFile> fifty workbooks of a family each, the common columns and ten columns of their own
     */
    private static function families(): array
    {
        return array_map(static fn (int $family): DepositFile => new DepositFile("family $family.xlsx", [...self::COMMON, ...\array_slice(self::seen(), 3 + $family % 27, 10)]), range(1, 50));
    }

    /**
     * @param list<DepositFile> $files
     */
    private function recognise(array $files): Recognition
    {
        return (new SupplierRecognizer())->recognize([self::group(), self::other()], $files);
    }

    public function testAWorkbookThatOnlyHoldsTheCommonColumnsAmongItsOwnIsNotTheGroup(): void
    {
        $files = [new DepositFile('stranger.xlsx', [...self::COMMON, ...self::columns('X', 10)])];

        self::assertSame(RecognitionStatus::Unknown, $this->recognise($files)->status);
        self::assertFalse((new SupplierRecognizer())->holdsTheGroup(self::group(), $files));
    }

    public function testAnotherSupplierThatRenamedOneColumnIsNotTakenByTheGroup(): void
    {
        $recognition = $this->recognise([new DepositFile('tariff.xlsx', [...self::COMMON, ...self::columns('B', 19), 'Renamed'])]);

        self::assertSame(RecognitionStatus::Recognized, $recognition->status);
        self::assertSame('B', $recognition->best()?->modelName);
    }

    public function testAFamilyThatDroppedACommonColumnDoesNotLoseTheDeposit(): void
    {
        $files = self::families();
        $files[7] = new DepositFile('family 8.xlsx', \array_slice($files[7]->headers, 0, 2));

        self::assertSame('A', $this->recognise($files)->best()?->modelName);
        self::assertTrue((new SupplierRecognizer())->holdsTheGroup(self::group(), $files));
    }

    public function testANewFamilyWithColumnsNeverSeenDoesNotLoseTheDeposit(): void
    {
        $files = self::families();
        $files[] = new DepositFile('new family.xlsx', [...self::COMMON, ...self::columns('New', 4), ...self::columns('A', 6)]);

        self::assertSame(RecognitionStatus::Recognized, $this->recognise($files)->status);
        self::assertSame('A', $this->recognise($files)->best()?->modelName);
    }

    public function testTheColumnsSeenAreKeptWithTheModelAndAbsentOfAFileThatIsNotAGroup(): void
    {
        $group = self::group()->toArray()['files'][0];

        self::assertSame(['reference', 'designation', 'marque'], \array_slice($group['seenColumns'], 0, 3));
        self::assertCount(40, $group['seenColumns']);
        self::assertArrayNotHasKey('seenColumns', self::other()->toArray()['files'][0]);
    }
}
