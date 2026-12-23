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

namespace CatalogAssistant\Tests\Unit\Ai;

use CatalogAssistant\Ai\MonthlyCeiling;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MonthlyCeilingAmountTest extends TestCase
{
    #[DataProvider('amounts')]
    public function testAnAmountTakesAPointOrACommaAndNothingElse(string $typed, ?string $amount): void
    {
        self::assertSame($amount, MonthlyCeiling::amountOf($typed));
    }

    public static function amounts(): iterable
    {
        yield 'whole' => ['2', '2'];
        yield 'point' => ['2.50', '2.5'];
        yield 'comma' => [' 0,75 ', '0.75'];
        yield 'whole ending in zero' => ['10', '10'];
        yield 'empty is no ceiling' => ['', '0'];
        yield 'zero is no ceiling' => ['0', '0'];
        yield 'zero with decimals' => ['0,00', '0'];
        yield 'negative' => ['-1', null];
        yield 'text' => ['two', null];
        yield 'two separators' => ['1.000,50', null];
        yield 'exponent' => ['1e3', null];
        yield 'too large' => ['1000000', null];
    }
}
