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

namespace CatalogAssistant\FeatureReference;

/**
 * Reads the texts of an AI answer. A problem is reported by the place of the text, never by the text itself: the
 * message of a refusal goes back to the AI, and the text may come from a supplier file.
 */
final readonly class AnswerText
{
    /**
     * A name or a value as the shop can store it, or null.
     */
    public static function clean(mixed $text, bool $isValue = false): ?string
    {
        if (!\is_string($text)) {
            return null;
        }

        $text = trim($text);

        if ('' === $text || mb_strlen($text) > Limits::TEXT_LENGTH || 1 === preg_match('/[\x00-\x1F\x7F]/', $text)) {
            return null;
        }

        return $isValue && str_contains($text, ValueSplitter::SEPARATOR) ? null : $text;
    }

    /**
     * The list of {locale, text} of an answer, as a map locale => text.
     *
     * @param list<string> $allowed the locales that may be answered
     * @param list<string> $errors  receives the problems
     *
     * @return array<string, string>
     */
    public static function byLocale(mixed $list, array $allowed, bool $isValue, string $where, array &$errors): array
    {
        if (!\is_array($list) || !array_is_list($list)) {
            $errors[] = $where.': the translations are a list of locale and text';

            return [];
        }

        $found = [];

        foreach ($list as $item) {
            $locale = \is_array($item) ? ($item['locale'] ?? null) : null;

            if (!\is_string($locale) || !\in_array($locale, $allowed, true)) {
                $errors[] = $where.': a translation names a locale that was not asked for';

                continue;
            }

            if (isset($found[$locale])) {
                $errors[] = $where.': the locale '.$locale.' is translated twice';

                continue;
            }

            $text = self::clean($item['text'] ?? null, $isValue);

            if (null === $text) {
                $errors[] = $where.': the text in '.$locale.' is empty, longer than 255 characters, holds a control character'.($isValue ? ' or the character |' : '');

                continue;
            }

            $found[$locale] = $text;
        }

        return $found;
    }
}
