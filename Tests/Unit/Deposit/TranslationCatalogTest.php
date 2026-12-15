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

namespace CatalogAssistant\Tests\Unit\Deposit;

use PHPUnit\Framework\TestCase;

final class TranslationCatalogTest extends TestCase
{
    public function testEveryMessageOfTheDepositIsTranslatedInBothLocales(): void
    {
        $missing = [];

        foreach (['fr_FR', 'en_US'] as $locale) {
            $catalog = require \dirname(__DIR__, 3).'/I18n/backOffice/default-twig/'.$locale.'.php';

            foreach (self::messages() as $text => $file) {
                if (!isset($catalog[$text]) || '' === $catalog[$text]) {
                    $missing[$locale][$text] = $file;
                }
            }
        }

        self::assertSame([], $missing, 'Messages without a translation');
    }

    public function testEveryPlaceholderOfAMessageSurvivesItsTranslation(): void
    {
        $french = require \dirname(__DIR__, 3).'/I18n/backOffice/default-twig/fr_FR.php';
        $lost = [];

        foreach (self::messages() as $text => $file) {
            preg_match_all('/%\w+%/', $text, $placeholders);

            foreach ($placeholders[0] as $placeholder) {
                if (!str_contains((string) ($french[$text] ?? ''), $placeholder)) {
                    $lost[$text][] = $placeholder;
                }
            }
        }

        self::assertSame([], $lost);
    }

    public function testTheScanFindsTheMessages(): void
    {
        self::assertContains('The simulation is too old: simulate again', array_keys(self::messages()));
        self::assertContains('Choose between 1 and %max% files', array_keys(self::messages()));
        self::assertGreaterThanOrEqual(20, \count(self::messages()));
    }

    /**
     * @return array<string, string> message => file
     */
    private static function messages(): array
    {
        $messages = [];

        foreach (glob(\dirname(__DIR__, 3).'/Deposit/*.php') ?: [] as $file) {
            preg_match_all("/'((?:[^'\\\\]|\\\\.)*)'/", (string) file_get_contents($file), $matches);

            foreach ($matches[1] as $literal) {
                $text = str_replace("\\'", "'", $literal);

                if (1 === preg_match('/^[A-Z][a-z]+ .{8,}/', $text) && !str_contains($text, 'catalog-assistant')) {
                    $messages[$text] = basename($file);
                }
            }
        }

        return $messages;
    }
}
