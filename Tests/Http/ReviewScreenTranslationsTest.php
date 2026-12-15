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

namespace CatalogAssistant\Tests\Http;

use CatalogAssistant\Sheet\SheetStatus;
use CatalogAssistant\Writing\WritingStatus;
use PHPUnit\Framework\TestCase;

/**
 * Everything the screens of the models, the writing and the review say is translated in both languages, with the same
 * placeholders.
 */
final class ReviewScreenTranslationsTest extends TestCase
{
    private const SAME_IN_BOTH_LANGUAGES = ['visible', 'Actions'];
    private const FIELD_LABELS = ['Every line', 'Parent reference', 'Writing', 'Category', 'Brand', 'Template', 'Feature'];

    public function testEveryMessageOfTheScreensIsTranslatedInBothLanguagesWithTheSamePlaceholders(): void
    {
        $english = require \dirname(__DIR__, 2).'/I18n/backOffice/default-twig/en_US.php';
        $french = require \dirname(__DIR__, 2).'/I18n/backOffice/default-twig/fr_FR.php';
        $missing = [];
        $untranslated = [];
        $placeholders = [];

        foreach ($this->messages() as $message) {
            foreach (['en_US' => $english, 'fr_FR' => $french] as $locale => $catalog) {
                if ('' === ($catalog[$message] ?? '')) {
                    $missing[$locale][] = $message;
                }
            }

            if (isset($french[$message]) && $french[$message] === $message && !\in_array($message, self::SAME_IN_BOTH_LANGUAGES, true) && str_contains($message, ' ')) {
                $untranslated[] = $message;
            }

            if (isset($english[$message], $french[$message]) && $this->placeholdersOf($english[$message]) !== $this->placeholdersOf($french[$message])) {
                $placeholders[] = $message;
            }
        }

        self::assertSame([], $missing, 'Messages without a translation');
        self::assertSame([], $untranslated, 'Messages left in English in the French catalog');
        self::assertSame([], $placeholders, 'Messages whose translation has other placeholders');
    }

    public function testTheScanFindsTheMessagesOfTheTemplatesAndOfTheControllers(): void
    {
        $messages = $this->messages();

        self::assertContains('Validate all', $messages, 'a template');
        self::assertContains('Tick the sheets to validate', $messages, 'the review controller');
        self::assertContains('Tick the box to confirm that you accept the estimated cost', $messages, 'the writing controller');
        self::assertContains('The supplier model "%name%" was deleted', $messages, 'the index controller');
        self::assertContains('writing.status.paused', $messages);
        self::assertContains('sheet.status.to_review', $messages);
        self::assertGreaterThan(100, \count($messages));
    }

    /**
     * @return list<string>
     */
    private function messages(): array
    {
        $root = \dirname(__DIR__, 2);
        $messages = [];

        foreach (['models', 'writing', 'review'] as $folder) {
            foreach (glob($root.'/templates/backOffice/default-twig/CatalogAssistant/'.$folder.'/*.twig') ?: [] as $file) {
                preg_match_all("/'((?:[^'\\\\]|\\\\.)*)'\\s*\\|\\s*trans\\(/", (string) file_get_contents($file), $found);
                array_push($messages, ...array_map(static fn (string $text): string => str_replace("\\'", "'", $text), $found[1]));
            }
        }

        foreach (['IndexController', 'WritingController', 'ReviewController'] as $controller) {
            preg_match_all("/'((?:[^'\\\\]|\\\\.)*)'/", (string) file_get_contents($root.'/Controller/Admin/'.$controller.'.php'), $found);

            foreach ($found[1] as $literal) {
                $text = str_replace("\\'", "'", $literal);

                if (1 === preg_match('/^[A-Z][a-z]+ .{8,}/', $text) && 1 !== preg_match('/%[ds]/', $text) && !str_contains($text, '\\') && !str_starts_with($text, 'CatalogAssistant')) {
                    $messages[] = $text;
                }
            }
        }

        array_push($messages, ...self::FIELD_LABELS);
        array_push($messages, ...array_map(static fn (WritingStatus $status): string => 'writing.status.'.$status->value, WritingStatus::cases()));
        array_push($messages, ...array_map(static fn (SheetStatus $status): string => 'sheet.status.'.$status->value, SheetStatus::cases()));

        return array_values(array_unique($messages));
    }

    /**
     * @return list<string>
     */
    private function placeholdersOf(string $text): array
    {
        preg_match_all('/%\w+%/', $text, $found);
        sort($found[0]);

        return $found[0];
    }
}
