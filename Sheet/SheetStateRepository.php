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

namespace CatalogAssistant\Sheet;

use CatalogAssistant\Model\SheetState;
use CatalogAssistant\Model\SheetStateQuery;
use Propel\Runtime\Propel;

/**
 * The state of each product sheet the module handles. The state lives here, never in a category of the shop tree.
 */
final readonly class SheetStateRepository
{
    /**
     * @param array<string, string>|null $reasons why a sheet is to be reviewed, by field
     */
    public function set(int $productId, SheetStatus $status, ?array $reasons = null, ?int $supplierModelId = null): void
    {
        $row = SheetStateQuery::create()->findOneByProductId($productId) ?? (new SheetState())->setProductId($productId);

        $row
            ->setState($status->value)
            ->setReasons(null === $reasons ? null : json_encode($reasons, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE))
            ->setSupplierModelId($supplierModelId ?? $row->getSupplierModelId())
            ->save();
    }

    /**
     * The supplier model whose import created the product: written once, never replaced.
     */
    public function noteOrigin(int $productId, int $supplierModelId): void
    {
        Propel::getConnection()->prepare('UPDATE `catalog_assistant_sheet_state` SET `created_by_model_id` = ? WHERE `product_id` = ? AND `created_by_model_id` IS NULL')->execute([$supplierModelId, $productId]);
    }

    public function statusOf(int $productId): ?SheetStatus
    {
        $state = SheetStateQuery::create()->findOneByProductId($productId)?->getState();

        return null === $state ? null : SheetStatus::from($state);
    }

    /**
     * @return array<string, string>
     */
    public function reasonsOf(int $productId): array
    {
        $json = SheetStateQuery::create()->findOneByProductId($productId)?->getReasons();

        return null === $json ? [] : json_decode($json, true, 8, \JSON_THROW_ON_ERROR);
    }
}
