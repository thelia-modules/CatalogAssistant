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

final class SizeTwigExtension extends AbstractExtension
{
    public function __construct(private readonly SizeFormatter $sizes)
    {
    }

    public function getFilters(): array
    {
        return [new TwigFilter('catalog_assistant_size', $this->sizes->format(...))];
    }
}
