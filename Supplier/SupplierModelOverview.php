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

namespace CatalogAssistant\Supplier;

use CatalogAssistant\Sheet\SheetStatus;
use Propel\Runtime\Propel;

/**
 * The supplier models with the figures the list of models shows: how many sheets each one holds, how many of them wait
 * for a review, and when files were last dropped for it.
 */
final readonly class SupplierModelOverview
{
    public function __construct(private SupplierModelRepository $models)
    {
    }

    /**
     * @return list<array{model: SupplierModelDefinition, sheets: int, toReview: int, withdrawn: int, lastDepositAt: ?\DateTimeImmutable}>
     */
    public function all(): array
    {
        $counts = $this->counts();
        $deposits = $this->lastDepositDates();
        $overview = [];

        foreach ($this->models->all() as $model) {
            $overview[] = [
                'model' => $model,
                'sheets' => $counts[$model->id]['sheets'] ?? 0,
                'toReview' => $counts[$model->id]['toReview'] ?? 0,
                'withdrawn' => $counts[$model->id]['withdrawn'] ?? 0,
                'lastDepositAt' => $deposits[$model->id] ?? null,
            ];
        }

        return $overview;
    }

    /**
     * A withdrawn product is counted apart: it is no longer a sheet of the catalog the merchant works on.
     *
     * @return array<int, array{sheets: int, toReview: int, withdrawn: int}> by model id, one grouped query for all the models
     */
    private function counts(): array
    {
        $statement = Propel::getConnection()->prepare(
            'SELECT s.`supplier_model_id`, SUM(CASE WHEN s.`state` <> ? THEN 1 ELSE 0 END) AS `sheets`, SUM(CASE WHEN s.`state` = ? THEN 1 ELSE 0 END) AS `to_review`'
            .' FROM `catalog_assistant_sheet_state` s INNER JOIN `product` p ON p.`id` = s.`product_id` WHERE s.`supplier_model_id` IS NOT NULL GROUP BY s.`supplier_model_id`',
        );
        $statement->execute([SheetStatus::Withdrawn->value, SheetStatus::ToReview->value]);
        $counts = [];

        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $counts[(int) $row['supplier_model_id']] = ['sheets' => (int) $row['sheets'], 'toReview' => (int) $row['to_review'], 'withdrawn' => 0];
        }

        // Withdrawn products belong to the model that created them, whatever model follows their sheet now
        $statement = Propel::getConnection()->prepare(
            'SELECT s.`created_by_model_id`, COUNT(*) AS `withdrawn` FROM `catalog_assistant_sheet_state` s INNER JOIN `product` p ON p.`id` = s.`product_id`'
            .' WHERE s.`created_by_model_id` IS NOT NULL AND s.`state` = ? AND p.`visible` = 0 GROUP BY s.`created_by_model_id`',
        );
        $statement->execute([SheetStatus::Withdrawn->value]);

        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $modelId = (int) $row['created_by_model_id'];
            $counts[$modelId] = ['withdrawn' => (int) $row['withdrawn']] + ($counts[$modelId] ?? ['sheets' => 0, 'toReview' => 0]);
        }

        return $counts;
    }

    /**
     * @return array<int, \DateTimeImmutable> by model id, one grouped query for all the models
     */
    private function lastDepositDates(): array
    {
        $statement = Propel::getConnection()->prepare(
            'SELECT `supplier_model_id`, MAX(`created_at`) AS `last_deposit_at` FROM `catalog_assistant_deposit`'
            .' WHERE `supplier_model_id` IS NOT NULL GROUP BY `supplier_model_id`',
        );
        $statement->execute();
        $dates = [];

        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $dates[(int) $row['supplier_model_id']] = new \DateTimeImmutable($row['last_deposit_at']);
        }

        return $dates;
    }
}
