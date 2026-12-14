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

use Thelia\Model\Lang;

/**
 * The languages of the shop: the default one is always written, the other active ones are chosen at each launch.
 */
final readonly class ShopLanguages
{
    public function defaultLocale(): string
    {
        return Lang::getDefaultLanguage()->getLocale();
    }

    /**
     * @return list<string>
     */
    public function activeLocales(): array
    {
        $locales = [];

        foreach (Lang::getActiveLangs() as $language) {
            $locales[] = $language->getLocale();
        }

        return $locales;
    }
}
