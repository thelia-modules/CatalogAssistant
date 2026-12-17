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

use CatalogAssistant\Admin\Presenter\TooManyExclusions;
use PHPUnit\Framework\TestCase;

/**
 * The deposit, series and feature reference screens: every sentence of their templates, controllers and presenters is a
 * key of both catalogs.
 */
final class ScreenTranslationCatalogTest extends TestCase
{
    private const MODULE = __DIR__.'/../../..';

    public function testEveryMessageOfTheScreensIsTranslatedInBothLocales(): void
    {
        $missing = [];

        foreach (['fr_FR', 'en_US'] as $locale) {
            $catalog = require self::MODULE.'/I18n/backOffice/default-twig/'.$locale.'.php';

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
        $french = require self::MODULE.'/I18n/backOffice/default-twig/fr_FR.php';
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

    public function testTheMessagesOfTheCategoryChoicesAreTranslatedForReal(): void
    {
        $english = require self::MODULE.'/I18n/backOffice/default-twig/en_US.php';
        $french = require self::MODULE.'/I18n/backOffice/default-twig/fr_FR.php';

        foreach ([TooManyExclusions::TEMPLATE, '%count% categories carry this name, all are kept out'] as $text) {
            self::assertArrayHasKey($text, $english);
            self::assertArrayHasKey($text, $french);
            self::assertNotSame($text, $french[$text], 'the French is not the English sentence');

            foreach (['%maximum%', '%count%'] as $placeholder) {
                self::assertSame(str_contains($text, $placeholder), str_contains($french[$text], $placeholder));
            }
        }
    }

    public function testTheScanFindsTheMessages(): void
    {
        $messages = array_keys(self::messages());

        self::assertContains('Tick the box to confirm that the catalog may be changed', $messages, 'a message of a controller');
        self::assertContains('What each column of the file holds', $messages, 'a message of a template');
        self::assertContains('The analysis is waiting: no worker took it yet', $messages);
        self::assertContains('Save the settings', $messages, 'a message of the settings screen');
        self::assertContains('The writing guide and each example hold at most 4000 characters', $messages, 'a message of the settings presenter');
        self::assertGreaterThanOrEqual(80, \count($messages));
    }

    /**
     * @return array<string, string> message => file
     */
    private static function messages(): array
    {
        $messages = [];
        $templates = glob(self::MODULE.'/templates/backOffice/default-twig/CatalogAssistant/{deposit,series,features,models}/*.twig', \GLOB_BRACE) ?: [];

        foreach ($templates as $file) {
            preg_match_all("/'((?:[^'\\\\]|\\\\.)*)'\\s*\\|\\s*trans\\(/", (string) file_get_contents($file), $matches);

            foreach ($matches[1] as $literal) {
                $messages[str_replace("\\'", "'", $literal)] = basename($file);
            }
        }

        $sources = [
            ...(glob(self::MODULE.'/Controller/Admin/{Deposit,Series,FeatureReference,ModelSettings}Controller.php', \GLOB_BRACE) ?: []),
            ...(glob(self::MODULE.'/Admin/Presenter/{Deposit,Series,Feature,ModelSettings}*.php', \GLOB_BRACE) ?: []),
        ];

        foreach ($sources as $file) {
            preg_match_all("/'((?:[^'\\\\]|\\\\.)*)'/", (string) file_get_contents($file), $matches);

            foreach ($matches[1] as $literal) {
                $text = str_replace("\\'", "'", $literal);

                if (1 === preg_match('/^(?:[A-Z][a-z]+|%\w+%) .{8,}/', $text) && !str_starts_with($text, 'Catalog assistant:') && !str_contains($text, 'bin/console')) {
                    $messages[$text] = basename($file);
                }
            }
        }

        return $messages;
    }
}
