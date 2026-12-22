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

use CatalogAssistant\Deposit\Deposit;
use CatalogAssistant\Model\Map\FileListTableMap;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;

/**
 * Stores the references read from the files of a deposit. A list is complete once it carries the number of its job:
 * a reading that stopped on the way leaves a list nothing ever reads.
 */
final readonly class FileListRepository
{
    private const PURGE_CHUNK = 10000;
    /** The locks of the server are shared by its databases, and their names are limited to 64 characters: 64 at most here */
    private const JOB_LOCK = 'CONCAT(\'ca_absence:\', MD5(DATABASE()), \':j\', ?)';
    private const SUPPLIER_LOCK = 'CONCAT(\'ca_absence:\', MD5(DATABASE()), \':s\', ?)';
    private const COLUMNS = '`id`, `deposit_id`, `job_id`, `unreadable_lines`, `empty_reference_lines`, `applied_at`, `withdrawn_count`, `returned_count`, `withdraw_absent`, `announced_absent`, `withdrawal_refused`';

    /**
     * @return int the identifier of a new list of the deposit
     */
    public function open(int $depositId): int
    {
        $connection = $this->connection();
        $connection->prepare('INSERT INTO `catalog_assistant_file_list` (`deposit_id`, `created_at`, `updated_at`) VALUES (?, NOW(), NOW())')->execute([$depositId]);

        return (int) $connection->lastInsertId();
    }

    /**
     * @param list<string> $references
     */
    public function add(int $listId, array $references): void
    {
        if ([] === $references) {
            return;
        }

        $values = [];

        foreach ($references as $reference) {
            array_push($values, $listId, $reference);
        }

        $this->connection()->prepare('INSERT IGNORE INTO `catalog_assistant_file_reference` (`list_id`, `reference`) VALUES '.implode(', ', array_fill(0, \count($references), '(?, ?)')))->execute($values);
    }

    public function noteLines(int $listId, int $unreadable, int $emptyReference): void
    {
        $this->connection()->prepare('UPDATE `catalog_assistant_file_list` SET `unreadable_lines` = ?, `empty_reference_lines` = ? WHERE `id` = ?')->execute([$unreadable, $emptyReference, $listId]);
    }

    /**
     * The choice made when the import was asked belongs to its job: what a later request chooses does not change it.
     */
    public function attach(int $listId, int $jobId, bool $withdrawAbsent = false, ?int $announcedAbsent = null): void
    {
        $this->connection()->prepare('UPDATE `catalog_assistant_file_list` SET `job_id` = ?, `withdraw_absent` = ?, `announced_absent` = ? WHERE `id` = ?')->execute([$jobId, (int) $withdrawAbsent, $announcedAbsent, $listId]);
    }

    /**
     * A lock of the database server, not of a transaction: what follows an import spans many of them. It falls with the
     * connection of a process that died.
     *
     * @return bool false when another connection holds it
     */
    public function lockJob(int $jobId): bool
    {
        return $this->lock(self::JOB_LOCK, $jobId, 0);
    }

    public function unlockJob(int $jobId): void
    {
        $this->unlock(self::JOB_LOCK, $jobId);
    }

    /**
     * The same kind of lock, held while the products of a supplier are compared with a list.
     *
     * @return bool false when another connection still holds it after the wait
     */
    public function lockSupplier(int $supplierModelId, int $waitSeconds): bool
    {
        return $this->lock(self::SUPPLIER_LOCK, $supplierModelId, $waitSeconds);
    }

    public function unlockSupplier(int $supplierModelId): void
    {
        $this->unlock(self::SUPPLIER_LOCK, $supplierModelId);
    }

    public function ofJob(int $jobId): ?FileListing
    {
        return $this->one('`job_id` = ?', [$jobId]);
    }

    public function latestOfDeposit(int $depositId): ?FileListing
    {
        return $this->one('`deposit_id` = ? AND `job_id` IS NOT NULL', [$depositId]);
    }

    /**
     * The list the page of a deposit shows before an import: the one of its simulation, or of an import that failed.
     * A list without any reference was not read: compared with it, every product would be absent.
     */
    public function shownBy(Deposit $deposit): ?FileListing
    {
        $list = $this->latestOfDeposit($deposit->id);

        if (null === $list || $list->applied || !\in_array($list->jobId, [$deposit->simulationJobId, $deposit->importJobId], true)) {
            return null;
        }

        return $this->holdsReferences($list->id) ? $list : null;
    }

    public function holdsReferences(int $listId): bool
    {
        $statement = $this->connection()->prepare('SELECT 1 FROM `catalog_assistant_file_reference` WHERE `list_id` = ? LIMIT 1');
        $statement->execute([$listId]);

        return false !== $statement->fetch();
    }

    /**
     * Removes the lists a new reading of the deposit replaces. The list of an import that has not run yet stays.
     */
    public function forgetSuperseded(int $depositId, ?int $importJobId): void
    {
        $statement = $this->connection()->prepare('SELECT `id` FROM `catalog_assistant_file_list` WHERE `deposit_id` = ? AND NOT (`job_id` <=> ? AND `job_id` IS NOT NULL AND `applied_at` IS NULL)');
        $statement->execute([$depositId, $importJobId]);

        foreach ($statement->fetchAll(\PDO::FETCH_COLUMN) as $listId) {
            $this->forgetReferences((int) $listId);
            $this->connection()->prepare('DELETE FROM `catalog_assistant_file_list` WHERE `id` = ?')->execute([(int) $listId]);
        }
    }

    /**
     * @param bool $withdrawalRefused more products are absent than announced: they were left online
     */
    public function markApplied(int $listId, bool $withdrawalRefused): void
    {
        $this->connection()->prepare('UPDATE `catalog_assistant_file_list` SET `applied_at` = NOW(), `updated_at` = NOW(), `withdrawal_refused` = ? WHERE `id` = ?')->execute([(int) $withdrawalRefused, $listId]);
    }

    /**
     * By slices, so that no single statement locks the references of a very large file.
     */
    public function forgetReferences(int $listId): void
    {
        do {
            $statement = $this->connection()->prepare(\sprintf('DELETE FROM `catalog_assistant_file_reference` WHERE `list_id` = ? LIMIT %d', self::PURGE_CHUNK));
            $statement->execute([$listId]);
        } while ($statement->rowCount() > 0);
    }

    private function lock(string $name, int $id, int $waitSeconds): bool
    {
        $statement = $this->connection()->prepare(\sprintf('SELECT GET_LOCK(%s, %d)', $name, $waitSeconds));
        $statement->execute([$id]);

        return 1 === (int) $statement->fetchColumn();
    }

    private function unlock(string $name, int $id): void
    {
        $this->connection()->prepare(\sprintf('SELECT RELEASE_LOCK(%s)', $name))->execute([$id]);
    }

    /**
     * @param list<int> $values
     */
    private function one(string $condition, array $values): ?FileListing
    {
        $statement = $this->connection()->prepare('SELECT '.self::COLUMNS.' FROM `catalog_assistant_file_list` WHERE '.$condition.' ORDER BY `id` DESC LIMIT 1');
        $statement->execute($values);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);

        return false === $row || null === $row ? null : new FileListing((int) $row['id'], (int) $row['deposit_id'], (int) $row['job_id'], (int) $row['unreadable_lines'], (int) $row['empty_reference_lines'], null !== $row['applied_at'], (int) $row['withdrawn_count'], (int) $row['returned_count'], (bool) $row['withdraw_absent'], null === $row['announced_absent'] ? null : (int) $row['announced_absent'], (bool) $row['withdrawal_refused']);
    }

    private function connection(): ConnectionInterface
    {
        return Propel::getWriteConnection(FileListTableMap::DATABASE_NAME);
    }
}
