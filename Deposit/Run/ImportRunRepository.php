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

namespace CatalogAssistant\Deposit\Run;

use CatalogAssistant\Deposit\DepositImport;
use CatalogAssistant\Model\ImportRun;
use CatalogAssistant\Model\ImportRunQuery;
use CatalogAssistant\Model\Map\DepositTableMap;
use CatalogAssistant\Model\Map\ImportRunTableMap;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Propel;

/**
 * The preparations of the simulations and imports of the deposits, one row each. A preparation belongs to the worker
 * that took it: every write of the worker is made under its token. The writes that open or take over a preparation are
 * made by the caller under the lock of the row of the deposit.
 */
final readonly class ImportRunRepository
{
    /**
     * A preparation that says it runs and has not beaten for this long lost its worker. The worker beats every few
     * seconds while it hashes and merges the files, and just before it starts the job, so only one long step would have
     * to last this long: the delay is the one an import that claimed its deposit keeps it.
     */
    public const STALE_AFTER_SECONDS = DepositImport::CLAIM_LIFETIME_SECONDS;

    public const ABANDONED = 'The preparation lost its worker. Start it again.';

    public static function staleLimit(): string
    {
        return (new \DateTimeImmutable())->modify('-'.self::STALE_AFTER_SECONDS.' seconds')->format('Y-m-d H:i:s');
    }

    /**
     * @param bool     $withdrawAbsent  whether the merchant asked the import to take the absent products offline
     * @param int|null $announcedAbsent the number of them the page showed
     */
    public function create(int $depositId, bool $dryRun, ?int $adminId, ?int $previousImportJobId, bool $withdrawAbsent = false, ?int $announcedAbsent = null): ImportRun
    {
        $run = (new ImportRun())
            ->setDepositId($depositId)
            ->setDryRun($dryRun)
            ->setStatus(ImportRunStatus::Queued->value)
            ->setJobStarted(false)
            ->setAdminId($adminId)
            ->setPreviousImportJobId($previousImportJobId)
            ->setWithdrawAbsent($withdrawAbsent)
            ->setAnnouncedAbsent($announcedAbsent);
        $run->save();

        return $run;
    }

    public function find(int $runId): ?ImportRun
    {
        ImportRunTableMap::clearInstancePool();

        return ImportRunQuery::create()->findPk($runId);
    }

    /**
     * Whether the deposit has a preparation that waits, or runs with a worker still beating.
     */
    public function living(int $depositId): ?ImportRunProgress
    {
        $latest = $this->latestOfDeposit($depositId);

        return null !== $latest && $latest->isLiving() ? $latest : null;
    }

    public function progress(int $runId): ?ImportRunProgress
    {
        $run = $this->find($runId);

        return null === $run ? null : $this->progressOf($run);
    }

    public function latestOfDeposit(int $depositId): ?ImportRunProgress
    {
        ImportRunTableMap::clearInstancePool();
        $run = ImportRunQuery::create()->filterByDepositId($depositId)->orderById(Criteria::DESC)->findOne();

        return null === $run ? null : $this->progressOf($run);
    }

    /**
     * The jobs of the imports of the deposit that failed and were started again: each preparation names the one before it.
     *
     * @return list<int>
     */
    public function failedImportJobIds(int $depositId): array
    {
        $jobIds = ImportRunQuery::create()
            ->filterByDepositId($depositId)
            ->filterByPreviousImportJobId(null, Criteria::ISNOTNULL)
            ->select(['PreviousImportJobId'])
            ->find()
            ->getData();

        return array_values(array_unique(array_map(intval(...), $jobIds)));
    }

    /**
     * Takes a preparation that waits, once: a second delivery of its message finds it taken. A preparation whose worker
     * was lost is never taken again by a message: its job may have been started, only the merchant asks again.
     */
    public function claim(int $runId): ?ImportRun
    {
        $token = bin2hex(random_bytes(16));
        $changed = ImportRunQuery::create()
            ->filterById($runId)
            ->filterByStatus(ImportRunStatus::Queued->value)
            ->update(['Status' => ImportRunStatus::Running->value, 'OwnerToken' => $token, 'HeartbeatAt' => self::now()]);
        $run = $this->find($runId);

        return 1 === $changed && $token === $run?->getOwnerToken() ? $run : null;
    }

    /**
     * Cancels a preparation that waits. A worker takes it by the same kind of conditional write: one of the two wins.
     */
    public function cancel(int $runId): bool
    {
        $changed = ImportRunQuery::create()
            ->filterById($runId)
            ->filterByStatus(ImportRunStatus::Queued->value)
            ->update(['Status' => ImportRunStatus::Cancelled->value]);
        ImportRunTableMap::clearInstancePool();

        return 1 === $changed;
    }

    /**
     * Tells the preparation is alive and still this worker's, and keeps the files of the deposit held.
     *
     * @throws ImportRunLost
     */
    public function beat(ImportRun $run): void
    {
        $this->owned($run, ['heartbeat_at' => self::now()]);
        Propel::getConnection()->prepare('UPDATE `catalog_assistant_deposit` SET `files_held_at` = ? WHERE `id` = ?')->execute([self::now(), $run->getDepositId()]);
        DepositTableMap::clearInstancePool();
    }

    /**
     * @throws ImportRunLost
     */
    public function finish(ImportRun $run, bool $jobStarted): void
    {
        $this->owned($run, ['status' => ImportRunStatus::Done->value, 'job_started' => $jobStarted ? 1 : 0]);
    }

    /**
     * @param array<string, string|int> $parameters
     *
     * @throws ImportRunLost
     */
    public function fail(ImportRun $run, string $error, array $parameters, ?string $domain): void
    {
        $this->owned($run, [
            'status' => ImportRunStatus::Failed->value,
            'error' => mb_substr($error, 0, 2000),
            'error_domain' => $domain,
            'error_parameters' => [] === $parameters ? null : json_encode(array_map(static fn (mixed $value): string => mb_substr((string) $value, 0, 2000), $parameters), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE),
        ]);
    }

    /**
     * Ends the preparations of the deposit whose worker is lost, and takes their owner: a worker that is still on one
     * starts and writes nothing more.
     *
     * @return list<ImportRun> the preparations ended, as they were
     */
    public function abandonLost(int $depositId): array
    {
        ImportRunTableMap::clearInstancePool();
        $lost = ImportRunQuery::create()
            ->filterByDepositId($depositId)
            ->filterByStatus(ImportRunStatus::Running->value)
            ->find()
            ->getData();
        $limit = self::staleLimit();
        $lost = array_values(array_filter($lost, static fn (ImportRun $run): bool => null === $run->getHeartbeatAt() || $run->getHeartbeatAt('Y-m-d H:i:s') < $limit));

        foreach ($lost as $run) {
            ImportRunQuery::create()->filterById($run->getId())->update(['Status' => ImportRunStatus::Failed->value, 'Error' => self::ABANDONED, 'OwnerToken' => null]);
        }

        ImportRunTableMap::clearInstancePool();

        return $lost;
    }

    private static function now(): string
    {
        return (new \DateTimeImmutable())->format('Y-m-d H:i:s');
    }

    private function progressOf(ImportRun $run): ImportRunProgress
    {
        $heartbeat = $run->getHeartbeatAt('Y-m-d H:i:s');
        $created = $run->getCreatedAt();

        return new ImportRunProgress(
            $run->getId(),
            $run->getDepositId(),
            (bool) $run->getDryRun(),
            $run->getStatus(),
            (bool) $run->getJobStarted(),
            $run->getError(),
            $run->getErrorDomain(),
            null === $run->getErrorParameters() ? [] : json_decode($run->getErrorParameters(), true, 8, \JSON_THROW_ON_ERROR),
            ImportRunStatus::Running->value === $run->getStatus() && (null === $heartbeat || $heartbeat < self::staleLimit()),
            $created instanceof \DateTimeInterface ? \DateTimeImmutable::createFromInterface($created) : null,
        );
    }

    /**
     * Updates the preparation under the token of the worker. A statement that changes nothing is not a refusal: the
     * owner is read again to tell them apart.
     *
     * @param array<string, string|int|null> $values column => value
     *
     * @throws ImportRunLost
     */
    private function owned(ImportRun $run, array $values): void
    {
        $assignments = implode(', ', array_map(static fn (string $column): string => '`'.$column.'` = ?', array_keys($values)));
        $statement = Propel::getConnection()->prepare('UPDATE `catalog_assistant_import_run` SET '.$assignments.' WHERE `id` = ? AND `owner_token` = ?');
        $statement->execute([...array_values($values), $run->getId(), $run->getOwnerToken()]);
        ImportRunTableMap::clearInstancePool();

        if (0 !== $statement->rowCount()) {
            return;
        }

        $owns = Propel::getConnection()->prepare('SELECT COUNT(*) FROM `catalog_assistant_import_run` WHERE `id` = ? AND `owner_token` = ?');
        $owns->execute([$run->getId(), $run->getOwnerToken()]);

        if (1 !== (int) $owns->fetchColumn()) {
            throw new ImportRunLost(\sprintf('The preparation %d is not this worker\'s', $run->getId()));
        }
    }
}
