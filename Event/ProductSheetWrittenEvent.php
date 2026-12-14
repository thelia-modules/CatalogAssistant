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
 * Dispatched once a product sheet is written from a row of a supplier file, created or updated.
 * A module of the project completes there what only the project knows: a barcode kept by another module,
 * associated content such as a size guide, accessories.
 */
#[Exclude]
final class ProductSheetWrittenEvent extends Event
{
    /**
     * @param array<string, string> $cells the row as the import read it, by header, after the rules
     */
    public function __construct(
        public readonly int $productId,
        public readonly int $productSaleElementsId,
        public readonly bool $created,
        public readonly array $cells,
        public readonly ?int $supplierModelId,
    ) {
    }
}
