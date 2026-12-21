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

use CatalogAssistant\Model\Map\WritingItemTableMap;
use CatalogAssistant\Model\Map\WritingRunTableMap;
use CatalogAssistant\Model\WritingItem;
use CatalogAssistant\Model\WritingItemQuery;
use CatalogAssistant\Model\WritingRun;
use CatalogAssistant\Model\WritingRunQuery;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Propel;

/**
 * The runs, and the sheets each one has to write or has written.
 */
final readonly class WritingRunRepository
{
    /**
     * A run that says it runs and has not beaten for this long lost its worker (killed, out of memory, out of time).
     * The worker beats before each call of the AI, and one call lasts at most four HTTP requests (two tries, each with
     * the retry of the gateway) of at most five minutes each: twenty minutes. Twenty-five minutes leaves a margin, so a
     * worker that is only waiting for the provider is never taken for a dead one.
     */
    public const STALE_AFTER_SECONDS = 1500;

    public const ABANDONED = 'The run lost its worker, and its sheets went to a new run.';

    /**
     * @param list<string> $locales    languages to translate into, besides the default one
     * @param list<int>    $productIds
     */
    public function create(int $supplierModelId, array $locales, array $productIds, ?int $adminId): WritingRun
    {
        $connection = Propel::getConnection();
        $connection->beginTransaction();

        try {
            $this->abandonStale($supplierModelId);

            $run = (new WritingRun())
                ->setSupplierModelId($supplierModelId)
                ->setLocales(json_encode($locales, \JSON_THROW_ON_ERROR))
                ->setStatus([] === $productIds ? WritingStatus::Done->value : WritingStatus::Queued->value)
                ->setAdminId($adminId);
            $run->save();

            foreach ($productIds as $productId) {
                (new WritingItem())
                    ->setRunId($run->getId())
                    ->setProductId($productId)
                    ->setStatus(WritingItemStatus::Pending->value)
                    ->setLocalesDone('[]')
                    ->save();
            }

            $connection->commit();
        } catch (\Throwable $exception) {
            $connection->rollBack();

            throw $exception;
        }

        return $run;
    }

    public function find(int $runId): ?WritingRun
    {
        return WritingRunQuery::create()->findPk($runId);
    }

    /**
     * The most recent run of the model, the one created last.
     */
    public function latestOfModel(int $supplierModelId): ?WritingRun
    {
        return WritingRunQuery::create()
            ->filterBySupplierModelId($supplierModelId)
            ->orderById(Criteria::DESC)
            ->findOne();
    }

    private static function now(): string
    {
        return (new \DateTimeImmutable())->format('Y-m-d H:i:s');
    }

    /**
     * The moment before which a beat is too old: a run last seen before it has no worker any more.
     */
    public static function staleLimit(): string
    {
        return (new \DateTimeImmutable())->modify('-'.self::STALE_AFTER_SECONDS.' seconds')->format('Y-m-d H:i:s');
    }

    /**
     * Takes a run that waits, is paused, or runs without a worker, once: a second worker handed the same run finds it
     * taken. The worker that takes it gets a new token, and every later write of the run is made under that token, so a
     * worker that was thought dead and is not finds its writes refused.
     */
    public function claim(int $runId): ?WritingRun
    {
        $token = bin2hex(random_bytes(16));
        $extra = ['HeartbeatAt' => self::now(), 'OwnerToken' => $token];

        $taken = $this->setStatus($runId, WritingStatus::Running, [WritingStatus::Queued->value, WritingStatus::Paused->value], $extra)
            || $this->setStatus($runId, WritingStatus::Running, [], $extra, true);

        if (!$taken) {
            return null;
        }

        $run = $this->find($runId);

        return $token === $run?->getOwnerToken() ? $run : null;
    }

    /**
     * Puts a run that stopped back in the queue, and says whether it could. A run put back loses its owner: a worker
     * that is still on it can write nothing more.
     */
    public function requeue(int $runId): bool
    {
        return $this->setStatus($runId, WritingStatus::Queued, [WritingStatus::Queued->value, WritingStatus::Paused->value, WritingStatus::Failed->value], ['OwnerToken' => null])
            || $this->setStatus($runId, WritingStatus::Queued, [], ['OwnerToken' => null], true);
    }

    /**
     * Fails the runs of the model that say they run and have not beaten for too long, and takes their owner: the
     * sheets they held go to the run being created, and a worker that is still on them writes nothing more.
     */
    private function abandonStale(int $supplierModelId): void
    {
        WritingRunQuery::create()
            ->filterBySupplierModelId($supplierModelId)
            ->where(
                '(catalog_assistant_writing_run.status = ? AND (catalog_assistant_writing_run.heartbeat_at IS NULL OR catalog_assistant_writing_run.heartbeat_at < ?))',
                [WritingStatus::Running->value, self::staleLimit()],
            )
            ->update(['Status' => WritingStatus::Failed->value, 'Message' => self::ABANDONED, 'OwnerToken' => null]);
        WritingRunTableMap::clearInstancePool();
    }

    /**
     * Tells the run is alive, and that this worker still owns it: the worker beats before each call of the AI.
     *
     * @throws RunLost
     */
    public function beat(WritingRun $run): void
    {
        $this->owned($run, 'UPDATE `catalog_assistant_writing_run` SET `heartbeat_at` = ? WHERE `id` = ? AND `owner_token` = ?', [self::now()]);
    }

    /**
     * @param list<string>         $from  statuses the run may be in
     * @param array<string, mixed> $extra more columns to set
     * @param bool                 $stale instead of $from: the run is said to run and has not beaten for too long
     */
    private function setStatus(int $runId, WritingStatus $to, array $from, array $extra = [], bool $stale = false): bool
    {
        $query = WritingRunQuery::create()->filterById($runId);

        if ($stale) {
            $query->where(
                '(catalog_assistant_writing_run.status = ? AND (catalog_assistant_writing_run.heartbeat_at IS NULL OR catalog_assistant_writing_run.heartbeat_at < ?))',
                [WritingStatus::Running->value, self::staleLimit()],
            );
        } else {
            $query->filterByStatus($from, Criteria::IN);
        }

        $changed = $query->update(['Status' => $to->value, 'Message' => null] + $extra);
        WritingRunTableMap::clearInstancePool();

        return 1 === $changed;
    }

    /**
     * @throws RunLost
     */
    public function stop(WritingRun $run, WritingStatus $status, ?string $message = null): void
    {
        $this->owned($run, 'UPDATE `catalog_assistant_writing_run` SET `status` = ?, `message` = ? WHERE `id` = ? AND `owner_token` = ?', [$status->value, $message]);
    }

    /**
     * Adds to the cost of the run in one statement, so that two additions never overwrite each other.
     *
     * @throws RunLost
     */
    public function addCost(WritingRun $run, string $cost): void
    {
        $this->owned(
            $run,
            'UPDATE `catalog_assistant_writing_run` SET `cost` = CAST(CAST(`cost` AS DECIMAL(24,6)) + CAST(? AS DECIMAL(24,6)) AS CHAR) WHERE `id` = ? AND `owner_token` = ?',
            [$cost],
        );
    }

    /**
     * Runs an update of the run under the token of the worker, and refuses it when the run has another owner. A
     * statement that changes nothing is not a refusal: the owner is read again to tell them apart.
     *
     * @param list<mixed> $values the values of the statement before the run id and the token
     *
     * @throws RunLost
     */
    private function owned(WritingRun $run, string $sql, array $values): void
    {
        $token = $run->getOwnerToken();
        $connection = Propel::getConnection();
        $statement = $connection->prepare($sql);
        $statement->execute([...$values, $run->getId(), $token]);

        if (null === $token || (0 === $statement->rowCount() && !$this->owns($run))) {
            throw RunLost::of($run->getId());
        }

        WritingRunTableMap::clearInstancePool();
    }

    private function owns(WritingRun $run): bool
    {
        $statement = Propel::getConnection()->prepare('SELECT COUNT(*) FROM `catalog_assistant_writing_run` WHERE `id` = ? AND `owner_token` = ?');
        $statement->execute([$run->getId(), $run->getOwnerToken()]);

        return 1 === (int) $statement->fetchColumn();
    }

    /**
     * Updates an item of the run under the token of the worker.
     *
     * @param array<string, string|null> $values column => value
     *
     * @throws RunLost
     */
    private function ownedItem(WritingRun $run, WritingItem $item, array $values): void
    {
        $assignments = implode(', ', array_map(static fn (string $column): string => '`'.$column.'` = ?', array_keys($values)));
        $statement = Propel::getConnection()->prepare(
            'UPDATE `catalog_assistant_writing_item` SET '.$assignments.' WHERE `id` = ? AND `run_id` IN (SELECT `id` FROM `catalog_assistant_writing_run` WHERE `id` = ? AND `owner_token` = ?)',
        );
        $statement->execute([...array_values($values), $item->getId(), $run->getId(), $run->getOwnerToken()]);

        if (null === $run->getOwnerToken() || (0 === $statement->rowCount() && !$this->owns($run))) {
            throw RunLost::of($run->getId());
        }

        WritingItemTableMap::clearInstancePool();
    }

    /**
     * @return list<string>
     */
    public function localesOf(WritingRun $run): array
    {
        return json_decode($run->getLocales(), true, 4, \JSON_THROW_ON_ERROR);
    }

    /**
     * @return list<WritingItem> in the order the sheets were put in the run
     */
    public function pendingItems(WritingRun $run): array
    {
        return array_values(WritingItemQuery::create()
            ->filterByRunId($run->getId())
            ->filterByStatus(WritingItemStatus::Pending->value)
            ->orderById()
            ->find()
            ->getData());
    }

    /**
     * @return list<string>
     */
    public function localesDone(WritingItem $item): array
    {
        return json_decode($item->getLocalesDone(), true, 4, \JSON_THROW_ON_ERROR);
    }

    /**
     * @throws RunLost
     */
    public function localeDone(WritingRun $run, WritingItem $item, string $locale): void
    {
        $done = $this->localesDone($item);

        if (!\in_array($locale, $done, true)) {
            $done[] = $locale;
            $encoded = json_encode($done, \JSON_THROW_ON_ERROR);
            $this->ownedItem($run, $item, ['locales_done' => $encoded, 'updated_at' => self::now()]);
            $item->setLocalesDone($encoded)->resetModified();
        }
    }

    /**
     * Records what the writing of a language kept, by field with its reason: an empty list says that the language was
     * written in this run and that nothing was kept, so that what an earlier run kept for it is no longer remembered.
     *
     * @param array<string, string> $kept reason by field
     */
    public function keep(WritingRun $run, WritingItem $item, string $locale, array $kept): void
    {
        $all = null === $item->getKept() ? [] : json_decode($item->getKept(), true, 4, \JSON_THROW_ON_ERROR);
        $all[$locale] = $kept;
        $encoded = json_encode($all, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE);
        $this->ownedItem($run, $item, ['kept' => $encoded, 'updated_at' => self::now()]);
        $item->setKept($encoded)->resetModified();
    }

    /**
     * @throws RunLost
     */
    public function finish(WritingRun $run, WritingItem $item): void
    {
        $this->ownedItem($run, $item, ['status' => WritingItemStatus::Written->value, 'updated_at' => self::now()]);
        $item->setStatus(WritingItemStatus::Written->value)->resetModified();
    }

    /**
     * @throws RunLost
     */
    public function review(WritingRun $run, WritingItem $item, string $reason): void
    {
        $this->ownedItem($run, $item, ['status' => WritingItemStatus::ToReview->value, 'reason' => $reason, 'updated_at' => self::now()]);
        $item->setStatus(WritingItemStatus::ToReview->value)->setReason($reason)->resetModified();
    }

    public function progress(int $runId): ?WritingProgress
    {
        $run = $this->find($runId);

        if (null === $run) {
            return null;
        }

        $counts = array_fill_keys(array_column(WritingItemStatus::cases(), 'value'), 0);

        foreach (WritingItemQuery::create()->filterByRunId($runId)->withColumn('COUNT(*)', 'total')->groupByStatus()->select(['Status', 'total'])->find() as $row) {
            $counts[$row['Status']] = (int) $row['total'];
        }

        return new WritingProgress(
            $runId,
            WritingStatus::from($run->getStatus()),
            $run->getMessage(),
            $this->localesOf($run),
            array_sum($counts),
            $counts[WritingItemStatus::Written->value],
            $counts[WritingItemStatus::ToReview->value],
            $counts[WritingItemStatus::Pending->value],
            $run->getCost(),
        );
    }
}
