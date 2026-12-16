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

use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

final class DisplayTwigExtension extends AbstractExtension
{
    public function __construct(
        private readonly CostFormatter $costs,
        private readonly LanguageName $languages,
    ) {
    }

    public function getFilters(): array
    {
        return [
            new TwigFilter('catalog_assistant_cost', $this->costs->format(...)),
            new TwigFilter('catalog_assistant_language', $this->languages->of(...)),
        ];
    }
}
