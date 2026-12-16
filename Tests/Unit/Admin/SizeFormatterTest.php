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

use CatalogAssistant\Admin\SizeFormatter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\Loader\ArrayLoader;
use Symfony\Component\Translation\Translator;

final class SizeFormatterTest extends TestCase
{
    private function formatter(string $locale): SizeFormatter
    {
        $translator = new Translator($locale);
        $translator->addLoader('array', new ArrayLoader());
        $translator->addResource('array', require \dirname(__DIR__, 3).'/I18n/backOffice/default-twig/'.$locale.'.php', $locale, 'catalogassistant.bo.default-twig');

        return new SizeFormatter($translator);
    }

    /**
     * @return iterable<string, array{string, int, string}>
     */
    public static function sizes(): iterable
    {
        yield 'french bytes' => ['fr_FR', 36, '36 o'];
        yield 'french bytes again' => ['fr_FR', 916, '916 o'];
        yield 'french kilobytes with a decimal comma' => ['fr_FR', 67700, '66,1 Ko'];
        yield 'french gigabytes' => ['fr_FR', 2 * 1024 ** 3, '2 Go'];
        yield 'english bytes' => ['en_US', 36, '36 B'];
        yield 'english kilobytes with a decimal point' => ['en_US', 67700, '66.1 KB'];
        yield 'english gigabytes' => ['en_US', 2 * 1024 ** 3, '2 GB'];
    }

    #[DataProvider('sizes')]
    public function testASizeIsWrittenInTheLanguageOfTheInterface(string $locale, int $bytes, string $expected): void
    {
        self::assertSame($expected, $this->formatter($locale)->format($bytes));
    }

    public function testTheMegabytesOfAnAnnouncedLimitKeepTwoDecimalsAndNoGrouping(): void
    {
        self::assertSame('99,75', $this->formatter('fr_FR')->megabytes(100 * 1024 ** 2 - 256 * 1024));
        self::assertSame('99.75', $this->formatter('en_US')->megabytes(100 * 1024 ** 2 - 256 * 1024));
        self::assertSame('2048', $this->formatter('fr_FR')->megabytes(2 * 1024 ** 3));
    }
}
