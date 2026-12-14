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

use PHPUnit\Framework\TestCase;

final class FeatureReferenceTranslationCatalogTest extends TestCase
{
    public function testEveryMessageOfTheMappingTableIsTranslatedInBothLocales(): void
    {
        $missing = [];

        foreach (['fr_FR', 'en_US'] as $locale) {
            $catalog = require \dirname(__DIR__, 3).'/I18n/backOffice/default-twig/'.$locale.'.php';

            foreach (self::templates() as $template) {
                if (!isset($catalog[$template]) || '' === $catalog[$template]) {
                    $missing[$locale][] = $template;
                }
            }
        }

        self::assertSame([], $missing, 'Messages without a translation');
    }

    public function testTheFrenchTextsAreNotTheEnglishOnesAndKeepTheirPlaceholders(): void
    {
        $french = require \dirname(__DIR__, 3).'/I18n/backOffice/default-twig/fr_FR.php';

        foreach (self::templates() as $template) {
            self::assertNotSame($template, $french[$template] ?? $template, $template);
            preg_match_all('/%\w+%/', $template, $expected);
            preg_match_all('/%\w+%/', $french[$template] ?? '', $found);
            self::assertEqualsCanonicalizing($expected[0], $found[0], $template);
        }
    }

    public function testTheScanFindsTheTemplatesTheReaderCanGive(): void
    {
        $found = self::templates();

        self::assertContains('The mapping table holds more than %limit% rows.', $found);
        self::assertGreaterThanOrEqual(10, \count($found));
    }

    /**
     * @return list<string>
     */
    private static function templates(): array
    {
        $templates = [];

        foreach (glob(\dirname(__DIR__, 3).'/FeatureReference/*.php') ?: [] as $file) {
            if (preg_match_all("/new InvalidMappingTable\\(\\s*'((?:[^'\\\\]|\\\\.)*)'/", (string) file_get_contents($file), $matches)) {
                foreach ($matches[1] as $template) {
                    $templates[] = str_replace("\\'", "'", $template);
                }
            }
        }

        return array_values(array_unique($templates));
    }
}
