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

namespace CatalogAssistant\Admin;

use Symfony\Contracts\Translation\LocaleAwareInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The name of a language for the merchant ("French", "Spanish"), in the language of the interface, for the code the
 * shop and the files use ("fr_FR"). A code nobody knows stays as it is.
 */
final readonly class LanguageName
{
    public function __construct(private TranslatorInterface $translator)
    {
    }

    public function of(string $locale): string
    {
        if ('' === trim($locale) || !class_exists(\Locale::class)) {
            return $locale;
        }

        $language = (string) \Locale::getPrimaryLanguage($locale);
        $name = (string) \Locale::getDisplayLanguage($locale, $this->translator instanceof LocaleAwareInterface ? $this->translator->getLocale() : 'en_US');

        if ('' === $name || $name === $language || $name === $locale) {
            return $locale;
        }

        return mb_strtoupper(mb_substr($name, 0, 1)).mb_substr($name, 1);
    }
}
