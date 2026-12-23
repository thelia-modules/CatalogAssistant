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

namespace CatalogAssistant\Analysis\Run;

use CatalogAssistant\Model\AnalysisRun;
use CatalogAssistant\Model\AnalysisRunQuery;
use CatalogAssistant\Model\Map\AnalysisRunTableMap;
use CatalogAssistant\Model\Map\DepositTableMap;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Propel;

/**
 * The analysis runs of the deposits. A run belongs to the worker that took it: every write of the worker is made under
 * its token.
 */
final readonly class AnalysisRunRepository
{
    /**
     * A run that says it runs and has not beaten for this long lost its worker (killed, out of memory, out of time). The
     * worker beats when it takes the run and before each try of each call of the AI, and one try lasts at most ten
     * minutes (the retry of the gateway included, each of at most five minutes): twenty-five minutes leaves a margin, so
     * a worker that is only waiting for the provider, or reading the files between two calls, is never taken for a dead
     * one.
     */
    public const STALE_AFTER_SECONDS = 1500;

    public const ABANDONED = 'The analysis lost its worker. Start it again.';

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
     * Creates a run for the deposit, unless the deposit has a run that waits or works. The deposit row is locked first,
     * so that two launches at once give one run. The categories to keep out, when given, are kept on the deposit in the
     * same transaction, so that a launch that is refused changes nothing.
     *
     * @param list<string>|null $exclusions
     *
     * @throws AnalysisRefused
     */
    public function create(int $depositId, string $locale, ?int $adminId, ?array $exclusions = null): AnalysisRun
    {
        $connection = Propel::getConnection();
        $connection->beginTransaction();

        try {
            $this->lockDeposit($depositId);
            $this->assertFilesAreNotBeingRead($depositId);
            $this->abandonStale($depositId);

            if ($this->hasLivingRun($depositId)) {
                throw new AnalysisRefused('An analysis of this deposit is already waiting or running.');
            }

            if (null !== $exclusions) {
                $this->keepExclusions($depositId, $exclusions);
            }

            $run = (new AnalysisRun())
                ->setDepositId($depositId)
                ->setStatus(AnalysisStatus::Queued->value)
                ->setLocale($locale)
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

    public function find(int $runId): ?AnalysisRun
    {
        return AnalysisRunQuery::create()->findPk($runId);
    }

    /**
     * Takes a run that waits, or runs without a worker, once: a second worker handed the same run finds it taken. The
     * worker that takes it gets a new token, and every later write of the run is made under that token.
     */
    public function claim(int $runId): ?AnalysisRun
    {
        $token = bin2hex(random_bytes(16));
        $extra = ['HeartbeatAt' => self::now(), 'OwnerToken' => $token, 'Error' => null, 'ErrorParameters' => null, 'RetryLater' => false];

        $taken = $this->setStatus($runId, AnalysisStatus::Running, [AnalysisStatus::Queued->value], $extra)
            || $this->setStatus($runId, AnalysisStatus::Running, [], $extra, true);

        if (!$taken) {
            return null;
        }

        $run = $this->find($runId);

        return $token === $run?->getOwnerToken() ? $run : null;
    }

    /**
     * Puts a run that has failed back in the queue, and says whether it could (a run that waits is already in it). A run put back loses its owner. A
     * failed run is refused when its deposit has a run that waits or works.
     *
     * @throws AnalysisRefused
     */
    public function requeue(int $runId): bool
    {
        $run = $this->find($runId);

        if (null === $run) {
            return false;
        }

        if (AnalysisStatus::Queued->value === $run->getStatus()) {
            return true;
        }

        $connection = Propel::getConnection();
        $connection->beginTransaction();

        try {
            $this->lockDeposit($run->getDepositId());

            if ($this->hasLivingRun($run->getDepositId(), $runId)) {
                throw new AnalysisRefused('An analysis of this deposit is already waiting or running.');
            }

            $requeued = $this->setStatus($runId, AnalysisStatus::Queued, [AnalysisStatus::Failed->value], ['OwnerToken' => null, 'HeartbeatAt' => null]);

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
     * @throws AnalysisRunLost
     */
    public function beat(AnalysisRun $run): void
    {
        $this->owned($run, ['heartbeat_at' => self::now()]);
    }

    /**
     * Ends the run as done, with what the analysis gave, and puts the deposit under the model the analysis recognised:
     * both or none. A deposit that already has a model keeps it.
     *
     * @param array<string, mixed> $outcome
     *
     * @throws AnalysisRunLost
     */
    public function finish(AnalysisRun $run, array $outcome, ?int $recognisedModelId): void
    {
        $connection = Propel::getConnection();
        $connection->beginTransaction();

        try {
            $this->owned($run, ['status' => AnalysisStatus::Done->value, 'outcome' => json_encode($outcome, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_PRESERVE_ZERO_FRACTION), 'error' => null, 'error_parameters' => null, 'retry_later' => 0, 'series_id' => isset($outcome['seriesId']) ? (int) $outcome['seriesId'] : null]);

            if (null !== $recognisedModelId) {
                $statement = $connection->prepare('UPDATE `catalog_assistant_deposit` SET `supplier_model_id` = ? WHERE `id` = ? AND `supplier_model_id` IS NULL');
                $statement->execute([$recognisedModelId, $run->getDepositId()]);
            }

            $connection->commit();
        } catch (\Throwable $exception) {
            $connection->rollBack();

            throw $exception;
        }
    }

    /**
     * @param array<string, mixed> $parameters
     *
     * @throws AnalysisRunLost
     */
    public function fail(AnalysisRun $run, string $error, array $parameters, bool $retryLater): void
    {
        $this->owned($run, [
            'status' => AnalysisStatus::Failed->value,
            'error' => mb_substr($error, 0, 255),
            'error_parameters' => [] === $parameters ? null : json_encode($parameters, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE),
            'retry_later' => $retryLater ? 1 : 0,
        ]);
    }

    public function progress(int $runId): ?AnalysisProgress
    {
        $run = $this->find($runId);

        return null === $run ? null : $this->progressOf($run);
    }

    public function latestOfDeposit(int $depositId): ?AnalysisProgress
    {
        $run = AnalysisRunQuery::create()->filterByDepositId($depositId)->orderById(Criteria::DESC)->findOne();

        return null === $run ? null : $this->progressOf($run);
    }

    /**
     * What each analysis that gave this series came back with, the oldest first.
     *
     * @return list<array<string, mixed>>
     */
    public function outcomesOfSeries(int $seriesId): array
    {
        $outcomes = [];

        foreach (AnalysisRunQuery::create()->filterBySeriesId($seriesId)->orderById()->find() as $run) {
            if (null !== $run->getOutcome()) {
                $outcomes[] = json_decode($run->getOutcome(), true, 16, \JSON_THROW_ON_ERROR);
            }
        }

        return $outcomes;
    }

    /**
     * The deposit a series of questions was asked about: the one of the last run that made the series.
     */
    public function depositIdOfSeries(int $seriesId): ?int
    {
        $run = AnalysisRunQuery::create()->filterBySeriesId($seriesId)->orderById(Criteria::DESC)->findOne();

        return null === $run ? null : $run->getDepositId();
    }

    /**
     * Gives a series asked from the page of a deposit, without an analysis, to the latest analysis of that deposit that
     * gave none. A run that already has its series keeps it: that series would lose its deposit.
     */
    public function linkSeries(int $depositId, int $seriesId): void
    {
        if (null !== $this->depositIdOfSeries($seriesId)) {
            return;
        }

        AnalysisRunQuery::create()
            ->filterByDepositId($depositId)
            ->filterByStatus(AnalysisStatus::Done->value)
            ->filterBySeriesId(null, Criteria::ISNULL)
            ->orderById(Criteria::DESC)
            ->findOne()
            ?->setSeriesId($seriesId)
            ->save();
    }

    private function progressOf(AnalysisRun $run): AnalysisProgress
    {
        $heartbeat = $run->getHeartbeatAt('Y-m-d H:i:s');

        return new AnalysisProgress(
            $run->getId(),
            $run->getDepositId(),
            $run->getStatus(),
            null === $run->getOutcome() ? null : json_decode($run->getOutcome(), true, 16, \JSON_THROW_ON_ERROR),
            $run->getError(),
            null === $run->getErrorParameters() ? [] : json_decode($run->getErrorParameters(), true, 8, \JSON_THROW_ON_ERROR),
            (bool) $run->getRetryLater(),
            AnalysisStatus::Queued->value !== $run->getStatus(),
            AnalysisStatus::Running->value === $run->getStatus() && (null === $heartbeat || $heartbeat < self::staleLimit()),
        );
    }

    /**
     * @throws AnalysisRefused
     */
    private function assertFilesAreNotBeingRead(int $depositId): void
    {
        if ((new \CatalogAssistant\Deposit\DepositRepository())->filesAreBeingRead($depositId)) {
            throw new AnalysisRefused(\CatalogAssistant\Deposit\DepositRepository::FILES_BEING_READ);
        }
    }

    /**
     * @param list<string> $exclusions
     */
    private function keepExclusions(int $depositId, array $exclusions): void
    {
        $statement = Propel::getConnection()->prepare('UPDATE `catalog_assistant_deposit` SET `category_exclusions` = ? WHERE `id` = ?');
        $statement->execute([[] === $exclusions ? null : json_encode($exclusions, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE), $depositId]);
        DepositTableMap::clearInstancePool();
    }

    private function lockDeposit(int $depositId): void
    {
        $statement = Propel::getConnection()->prepare('SELECT `id` FROM `catalog_assistant_deposit` WHERE `id` = ? FOR UPDATE');
        $statement->execute([$depositId]);

        $found = $statement->fetchColumn();

        if (false === $found || null === $found || '' === $found) {
            throw new AnalysisRefused('This deposit does not exist.');
        }
    }

    private function hasLivingRun(int $depositId, ?int $exceptRunId = null): bool
    {
        $query = AnalysisRunQuery::create()
            ->filterByDepositId($depositId)
            ->filterByStatus([AnalysisStatus::Queued->value, AnalysisStatus::Running->value], Criteria::IN);

        if (null !== $exceptRunId) {
            $query->filterById($exceptRunId, Criteria::NOT_EQUAL);
        }

        return $query->count() > 0;
    }

    /**
     * Fails the runs of the deposit that say they run and have not beaten for too long, and takes their owner: a worker
     * that is still on them writes nothing more.
     */
    private function abandonStale(int $depositId): void
    {
        AnalysisRunQuery::create()
            ->filterByDepositId($depositId)
            ->where(
                '(catalog_assistant_analysis_run.status = ? AND (catalog_assistant_analysis_run.heartbeat_at IS NULL OR catalog_assistant_analysis_run.heartbeat_at < ?))',
                [AnalysisStatus::Running->value, self::staleLimit()],
            )
            ->update(['Status' => AnalysisStatus::Failed->value, 'Error' => self::ABANDONED, 'RetryLater' => true, 'OwnerToken' => null]);
        AnalysisRunTableMap::clearInstancePool();
    }

    /**
     * @param list<string>         $from  statuses the run may be in
     * @param array<string, mixed> $extra more columns to set
     * @param bool                 $stale instead of $from: the run is said to run and has not beaten for too long
     */
    private function setStatus(int $runId, AnalysisStatus $to, array $from, array $extra = [], bool $stale = false): bool
    {
        $query = AnalysisRunQuery::create()->filterById($runId);

        if ($stale) {
            $query->where(
                '(catalog_assistant_analysis_run.status = ? AND (catalog_assistant_analysis_run.heartbeat_at IS NULL OR catalog_assistant_analysis_run.heartbeat_at < ?))',
                [AnalysisStatus::Running->value, self::staleLimit()],
            );
        } else {
            $query->filterByStatus($from, Criteria::IN);
        }

        $changed = $query->update(['Status' => $to->value] + $extra);
        AnalysisRunTableMap::clearInstancePool();

        return 1 === $changed;
    }

    /**
     * Updates the run under the token of the worker, and refuses it when the run has another owner. A statement that
     * changes nothing is not a refusal: the owner is read again to tell them apart.
     *
     * @param array<string, string|int|null> $values column => value
     *
     * @throws AnalysisRunLost
     */
    private function owned(AnalysisRun $run, array $values): void
    {
        $token = $run->getOwnerToken();

        if (null === $token) {
            throw AnalysisRunLost::of($run->getId());
        }

        $assignments = implode(', ', array_map(static fn (string $column): string => '`'.$column.'` = ?', array_keys($values)));
        $statement = Propel::getConnection()->prepare('UPDATE `catalog_assistant_analysis_run` SET '.$assignments.' WHERE `id` = ? AND `owner_token` = ?');
        $statement->execute([...array_values($values), $run->getId(), $token]);

        if (0 === $statement->rowCount() && !$this->owns($run)) {
            throw AnalysisRunLost::of($run->getId());
        }

        AnalysisRunTableMap::clearInstancePool();
    }

    private function owns(AnalysisRun $run): bool
    {
        $statement = Propel::getConnection()->prepare('SELECT COUNT(*) FROM `catalog_assistant_analysis_run` WHERE `id` = ? AND `owner_token` = ?');
        $statement->execute([$run->getId(), $run->getOwnerToken()]);

        return 1 === (int) $statement->fetchColumn();
    }
}
