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

namespace CatalogAssistant\Sheet\Review;

use CatalogAssistant\Event\SheetsPublishedEvent;
use CatalogAssistant\Model\Map\SheetStateTableMap;
use CatalogAssistant\Model\SheetStateQuery;
use CatalogAssistant\Sheet\SheetStatus;
use CatalogAssistant\Supplier\SupplierModelRepository;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Propel;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\SharedCache\SharedCacheInvalidator;
use Thelia\Core\SharedCache\SharedCacheKey;
use Thelia\Model\Map\ProductTableMap;
use Thelia\Model\ProductQuery;

/**
 * What the merchant decides on the sheets of a supplier model: validate them, then put them online. A sheet only moves
 * forward (imported or to review, validated, online); a sheet of another model is never touched.
 */
final readonly class SheetReviewActions
{
    private const SLICE = 200;
    private const IDENTIFIER_CHUNK = 1000;

    public function __construct(
        private SupplierModelRepository $models,
        private SharedCacheInvalidator $sharedCache,
        private PublicationJournal $journal,
        private EventDispatcherInterface $dispatcher,
    ) {
    }

    /**
     * Validates the sheets of the model among the products given, whether they are imported or to review: the box a
     * merchant ticks is the decision. Products of another model, or already validated or online, are ignored.
     *
     * @param list<int> $productIds
     *
     * @return int how many sheets were validated
     */
    public function validate(int $supplierModelId, array $productIds): int
    {
        $validated = 0;
        $connection = Propel::getWriteConnection(SheetStateTableMap::DATABASE_NAME);
        $connection->beginTransaction();

        try {
            foreach (array_chunk(array_values(array_unique(array_map('intval', $productIds))), self::IDENTIFIER_CHUNK) as $chunk) {
                $validated += SheetStateQuery::create()
                    ->filterBySupplierModelId($supplierModelId)
                    ->filterByProductId($chunk, Criteria::IN)
                    ->filterByState([SheetStatus::Imported->value, SheetStatus::ToReview->value], Criteria::IN)
                    ->update(['State' => SheetStatus::Validated->value], $connection);
            }

            $connection->commit();
        } catch (\Throwable $exception) {
            $connection->rollBack();

            throw $exception;
        } finally {
            SheetStateTableMap::clearInstancePool();
        }

        return $validated;
    }

    /**
     * Validates every imported sheet of the filter. A sheet to review stays so: it asks for a box ticked on purpose.
     *
     * @return int how many sheets were validated
     */
    public function validateAll(SheetReviewFilter $filter): int
    {
        if (null !== $filter->status && SheetStatus::Imported !== $filter->status) {
            return 0;
        }

        [$conditions, $values] = ReviewScope::conditions(new SheetReviewFilter($filter->supplierModelId, $filter->templateId, SheetStatus::Imported, $filter->locale));
        $statement = Propel::getWriteConnection(SheetStateTableMap::DATABASE_NAME)->prepare(
            'UPDATE `catalog_assistant_sheet_state` s INNER JOIN `product` p ON p.`id` = s.`product_id`'
            .' SET s.`state` = ?, s.`updated_at` = NOW() WHERE '.$conditions,
        );
        $statement->execute([SheetStatus::Validated->value, ...$values]);
        SheetStateTableMap::clearInstancePool();

        return $statement->rowCount();
    }

    /**
     * Puts the validated sheets of the model online, by slices of 200 sheets, each in its own transaction. The product
     * is made visible, never toggled: a product already visible stays visible. The pages of the shop that show the
     * products made visible are purged from the shared cache, as the core does for a product it changes, and a
     * SheetsPublishedEvent tells the other modules which products they are, after each slice.
     *
     * @param int $templateId a product template, 0 for the sheets without one, -1 for all of them
     */
    public function publish(int $supplierModelId, int $templateId): PublishResult
    {
        [$conditions, $values] = ReviewScope::conditions(new SheetReviewFilter($supplierModelId, $templateId, SheetStatus::Validated, ''));
        $published = 0;
        $alreadyOnline = 0;

        while ([] !== $slice = $this->nextSlice($conditions, $values)) {
            [$madeVisible, $wasVisible] = $this->publishSlice($supplierModelId, $slice);
            $published += \count($madeVisible);
            $alreadyOnline += $wasVisible;

            // Every sheet of the slice was validated a moment ago: none left to move means another writer got them first.
            if ([] === $madeVisible && 0 === $wasVisible) {
                break;
            }

            if ([] !== $madeVisible) {
                $this->purge($madeVisible);
                $this->dispatcher->dispatch(new SheetsPublishedEvent($madeVisible, $supplierModelId));
            }
        }

        $result = new PublishResult($published, $alreadyOnline);

        if ($published + $alreadyOnline > 0) {
            $this->journal->record($supplierModelId, $this->models->find($supplierModelId)?->name ?? '', $result);
        }

        return $result;
    }

    /**
     * @param list<int|string> $values
     *
     * @return list<int> product ids
     */
    private function nextSlice(string $conditions, array $values): array
    {
        $statement = Propel::getConnection()->prepare(
            'SELECT s.`product_id` FROM `catalog_assistant_sheet_state` s INNER JOIN `product` p ON p.`id` = s.`product_id`'
            .' WHERE '.$conditions.\sprintf(' ORDER BY s.`product_id` LIMIT %d', self::SLICE),
        );
        $statement->execute($values);

        return array_map('intval', $statement->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * The rows are locked first, by their primary or unique key and before any other read of the transaction: two
     * administrators putting the same sheets online wait for each other, and the second finds them online already.
     *
     * @param list<int> $productIds
     *
     * @return array{0: list<int>, 1: int} the products made visible, and how many were visible already
     */
    private function publishSlice(int $supplierModelId, array $productIds): array
    {
        $connection = Propel::getWriteConnection(ProductTableMap::DATABASE_NAME);
        $connection->beginTransaction();

        try {
            $locked = $connection->prepare('SELECT `product_id`, `state`, `supplier_model_id` FROM `catalog_assistant_sheet_state` WHERE `product_id` IN ('.ReviewScope::placeholders($productIds).') FOR UPDATE');
            $locked->execute($productIds);
            $validated = [];

            foreach ($locked->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                if (SheetStatus::Validated->value === $row['state'] && $supplierModelId === (int) $row['supplier_model_id']) {
                    $validated[] = (int) $row['product_id'];
                }
            }

            $madeVisible = [];
            $wasVisible = 0;

            if ([] !== $validated) {
                $products = $connection->prepare('SELECT `id`, `visible` FROM `product` WHERE `id` IN ('.ReviewScope::placeholders($validated).') FOR UPDATE');
                $products->execute($validated);

                foreach ($products->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                    1 === (int) $row['visible'] ? ++$wasVisible : $madeVisible[] = (int) $row['id'];
                }

                if ([] !== $madeVisible) {
                    ProductQuery::create()->filterById($madeVisible, Criteria::IN)->update(['Visible' => 1, 'UpdatedAt' => date('Y-m-d H:i:s')], $connection);
                }

                SheetStateQuery::create()->filterByProductId($validated, Criteria::IN)->update(['State' => SheetStatus::Online->value], $connection);
            }

            $connection->commit();
        } catch (\Throwable $exception) {
            $connection->rollBack();

            throw $exception;
        } finally {
            ProductTableMap::clearInstancePool();
            SheetStateTableMap::clearInstancePool();
        }

        return [$madeVisible, $wasVisible];
    }

    /**
     * @param list<int> $productIds
     */
    private function purge(array $productIds): void
    {
        $keys = [];

        foreach ($productIds as $productId) {
            foreach (SharedCacheKey::forChange('product', $productId) as $key) {
                $keys[$key] = true;
            }
        }

        $this->sharedCache->purge(array_keys($keys));
    }
}
