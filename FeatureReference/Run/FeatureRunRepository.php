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

namespace CatalogAssistant\FeatureReference\Run;

use CatalogAssistant\Model\FeatureRun;
use CatalogAssistant\Model\FeatureRunQuery;
use CatalogAssistant\Model\Map\FeatureRunTableMap;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Propel;

/**
 * The preparations of the feature reference of the supplier models. A run belongs to the worker that took it: every write
 * of the worker is made under its token. A model has one living run at a time.
 */
final readonly class FeatureRunRepository
{
    /**
     * A run that says it runs and has not beaten for this long lost its worker (killed, out of memory, out of time). The
     * worker beats when it takes the run and before each try of each call of the AI, and one try lasts at most ten
     * minutes (the retry of the gateway included, each of at most five minutes): twenty-five minutes leaves a margin.
     */
    public const STALE_AFTER_SECONDS = 1500;

    public const ABANDONED = 'The preparation of the features lost its worker. Start it again.';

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
     * Creates a run for the model, unless the model has a run that waits or works. The deposit row is locked first, then
     * the model row, so that two launches at once give one run and no file is added to the deposit meanwhile.
     *
     * @param list<string> $locales the languages besides the default one
     *
     * @throws FeatureRunRefused
     */
    public function create(int $supplierModelId, int $depositId, array $locales, ?int $adminId, ?string $mappingTable = null): FeatureRun
    {
        $connection = Propel::getConnection();
        $connection->beginTransaction();

        try {
            $this->lockDeposit($depositId);

            if ((new \CatalogAssistant\Deposit\DepositRepository())->filesAreBeingRead($depositId)) {
                throw new FeatureRunRefused(\CatalogAssistant\Deposit\DepositRepository::FILES_BEING_READ);
            }

            $this->lockModel($supplierModelId);
            $this->abandonStale($supplierModelId);

            if ($this->hasLivingRun($supplierModelId)) {
                throw new FeatureRunRefused('The features of this supplier are already being prepared.');
            }

            $run = (new FeatureRun())
                ->setSupplierModelId($supplierModelId)
                ->setDepositId($depositId)
                ->setLocales(json_encode(array_values($locales), \JSON_THROW_ON_ERROR))
                ->setMappingTable($mappingTable)
                ->setStatus(FeatureRunStatus::Queued->value)
                ->setRetryLater(false)
                ->setAdminId($adminId);
            $run->save();

            $connection->commit();
        } catch (\Throwable $exception) {
            $connection->rollBack();

            throw $exception;
        }

        return $run;
    }

    public function find(int $runId): ?FeatureRun
    {
        return FeatureRunQuery::create()->findPk($runId);
    }

    /**
     * Takes a run that waits, or runs without a worker, once: a second worker handed the same run finds it taken. The
     * worker that takes it gets a new token, and every later write of the run is made under that token.
     */
    public function claim(int $runId): ?FeatureRun
    {
        $token = bin2hex(random_bytes(16));
        $extra = ['HeartbeatAt' => self::now(), 'OwnerToken' => $token, 'Error' => null, 'ErrorParameters' => null, 'RetryLater' => false];

        $taken = $this->setStatus($runId, FeatureRunStatus::Running, [FeatureRunStatus::Queued->value], $extra)
            || $this->setStatus($runId, FeatureRunStatus::Running, [], $extra, true);

        if (!$taken) {
            return null;
        }

        $run = $this->find($runId);

        return $token === $run?->getOwnerToken() ? $run : null;
    }

    /**
     * Puts a run that has failed back in the queue, and says whether it could (a run that waits is already in it). A run
     * put back loses its owner. A failed run is refused when its model has a run that waits or works.
     *
     * @throws FeatureRunRefused
     */
    public function requeue(int $runId): bool
    {
        $run = $this->find($runId);

        if (null === $run) {
            return false;
        }

        if (FeatureRunStatus::Queued->value === $run->getStatus()) {
            return true;
        }

        $connection = Propel::getConnection();
        $connection->beginTransaction();

        try {
            $this->lockDeposit($run->getDepositId());
            $this->lockModel($run->getSupplierModelId());

            if ($this->hasLivingRun($run->getSupplierModelId(), $runId)) {
                throw new FeatureRunRefused('The features of this supplier are already being prepared.');
            }

            $requeued = $this->setStatus($runId, FeatureRunStatus::Queued, [FeatureRunStatus::Failed->value], ['OwnerToken' => null, 'HeartbeatAt' => null]);

            $connection->commit();
        } catch (\Throwable $exception) {
            $connection->rollBack();

            throw $exception;
        }

        return $requeued;
    }

    /**
     * Tells the run is alive, and that this worker still owns it.
     *
     * @throws FeatureRunLost
     */
    public function beat(FeatureRun $run): void
    {
        $this->owned($run, ['heartbeat_at' => self::now()]);
    }

    /**
     * @throws FeatureRunLost
     */
    public function finish(FeatureRun $run, int $proposalId): void
    {
        $this->owned($run, ['status' => FeatureRunStatus::Done->value, 'proposal_id' => $proposalId, 'error' => null, 'error_parameters' => null, 'retry_later' => 0]);
    }

    /**
     * @param array<string, scalar> $parameters
     *
     * @throws FeatureRunLost
     */
    public function fail(FeatureRun $run, string $error, array $parameters, bool $retryLater): void
    {
        $this->owned($run, [
            'status' => FeatureRunStatus::Failed->value,
            'error' => mb_substr($error, 0, 255),
            'error_parameters' => [] === $parameters ? null : json_encode($parameters, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE),
            'retry_later' => $retryLater ? 1 : 0,
        ]);
    }

    public function progress(int $runId): ?FeatureRunProgress
    {
        $run = $this->find($runId);

        return null === $run ? null : $this->progressOf($run);
    }

    public function latestOfModel(int $supplierModelId): ?FeatureRunProgress
    {
        $run = FeatureRunQuery::create()->filterBySupplierModelId($supplierModelId)->orderById(Criteria::DESC)->findOne();

        return null === $run ? null : $this->progressOf($run);
    }

    private function progressOf(FeatureRun $run): FeatureRunProgress
    {
        $heartbeat = $run->getHeartbeatAt('Y-m-d H:i:s');
        $created = $run->getCreatedAt();

        return new FeatureRunProgress(
            $run->getId(),
            $run->getSupplierModelId(),
            $run->getDepositId(),
            $run->getStatus(),
            $run->getProposalId(),
            $run->getError(),
            null === $run->getErrorParameters() ? [] : json_decode($run->getErrorParameters(), true, 8, \JSON_THROW_ON_ERROR),
            (bool) $run->getRetryLater(),
            FeatureRunStatus::Queued->value !== $run->getStatus(),
            FeatureRunStatus::Running->value === $run->getStatus() && (null === $heartbeat || $heartbeat < self::staleLimit()),
            $created instanceof \DateTimeInterface ? \DateTimeImmutable::createFromInterface($created) : null,
        );
    }

    /**
     * The row that adding a file to a deposit, taking one out and starting an analysis lock: a preparation that waits
     * or runs is what stops those changes, so that it is created or put back in the queue under this lock, before the
     * model one (the order the other writers of the deposit follow).
     *
     * @throws FeatureRunRefused
     */
    private function lockDeposit(int $depositId): void
    {
        $statement = Propel::getConnection()->prepare('SELECT `id` FROM `catalog_assistant_deposit` WHERE `id` = ? FOR UPDATE');
        $statement->execute([$depositId]);

        $found = $statement->fetchColumn();

        if (false === $found || null === $found || '' === $found) {
            throw new FeatureRunRefused('This deposit does not exist.');
        }
    }

    private function lockModel(int $supplierModelId): void
    {
        $statement = Propel::getConnection()->prepare('SELECT `id` FROM `catalog_assistant_supplier_model` WHERE `id` = ? FOR UPDATE');
        $statement->execute([$supplierModelId]);

        $found = $statement->fetchColumn();

        if (false === $found || null === $found || '' === $found) {
            throw new FeatureRunRefused('This supplier model does not exist.');
        }
    }

    private function hasLivingRun(int $supplierModelId, ?int $exceptRunId = null): bool
    {
        $query = FeatureRunQuery::create()
            ->filterBySupplierModelId($supplierModelId)
            ->filterByStatus([FeatureRunStatus::Queued->value, FeatureRunStatus::Running->value], Criteria::IN);

        if (null !== $exceptRunId) {
            $query->filterById($exceptRunId, Criteria::NOT_EQUAL);
        }

        return $query->count() > 0;
    }

    /**
     * Fails the runs of the model that say they run and have not beaten for too long, and takes their owner: a worker
     * that is still on them writes nothing more.
     */
    private function abandonStale(int $supplierModelId): void
    {
        FeatureRunQuery::create()
            ->filterBySupplierModelId($supplierModelId)
            ->where(
                '(catalog_assistant_feature_run.status = ? AND (catalog_assistant_feature_run.heartbeat_at IS NULL OR catalog_assistant_feature_run.heartbeat_at < ?))',
                [FeatureRunStatus::Running->value, self::staleLimit()],
            )
            ->update(['Status' => FeatureRunStatus::Failed->value, 'Error' => self::ABANDONED, 'RetryLater' => true, 'OwnerToken' => null]);
        FeatureRunTableMap::clearInstancePool();
    }

    /**
     * @param list<string>         $from  statuses the run may be in
     * @param array<string, mixed> $extra more columns to set
     * @param bool                 $stale instead of $from: the run is said to run and has not beaten for too long
     */
    private function setStatus(int $runId, FeatureRunStatus $to, array $from, array $extra = [], bool $stale = false): bool
    {
        $query = FeatureRunQuery::create()->filterById($runId);

        if ($stale) {
            $query->where(
                '(catalog_assistant_feature_run.status = ? AND (catalog_assistant_feature_run.heartbeat_at IS NULL OR catalog_assistant_feature_run.heartbeat_at < ?))',
                [FeatureRunStatus::Running->value, self::staleLimit()],
            );
        } else {
            $query->filterByStatus($from, Criteria::IN);
        }

        $changed = $query->update(['Status' => $to->value] + $extra);
        FeatureRunTableMap::clearInstancePool();

        return 1 === $changed;
    }

    /**
     * Updates the run under the token of the worker, and refuses it when the run has another owner. A statement that
     * changes nothing is not a refusal: the owner is read again to tell them apart.
     *
     * @param array<string, string|int|null> $values column => value
     *
     * @throws FeatureRunLost
     */
    private function owned(FeatureRun $run, array $values): void
    {
        $token = $run->getOwnerToken();

        if (null === $token) {
            throw FeatureRunLost::of($run->getId());
        }

        $assignments = implode(', ', array_map(static fn (string $column): string => '`'.$column.'` = ?', array_keys($values)));
        $statement = Propel::getConnection()->prepare('UPDATE `catalog_assistant_feature_run` SET '.$assignments.' WHERE `id` = ? AND `owner_token` = ?');
        $statement->execute([...array_values($values), $run->getId(), $token]);

        if (0 === $statement->rowCount() && !$this->owns($run)) {
            throw FeatureRunLost::of($run->getId());
        }

        FeatureRunTableMap::clearInstancePool();
    }

    private function owns(FeatureRun $run): bool
    {
        $statement = Propel::getConnection()->prepare('SELECT COUNT(*) FROM `catalog_assistant_feature_run` WHERE `id` = ? AND `owner_token` = ?');
        $statement->execute([$run->getId(), $run->getOwnerToken()]);

        return 1 === (int) $statement->fetchColumn();
    }
}
