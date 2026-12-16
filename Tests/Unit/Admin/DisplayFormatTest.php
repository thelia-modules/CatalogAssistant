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

namespace CatalogAssistant\Tests\Unit\Admin;

use CatalogAssistant\Admin\CostFormatter;
use CatalogAssistant\Admin\LanguageName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\Translator;

/**
 * What the merchant reads for a sum the AI cost and for a language: a sum of money and a name, in the language of the
 * interface, never "0.000000" nor "fr_FR".
 */
final class DisplayFormatTest extends TestCase
{
    #[DataProvider('costs')]
    public function testACostIsASumOfMoneyWithTwoDecimals(string $locale, ?string $cost, string $expected): void
    {
        self::assertSame($expected, str_replace("\u{a0}", ' ', (new CostFormatter(new Translator($locale)))->format($cost)));
    }

    /**
     * @return iterable<string, array{string, ?string, string}>
     */
    public static function costs(): iterable
    {
        yield 'nothing in French' => ['fr_FR', '0.000000', '0,00 $'];
        yield 'nothing in English' => ['en_US', '0.000000', '$0.00'];
        yield 'less than a cent' => ['fr_FR', '0.004000', '< 0,01 $'];
        yield 'less than a cent in English' => ['en_US', '0.000001', '< $0.01'];
        yield 'a cent' => ['fr_FR', '0.010000', '0,01 $'];
        yield 'rounded to the nearest cent' => ['fr_FR', '0.063234', '0,06 $'];
        yield 'rounded up at half a cent' => ['fr_FR', '12.345000', '12,35 $'];
        yield 'thousands' => ['en_US', '1234.5', '$1,234.50'];
        yield 'a text that is no number is left as it is' => ['fr_FR', 'unknown', 'unknown'];
        yield 'no cost' => ['fr_FR', null, ''];
    }

    #[DataProvider('languages')]
    public function testALanguageIsNamedInTheLanguageOfTheInterface(string $interface, string $code, string $expected): void
    {
        self::assertSame($expected, (new LanguageName(new Translator($interface)))->of($code));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function languages(): iterable
    {
        yield 'French in French' => ['fr_FR', 'fr_FR', 'Français'];
        yield 'Spanish in French' => ['fr_FR', 'es_ES', 'Espagnol'];
        yield 'Italian in French' => ['fr_FR', 'it_IT', 'Italien'];
        yield 'English in French' => ['fr_FR', 'en_US', 'Anglais'];
        yield 'German in English' => ['en_US', 'de_DE', 'German'];
        yield 'a code nobody knows stays as it is' => ['fr_FR', 'zz_ZZ', 'zz_ZZ'];
        yield 'nothing' => ['fr_FR', '', ''];
    }
}
