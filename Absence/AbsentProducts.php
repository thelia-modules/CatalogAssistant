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

namespace CatalogAssistant\Absence;

use CatalogAssistant\Sheet\SheetStatus;
use Propel\Runtime\Propel;

/**
 * Compares the products the imports of a supplier model created with the references of a list, in the database: one
 * query whatever the number of products, no query per product. A product made by hand, created by another supplier or
 * of unknown origin is not one of them, whatever model follows its sheet.
 */
final readonly class AbsentProducts
{
    public const EXAMPLES = 5;

    private const FROM = ' FROM `catalog_assistant_sheet_state` s INNER JOIN `product` p ON p.`id` = s.`product_id`';

    /** A product is in the file under its own reference or under the one of any of its sale elements */
    private const PRESENT = '(EXISTS (SELECT 1 FROM `catalog_assistant_file_reference` r WHERE r.`list_id` = ? AND r.`reference` = p.`ref`)'
        .' OR EXISTS (SELECT 1 FROM `product_sale_elements` e INNER JOIN `catalog_assistant_file_reference` er ON er.`list_id` = ? AND er.`reference` = e.`ref` WHERE e.`product_id` = p.`id`))';

    /**
     * @return int the products of the model that are online
     */
    public function onlineCount(int $supplierModelId): int
    {
        return (int) $this->fetch('SELECT COUNT(*)'.self::FROM.' WHERE s.`created_by_model_id` = ? AND p.`visible` = 1', [$supplierModelId])[0];
    }

    /**
     * @return int the products of the model online that the list does not hold
     */
    public function count(int $listId, int $supplierModelId): int
    {
        return (int) $this->fetch('SELECT COUNT(*)'.self::FROM.' WHERE s.`created_by_model_id` = ? AND p.`visible` = 1 AND NOT '.self::PRESENT, [$supplierModelId, $listId, $listId])[0];
    }

    /**
     * @return list<string> the first references of the products of the model online that the list does not hold
     */
    public function examples(int $listId, int $supplierModelId): array
    {
        return array_map(strval(...), $this->fetch('SELECT p.`ref`'.self::FROM.' WHERE s.`created_by_model_id` = ? AND p.`visible` = 1 AND NOT '.self::PRESENT.\sprintf(' ORDER BY p.`ref` LIMIT %d', self::EXAMPLES), [$supplierModelId, $listId, $listId]));
    }

    /**
     * @return list<int> the next products to take offline, by identifier
     */
    public function after(int $listId, int $supplierModelId, int $productId, int $limit): array
    {
        return array_map(intval(...), $this->fetch('SELECT p.`id`'.self::FROM.' WHERE s.`created_by_model_id` = ? AND p.`visible` = 1 AND p.`id` > ? AND NOT '.self::PRESENT.\sprintf(' ORDER BY p.`id` LIMIT %d', $limit), [$supplierModelId, $productId, $listId, $listId]));
    }

    /**
     * @return int the products the model follows, online and not in the list, that no import is known to have created
     */
    public function unknownOriginCount(int $listId, int $supplierModelId): int
    {
        return (int) $this->fetch('SELECT COUNT(*)'.self::FROM.' WHERE s.`supplier_model_id` = ? AND s.`created_by_model_id` IS NULL AND p.`visible` = 1 AND NOT '.self::PRESENT, [$supplierModelId, $listId, $listId])[0];
    }

    /**
     * @return int the withdrawn products of the model, still offline, that the list holds again
     */
    public function returningCount(int $listId, int $supplierModelId): int
    {
        return (int) $this->fetch('SELECT COUNT(*)'.self::FROM.' WHERE s.`created_by_model_id` = ? AND s.`state` = ? AND p.`visible` = 0 AND '.self::PRESENT, [$supplierModelId, SheetStatus::Withdrawn->value, $listId, $listId])[0];
    }

    /**
     * @return list<int> the next withdrawn products the list holds again, by identifier
     */
    public function returningAfter(int $listId, int $supplierModelId, int $productId, int $limit): array
    {
        return array_map(intval(...), $this->fetch('SELECT p.`id`'.self::FROM.' WHERE s.`created_by_model_id` = ? AND s.`state` = ? AND p.`visible` = 0 AND p.`id` > ? AND '.self::PRESENT.\sprintf(' ORDER BY p.`id` LIMIT %d', $limit), [$supplierModelId, SheetStatus::Withdrawn->value, $productId, $listId, $listId]));
    }

    /**
     * A withdrawn product that was put online by hand and is in the file again: it is no longer withdrawn, and keeps
     * the state it had.
     */
    public function forgetWithdrawalOfOnline(int $listId, int $supplierModelId): void
    {
        Propel::getConnection()->prepare(
            'UPDATE `catalog_assistant_sheet_state` s INNER JOIN `product` p ON p.`id` = s.`product_id`'
            .' SET s.`state` = COALESCE(s.`state_before_withdrawal`, ?), s.`state_before_withdrawal` = NULL, s.`withdrawn_at` = NULL, s.`updated_at` = NOW()'
            .' WHERE s.`created_by_model_id` = ? AND s.`state` = ? AND p.`visible` = 1 AND '.self::PRESENT,
        )->execute([SheetStatus::Online->value, $supplierModelId, SheetStatus::Withdrawn->value, $listId, $listId]);
    }

    /**
     * @param list<int|string> $values
     *
     * @return list<mixed>
     */
    private function fetch(string $sql, array $values): array
    {
        $statement = Propel::getConnection()->prepare($sql);
        $statement->execute($values);

        return $statement->fetchAll(\PDO::FETCH_COLUMN);
    }
}
