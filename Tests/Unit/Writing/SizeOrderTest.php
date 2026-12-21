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

namespace CatalogAssistant\Tests\Unit\Writing;

use CatalogAssistant\Writing\SizeOrder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SizeOrderTest extends TestCase
{
    /**
     * @return iterable<string, array{list<string>, list<string>}>
     */
    public static function sizes(): iterable
    {
        yield 'alphabetical order is not the natural one' => [['2XL', 'L', 'S', 'XL'], ['S', 'L', 'XL', '2XL']];
        yield 'the whole range of letters' => [['3XL', 'XL', 'XXS', 'M', 'S', 'XS', 'L', '2XL'], ['XXS', 'XS', 'S', 'M', 'L', 'XL', '2XL', '3XL']];
        yield 'two ways to write a size' => [['XXXL', 'XXL', '4XL', 'XL'], ['XL', 'XXL', 'XXXL', '4XL']];
        yield 'the small sizes written with a number' => [['XS', '3XS', '2XS', 'S'], ['3XS', '2XS', 'XS', 'S']];
        yield 'lower case and spaces' => [['xl', ' m ', '2 xl', 's'], ['s', ' m ', 'xl', '2 xl']];
        yield 'numbers after the letters, from the smallest' => [['42', '40', 'M', '41,5', '9', 'L'], ['M', 'L', '9', '40', '41,5', '42']];
        yield 'decimal numbers with a dot' => [['10.5', '9', '10'], ['9', '10', '10.5']];
        yield 'a value that is no size keeps the order of the file, after the recognised sizes' => [['Unique', 'L', 'Sur mesure', 'S', 'Autre'], ['S', 'L', 'Unique', 'Sur mesure', 'Autre']];
        yield 'values that are no size at all keep their order' => [['Titane', 'Noir', 'Argent'], ['Titane', 'Noir', 'Argent']];
        yield 'a letter that is not a size' => [['XM', 'M', '1XL'], ['M', 'XM', '1XL']];
        yield 'nothing' => [[], []];
    }

    /**
     * @param list<string> $given
     * @param list<string> $expected
     */
    #[DataProvider('sizes')]
    public function testTheSizesAreInTheirNaturalOrder(array $given, array $expected): void
    {
        self::assertSame($expected, SizeOrder::sort($given));
    }
}
