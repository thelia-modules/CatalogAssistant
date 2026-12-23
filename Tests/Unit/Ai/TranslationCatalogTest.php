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

use PHPUnit\Framework\TestCase;

final class TranslationCatalogTest extends TestCase
{
    /** English texts of the AI layer that are sent to the AI and never shown to the merchant */
    private const NOT_DISPLAYED = [
        'The previous answer was refused: ',
        'the answer holds no structured data',
        'the answer was cut before its end',
        '. Answer again with the whole corrected result.',
        'The module does not stream.',
        'No scripted response left.',
        'Catalog assistant: the AI call of the usage "{usage}" failed: {cause}',
        'Catalog assistant: an answer of the AI to the usage "{usage}" was refused (try {attempt}, AI usage log {log}, {count} error(s)): {errors}',
    ];

    public function testEveryMessageTheAiLayerCanShowIsTranslatedInBothLocales(): void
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

    public function testTheCatalogsDeclareTheSameKeys(): void
    {
        $french = require \dirname(__DIR__, 3).'/I18n/backOffice/default-twig/fr_FR.php';
        $english = require \dirname(__DIR__, 3).'/I18n/backOffice/default-twig/en_US.php';

        self::assertSame([], array_values(array_diff(array_keys($english), array_keys($french))));
        self::assertSame([], array_values(array_diff(array_keys($french), array_keys($english))));
    }

    public function testTheScanFindsTheMessagesOfTheFailureReasons(): void
    {
        self::assertContains('The AI provider does not answer right now. Try again in a few minutes.', array_keys(self::messages()));
        self::assertGreaterThanOrEqual(9, \count(self::messages()));
    }

    /**
     * @return array<string, string> message => file
     */
    private static function messages(): array
    {
        $messages = [];

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(\dirname(__DIR__, 3).'/Ai', \FilesystemIterator::SKIP_DOTS)) as $file) {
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
