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

namespace CatalogAssistant\Writing;

/**
 * The name of a language in English, for an instruction to the AI: a locale code alone is easy to overlook.
 */
final readonly class LanguageName
{
    public static function of(string $locale): string
    {
        $name = class_exists(\Locale::class) ? \Locale::getDisplayLanguage($locale, 'en') : '';

        return '' === $name || $name === $locale ? $locale : \sprintf('%s (%s)', $name, $locale);
    }
}
