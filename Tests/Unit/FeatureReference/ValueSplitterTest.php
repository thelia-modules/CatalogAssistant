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

use CatalogAssistant\FeatureReference\ValueSplitter;
use PHPUnit\Framework\TestCase;

final class ValueSplitterTest extends TestCase
{
    public function testAValueIsSplitOnTheBarAndTrimmed(): void
    {
        self::assertSame(['Black', 'Matte'], ValueSplitter::parts('Black| Matte'));
        self::assertSame(['Black'], ValueSplitter::parts(' Black | |Black'));
        self::assertSame([], ValueSplitter::parts(' | '));
    }

    public function testTheSeparatorOfTheSupplierSplitsToo(): void
    {
        self::assertSame(['Black', 'Matte', 'Red'], ValueSplitter::parts('Black, Matte|Red', ','));
        self::assertSame(['A.B', 'C'], ValueSplitter::parts('A.B;C', ';'));
    }

    public function testASeparatorThatIsARegularExpressionCharacterIsTakenLiterally(): void
    {
        self::assertSame(['a', 'b', 'c'], ValueSplitter::parts('a.b.c', '.'));
        self::assertSame(['a', 'b'], ValueSplitter::parts('a(b', '('));
    }
}
