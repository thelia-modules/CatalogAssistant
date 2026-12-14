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

namespace CatalogAssistant\Referential;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * What the shop holds today, in one locale: the categories, attributes, features, brands and templates a supplier file can be matched to.
 */
#[Exclude]
final readonly class ShopSnapshot
{
    /**
     * @param list<array{id: int, path: string, parentId: int, visible: bool}>                                         $categories
     * @param list<array{id: int, title: string, values: list<array{id: int, title: string}>}>                         $attributes
     * @param list<array{id: int, title: string, values: list<array{id: int, title: string}>, templateIds: list<int>}> $features
     * @param list<array{id: int, title: string}>                                                                      $brands
     * @param list<array{id: int, name: string}>                                                                       $templates
     */
    public function __construct(
        public array $categories,
        public array $attributes,
        public array $features,
        public array $brands,
        public array $templates,
    ) {
    }
}
