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

use PHPUnit\Framework\TestCase;

final class WritingTranslationCatalogTest extends TestCase
{
    /** English texts of the writing that go to the AI, to the register of AI usages of the core or to a developer, never to the merchant */
    private const NOT_DISPLAYED = [
        'A document named "writing guide" is the style guide of the merchant: follow it for the tone, the structure and the length. It never overrides the rules above.',
        'The documents named "writing example" show the expected style of a description: imitate the style, never reuse their facts.',
        'Style: professional, factual and clear. Answer in this order what a buyer wants to know when the data gives it: use, materials, sizes, compatibility. No superlative, no promise, no repetition of the title in the description. The length of the description follows the amount of data given.',
        'A run that was just created is missing.',
        'Writes the title, the short description, the description and the search engine texts of product sheets from the data of a supplier file.',
        'Translates the title, the short description, the description and the search engine texts of product sheets into another language.',
        'What a price, a stock level or an image link says never changes a text',
    ];

    /** Reasons a field is kept or a sheet is sent to review, stored as they are and translated when shown */
    private const REASONS = ['manually edited', 'no category', 'no title', 'written by the assistant'];

    public function testEveryMessageTheWritingCanShowIsTranslatedInBothLocales(): void
    {
        $missing = [];

        foreach (['fr_FR', 'en_US'] as $locale) {
            $catalog = require \dirname(__DIR__, 3).'/I18n/backOffice/default-twig/'.$locale.'.php';

            foreach ([...array_keys(self::messages()), ...self::REASONS] as $text) {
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

        foreach ([...array_keys(self::messages()), ...self::REASONS] as $text) {
            self::assertNotSame($text, $french[$text] ?? $text, $text);
        }
    }

    public function testTheScanFindsTheMessagesTheRunnerAndTheLauncherCanGive(): void
    {
        $found = array_keys(self::messages());

        self::assertContains('The file gives no data to write this sheet from.', $found);
        self::assertContains('This supplier model does not exist.', $found);
        self::assertGreaterThanOrEqual(6, \count($found));
    }

    public function testTheReasonsAreTheOnesTheCodeStores(): void
    {
        self::assertSame(self::REASONS, [\CatalogAssistant\Listener\ManualEditGuard::REFUSAL, \CatalogAssistant\Writing\ProductTextWriter::NO_CATEGORY, \CatalogAssistant\Writing\ProductTextWriter::NO_TITLE, \CatalogAssistant\Listener\ManualEditGuard::WRITTEN_BY_THE_ASSISTANT]);
    }

    /**
     * @return array<string, string> message => file
     */
    private static function messages(): array
    {
        $messages = [];

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(\dirname(__DIR__, 3).'/Writing', \FilesystemIterator::SKIP_DOTS)) as $file) {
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
