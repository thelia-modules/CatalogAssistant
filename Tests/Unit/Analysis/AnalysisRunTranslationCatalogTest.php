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

use PHPUnit\Framework\TestCase;

final class AnalysisRunTranslationCatalogTest extends TestCase
{
    /** English texts of the background analysis that go to a developer, never to the merchant */
    private const NOT_DISPLAYED = [
        'A run that was just created is missing.',
    ];

    public function testEveryMessageTheBackgroundAnalysisCanShowIsTranslatedInBothLocales(): void
    {
        $missing = [];

        foreach (['fr_FR', 'en_US'] as $locale) {
            $catalog = require \dirname(__DIR__, 3).'/I18n/backOffice/default-twig/'.$locale.'.php';

            foreach (array_keys(self::messages()) as $text) {
                if (!isset($catalog[$text]) || '' === $catalog[$text]) {
                    $missing[$locale][] = $text;
                }
            }
        }

        self::assertSame([], $missing, 'Messages without a translation');
    }

    public function testTheFrenchTextsAreNotTheEnglishOnes(): void
    {
        $french = require \dirname(__DIR__, 3).'/I18n/backOffice/default-twig/fr_FR.php';

        foreach (array_keys(self::messages()) as $text) {
            self::assertNotSame($text, $french[$text] ?? $text, $text);
        }
    }

    public function testTheScanFindsTheMessagesTheLauncherAndTheRunnerCanGive(): void
    {
        $found = array_keys(self::messages());

        self::assertContains('An analysis of this deposit is already waiting or running.', $found);
        self::assertContains('Only an analysis that waits or has failed can be started again.', $found);
        self::assertContains('The analysis stopped on an unexpected error. Try again, and tell the person who looks after the shop if it lasts.', $found);
        self::assertGreaterThanOrEqual(7, \count($found));
    }

    /**
     * @return array<string, string> message => file
     */
    private static function messages(): array
    {
        $messages = [];

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(\dirname(__DIR__, 3).'/Analysis/Run', \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ('php' !== $file->getExtension()) {
                continue;
            }

            preg_match_all("/'((?:[^'\\\\]|\\\\.)*)'/", (string) file_get_contents($file->getPathname()), $matches);

            foreach ($matches[1] as $literal) {
                $text = str_replace("\\'", "'", $literal);

                if (1 === preg_match('/^[A-Z][a-z]+ .{8,}/', $text) && !str_contains($text, '%') && !\in_array($text, self::NOT_DISPLAYED, true)) {
                    $messages[$text] = $file->getFilename();
                }
            }
        }

        return $messages;
    }
}
