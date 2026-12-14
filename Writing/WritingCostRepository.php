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

use CatalogAssistant\Model\WritingCost;
use CatalogAssistant\Model\WritingCostQuery;

/**
 * What each AI call cost, by model: the base of the estimate of the next run. Costs are decimal texts, summed by bcmath.
 */
final readonly class WritingCostRepository
{
    public const WRITING = 'writing';
    public const TRANSLATION = 'translation';
    private const LAST_CALLS = 10;

    /**
     * @param int $units the number of sheets in the call, for one language
     */
    public function record(int $supplierModelId, string $kind, int $units, string $cost): void
    {
        (new WritingCost())->setSupplierModelId($supplierModelId)->setKind($kind)->setUnits($units)->setCost($cost)->save();
    }

    /**
     * The mean cost of one sheet in one language over the last calls of a model, to eight decimals;
     * null when the model has no history. Without a kind, the calls of every kind count.
     */
    public function averagePerUnit(int $supplierModelId, ?string $kind = null): ?string
    {
        $query = WritingCostQuery::create()->filterBySupplierModelId($supplierModelId)->orderById('desc')->limit(self::LAST_CALLS);

        if (null !== $kind) {
            $query->filterByKind($kind);
        }

        $cost = '0';
        $units = 0;

        foreach ($query->find() as $call) {
            $cost = bcadd($cost, $call->getCost(), 8);
            $units += $call->getUnits();
        }

        if (0 === $units) {
            return null;
        }

        return bcadd(bcdiv($cost, (string) $units, 10), '0.000000005', 8);
    }
}
