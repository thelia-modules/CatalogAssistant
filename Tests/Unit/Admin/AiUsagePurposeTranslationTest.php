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

use PHPUnit\Framework\TestCase;

/**
 * The register of the AI usages reads the purpose of a usage in the catalog of its module, in the language of the
 * administrator: the module holds the purpose of each of its usages in both of its languages.
 */
final class AiUsagePurposeTranslationTest extends TestCase
{
    private const MODULE = __DIR__.'/../../..';

    /**
     * @return list<string>
     */
    private static function declaredPurposes(): array
    {
        $purposes = [];

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator((string) realpath(self::MODULE), \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ('php' !== $file->getExtension() || str_contains(substr($file->getPathname(), \strlen((string) realpath(self::MODULE))), '/Tests/') || str_contains(substr($file->getPathname(), \strlen((string) realpath(self::MODULE))), '/I18n/')) {
                continue;
            }

            if (0 < preg_match_all('/#\\[AsAiUsage\\(.*?purpose: \'((?:[^\'\\\\]|\\\\.)*)\'/s', (string) file_get_contents($file->getPathname()), $found)) {
                array_push($purposes, ...array_map(static fn (string $purpose): string => str_replace("\\'", "'", $purpose), $found[1]));
            }
        }

        return $purposes;
    }

    public function testTheModuleDeclaresItsFiveUsages(): void
    {
        self::assertCount(5, self::declaredPurposes());
    }

    public function testEveryPurposeIsTranslatedInBothLanguagesOfTheModule(): void
    {
        $missing = [];

        foreach (['fr_FR', 'en_US'] as $locale) {
            $catalog = require self::MODULE.'/I18n/'.$locale.'.php';

            foreach (self::declaredPurposes() as $purpose) {
                if (!isset($catalog[$purpose]) || '' === $catalog[$purpose]) {
                    $missing[$locale][] = $purpose;
                }
            }
        }

        self::assertSame([], $missing);
    }

    public function testTheFrenchPurposeIsNotTheEnglishSentence(): void
    {
        $french = require self::MODULE.'/I18n/fr_FR.php';

        foreach (self::declaredPurposes() as $purpose) {
            self::assertNotSame($purpose, $french[$purpose] ?? $purpose);
        }
    }
}
