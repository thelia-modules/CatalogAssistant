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

use CatalogAssistant\FeatureReference\UnitDuplicates;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class UnitDuplicatesTest extends TestCase
{
    public function testTheSameMeasureWrittenInSeveralUnitsIsOneGroup(): void
    {
        self::assertSame([['Width', 'Width Metric', 'Width Imperial']], UnitDuplicates::groups(['Width', 'Color', 'Width Metric', 'Width Imperial']));
    }

    /**
     * @param list<string> $names
     */
    #[DataProvider('nameSets')]
    public function testNamesAreGroupedByMeasure(array $names, int $groups): void
    {
        self::assertCount($groups, UnitDuplicates::groups($names));
    }

    /**
     * @return iterable<string, array{list<string>, int}>
     */
    public static function nameSets(): iterable
    {
        yield 'bracketed units' => [['Weight (kg)', 'Weight (lb)'], 1];
        yield 'bracketed and bare' => [['Weight', 'Weight [g]'], 1];
        yield 'words of unit' => [['Length mm', 'Length cm', 'Length inch'], 1];
        yield 'separators and case' => [['LENGTH_METRIC', 'length-imperial', 'Length'], 1];
        yield 'two different measures' => [['Width Metric', 'Height Metric'], 0];
        yield 'a size is not a unit' => [['Size', 'Size M', 'Size XL'], 0];
        yield 'a grade letter is not a unit' => [['Grade', 'Grade G'], 0];
        yield 'blank names' => [['', ' '], 0];
        yield 'one name' => [['Width Metric'], 0];
        yield 'the same name twice' => [['Width', 'Width'], 0];
        yield 'two groups' => [['Width', 'Width Metric', 'Weight (kg)', 'Weight (lb)'], 2];
        yield 'a unit alone is not cut to nothing' => [['Metric', 'Imperial'], 0];
    }

    public function testTheBaseOfANameLosesTrailingQualifiersOnly(): void
    {
        self::assertSame('width', UnitDuplicates::baseOf('Width Metric'));
        self::assertSame('metric width', UnitDuplicates::baseOf('Metric Width'));
        self::assertSame('width', UnitDuplicates::baseOf('Width (in)'));
        self::assertSame('width (zz)', UnitDuplicates::baseOf('Width (zz)'));
    }
}
