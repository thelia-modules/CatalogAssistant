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

namespace CatalogAssistant\Event;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Dispatched after each slice of products a merchant put online from the review, once the slice is committed. The
 * products were made visible by a direct update, not by the product toggle of the core: a module that follows the
 * visibility of products (indexer, sitemap, feed) listens here. Only the products that became visible are listed,
 * never one that was visible already.
 */
#[Exclude]
final class SheetsPublishedEvent extends Event
{
    /**
     * @param list<int> $productIds
     */
    public function __construct(
        public readonly array $productIds,
        public readonly int $supplierModelId,
    ) {
    }
}
