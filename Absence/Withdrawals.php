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

use CatalogAssistant\Event\SheetsPublishedEvent;
use CatalogAssistant\Model\Map\SheetStateTableMap;
use CatalogAssistant\Sheet\Review\ReviewScope;
use CatalogAssistant\Sheet\SheetStateRepository;
use CatalogAssistant\Sheet\SheetStatus;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Event\Product\ProductDeleteEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\SharedCache\SharedCacheInvalidator;
use Thelia\Core\SharedCache\SharedCacheKey;
use Thelia\Domain\Media\PendingMediaDeletions;
use Thelia\Log\Tlog;
use Thelia\Model\Map\ProductTableMap;
use Thelia\Model\ProductQuery;

/**
 * Takes products of a supplier offline, brings them back, and deletes them when a person asks for it. Nothing here
 * deletes a product on its own.
 */
final readonly class Withdrawals
{
    public const BACK_IN_THE_FILE = 'The product is back in the supplier file: it stays offline until you put it online';
    public const REASON = 'withdrawn';

    private const SLICE = 500;

    public function __construct(
        private AbsentProducts $absent,
        private SheetStateRepository $sheets,
        private SharedCacheInvalidator $sharedCache,
        private EventDispatcherInterface $dispatcher,
        private int $slice = self::SLICE,
    ) {
    }

    /**
     * Takes offline the products of the model that are online and that the list does not hold. The list counts them
     * slice by slice: a run that was cut leaves the right number for the one that resumes it.
     *
     * @param int                   $atMost never more products than this
     * @param \Closure(): bool|null $stop   asked before each slice is written, once its rows are locked
     *
     * @return int how many were taken offline
     */
    public function withdrawAbsent(int $listId, int $supplierModelId, int $atMost, ?\Closure $stop = null): int
    {
        $withdrawn = 0;
        $last = 0;
        $stopped = false;

        while (!$stopped && $withdrawn < $atMost && [] !== $slice = $this->absent->after($listId, $supplierModelId, $last, $this->slice)) {
            $last = $slice[\count($slice) - 1];
            $hidden = $this->transaction(function (ConnectionInterface $connection) use ($listId, $slice, $supplierModelId, $atMost, $withdrawn, $stop, &$stopped): array {
                $locked = $this->lockedSheets($connection, $slice, $supplierModelId);
                $products = \array_slice($this->products($connection, $locked, 1), 0, $atMost - $withdrawn);
                $stopped = null !== $stop && $stop();

                if ([] === $products || $stopped) {
                    return [];
                }

                // The state to come back to is read before the state is written: a product already withdrawn keeps the first one
                $connection->prepare(
                    'UPDATE `catalog_assistant_sheet_state` SET `state_before_withdrawal` = IF(`state` = ?, `state_before_withdrawal`, `state`), `state` = ?, `withdrawn_at` = NOW(), `updated_at` = NOW()'
                    .' WHERE `product_id` IN ('.ReviewScope::placeholders($products).')',
                )->execute([SheetStatus::Withdrawn->value, SheetStatus::Withdrawn->value, ...$products]);
                ProductQuery::create()->filterById($products, Criteria::IN)->update(['Visible' => 0, 'UpdatedAt' => date('Y-m-d H:i:s')], $connection);
                $connection->prepare('UPDATE `catalog_assistant_file_list` SET `withdrawn_count` = `withdrawn_count` + ?, `updated_at` = NOW() WHERE `id` = ?')->execute([\count($products), $listId]);

                return $products;
            });

            $withdrawn += \count($hidden);
            $this->purge($hidden);
        }

        return $withdrawn;
    }

    /**
     * A withdrawn product the list holds again leaves the withdrawn ones: it stays offline, to review.
     *
     * @return int how many are to review
     */
    public function bringBack(int $listId, int $supplierModelId): int
    {
        $this->absent->forgetWithdrawalOfOnline($listId, $supplierModelId);
        $returned = 0;
        $last = 0;

        while ([] !== $slice = $this->absent->returningAfter($listId, $supplierModelId, $last, self::SLICE)) {
            $last = $slice[\count($slice) - 1];
            SheetStateTableMap::clearInstancePool();

            $this->transaction(function (ConnectionInterface $connection) use ($listId, $slice): void {
                foreach ($slice as $productId) {
                    $this->sheets->set($productId, SheetStatus::ToReview, [self::REASON => self::BACK_IN_THE_FILE] + $this->sheets->reasonsOf($productId));
                }

                $this->forgetWithdrawal($connection, $slice);
                $connection->prepare('UPDATE `catalog_assistant_file_list` SET `returned_count` = `returned_count` + ?, `updated_at` = NOW() WHERE `id` = ?')->execute([\count($slice), $listId]);
            });
            $returned += \count($slice);
        }

        return $returned;
    }

    /**
     * Puts withdrawn products of the model online again, in the state they had. Products of another model, or not
     * withdrawn, are left alone.
     *
     * @param list<int> $productIds
     *
     * @return int how many left the withdrawn ones
     */
    public function restore(int $supplierModelId, array $productIds): int
    {
        if ([] === $productIds) {
            return 0;
        }

        [$restored, $shown] = $this->transaction(function (ConnectionInterface $connection) use ($supplierModelId, $productIds): array {
            $withdrawn = $this->lockedSheets($connection, $productIds, $supplierModelId, SheetStatus::Withdrawn);

            if ([] === $withdrawn) {
                return [[], []];
            }

            $hidden = $this->products($connection, $withdrawn, 0);

            if ([] !== $hidden) {
                ProductQuery::create()->filterById($hidden, Criteria::IN)->update(['Visible' => 1, 'UpdatedAt' => date('Y-m-d H:i:s')], $connection);
            }

            $connection->prepare('UPDATE `catalog_assistant_sheet_state` SET `state` = COALESCE(`state_before_withdrawal`, ?), `updated_at` = NOW() WHERE `product_id` IN ('.ReviewScope::placeholders($withdrawn).')')
                ->execute([SheetStatus::Online->value, ...$withdrawn]);
            $this->forgetWithdrawal($connection, $withdrawn);

            return [$withdrawn, $hidden];
        });

        if ([] !== $shown) {
            $this->purge($shown);
            $this->dispatcher->dispatch(new SheetsPublishedEvent($shown, $supplierModelId));
        }

        return \count($restored);
    }

    /**
     * Deletes for good, through the event of the shop. Each product is checked again right before, its sheet and its row
     * locked until it is gone: it has to be withdrawn, offline and of this model, else it is kept.
     *
     * @param list<int> $productIds
     *
     * @return array{deleted: int, kept: list<string>} the references of the products kept
     */
    public function delete(int $supplierModelId, array $productIds): array
    {
        $deleted = 0;
        $kept = [];

        foreach (array_values(array_unique($productIds)) as $productId) {
            $reference = $this->reference($productId);

            if (null === $reference) {
                continue;
            }

            // The media of the product wait for this transaction, not for the one the deletion opens inside it
            PendingMediaDeletions::begin();

            try {
                $gone = $this->transaction(function (ConnectionInterface $connection) use ($productId, $supplierModelId): bool {
                    if ([] === $this->products($connection, $this->lockedSheets($connection, [$productId], $supplierModelId, SheetStatus::Withdrawn), 0)) {
                        return false;
                    }

                    // What was read before the locks is read again
                    ProductTableMap::clearInstancePool();
                    SheetStateTableMap::clearInstancePool();
                    $this->dispatcher->dispatch(new ProductDeleteEvent($productId), TheliaEvents::PRODUCT_DELETE);

                    return true;
                });
            } catch (\Throwable $failure) {
                PendingMediaDeletions::rollBack();
                Tlog::getInstance()->error(\sprintf('Catalog assistant: the product %d could not be deleted: %s', $productId, $failure));
                $kept[] = $reference;

                continue;
            }

            PendingMediaDeletions::commit($this->dispatcher);

            if ($gone) {
                ++$deleted;
            } else {
                $kept[] = $reference;
            }
        }

        ProductTableMap::clearInstancePool();
        SheetStateTableMap::clearInstancePool();

        return ['deleted' => $deleted, 'kept' => $kept];
    }

    /**
     * @param list<int> $productIds
     *
     * @return list<int> those that are withdrawn, offline and of this model
     */
    public function deletable(int $supplierModelId, array $productIds): array
    {
        return array_values(array_filter(array_unique($productIds), fn (int $productId): bool => $this->isDeletable($productId, $supplierModelId)));
    }

    private function isDeletable(int $productId, int $supplierModelId): bool
    {
        $statement = Propel::getConnection()->prepare(
            'SELECT 1 FROM `catalog_assistant_sheet_state` s INNER JOIN `product` p ON p.`id` = s.`product_id`'
            .' WHERE s.`product_id` = ? AND s.`created_by_model_id` = ? AND s.`state` = ? AND p.`visible` = 0',
        );
        $statement->execute([$productId, $supplierModelId, SheetStatus::Withdrawn->value]);

        return false !== $statement->fetch();
    }

    private function reference(int $productId): ?string
    {
        $statement = Propel::getConnection()->prepare('SELECT `ref` FROM `product` WHERE `id` = ?');
        $statement->execute([$productId]);
        $reference = $statement->fetch(\PDO::FETCH_COLUMN);

        return false === $reference || null === $reference ? null : (string) $reference;
    }

    /**
     * @param list<int> $productIds
     *
     * @return list<int> the products this model created, and in the state asked, locked until the commit
     */
    private function lockedSheets(ConnectionInterface $connection, array $productIds, int $supplierModelId, ?SheetStatus $status = null): array
    {
        $statement = $connection->prepare('SELECT `product_id`, `state`, `created_by_model_id` FROM `catalog_assistant_sheet_state` WHERE `product_id` IN ('.ReviewScope::placeholders($productIds).') FOR UPDATE');
        $statement->execute($productIds);
        $locked = [];

        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if ($supplierModelId === (int) $row['created_by_model_id'] && (null === $status || $status->value === $row['state'])) {
                $locked[] = (int) $row['product_id'];
            }
        }

        return $locked;
    }

    /**
     * @param list<int> $productIds
     *
     * @return list<int> those whose visibility is the one asked, locked until the commit
     */
    private function products(ConnectionInterface $connection, array $productIds, int $visible): array
    {
        if ([] === $productIds) {
            return [];
        }

        $statement = $connection->prepare('SELECT `id` FROM `product` WHERE `id` IN ('.ReviewScope::placeholders($productIds).') AND `visible` = ? FOR UPDATE');
        $statement->execute([...$productIds, $visible]);

        return array_map(intval(...), $statement->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * @param list<int> $productIds
     */
    private function forgetWithdrawal(ConnectionInterface $connection, array $productIds): void
    {
        $connection->prepare('UPDATE `catalog_assistant_sheet_state` SET `withdrawn_at` = NULL, `state_before_withdrawal` = NULL WHERE `product_id` IN ('.ReviewScope::placeholders($productIds).')')->execute($productIds);
    }

    /**
     * @template T
     *
     * @param \Closure(ConnectionInterface): T $work
     *
     * @return T
     */
    private function transaction(\Closure $work): mixed
    {
        $connection = Propel::getWriteConnection(ProductTableMap::DATABASE_NAME);
        $connection->beginTransaction();

        try {
            $result = $work($connection);
            $connection->commit();
        } catch (\Throwable $exception) {
            $connection->rollBack();

            throw $exception;
        } finally {
            ProductTableMap::clearInstancePool();
            SheetStateTableMap::clearInstancePool();
        }

        return $result;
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

        if ([] !== $keys) {
            $this->sharedCache->purge(array_keys($keys));
        }
    }
}
