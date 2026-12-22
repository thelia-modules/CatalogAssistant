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

namespace CatalogAssistant\Deposit;

use CatalogAssistant\Analysis\Run\AnalysisRunRepository;
use CatalogAssistant\Analysis\Run\AnalysisStatus;
use CatalogAssistant\Deposit\Run\ImportRunRepository;
use CatalogAssistant\Deposit\Run\ImportRunStatus;
use CatalogAssistant\FeatureReference\Run\FeatureRunRepository;
use CatalogAssistant\Model\Deposit as DepositRow;
use CatalogAssistant\Model\DepositQuery;
use CatalogAssistant\Model\Map\DepositTableMap;
use CsvImporter\Job\JobStatus;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Propel;

/**
 * The deposits, as rows: which files they hold, for which supplier model, and where their simulation and their
 * import stand.
 */
final readonly class DepositRepository
{
    /**
     * What the import column holds between the moment an import claims the deposit and the moment it knows its job: no
     * job has this id, and a second import started in the meantime finds the deposit taken.
     */
    private const IMPORT_CLAIMED = 0;

    /**
     * A mark of files being read older than this is the one of a process that was killed.
     */
    public const FILES_HELD_LIFETIME_SECONDS = 1800;

    public const FILES_BEING_READ = 'The files of this deposit are being read. Try again in a few minutes.';

    /**
     * @param list<DepositedFile> $files
     */
    public function create(?int $supplierModelId, ?string $modelName, array $files, ?int $adminId): Deposit
    {
        $row = (new DepositRow())
            ->setSupplierModelId($supplierModelId)
            ->setModelName($modelName)
            ->setFiles(json_encode(array_map(static fn (DepositedFile $file): array => $file->toArray(), $files), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE))
            ->setAdminId($adminId);
        $row->save();
        DepositTableMap::clearInstancePool();

        return $this->find($row->getId()) ?? throw new \LogicException('A deposit just saved cannot be read back');
    }

    public function find(int $id): ?Deposit
    {
        $row = DepositQuery::create()->findPk($id);

        return null === $row ? null : $this->toDeposit($row);
    }

    /**
     * @return list<Deposit> the deposits made before the moment, the oldest first
     */
    public function createdBefore(\DateTimeImmutable $moment): array
    {
        $deposits = [];

        foreach (DepositQuery::create()->filterByCreatedAt($moment->format('Y-m-d H:i:s'), Criteria::LESS_THAN)->orderByCreatedAt()->orderById()->find() as $row) {
            $deposits[] = $this->toDeposit($row);
        }

        return $deposits;
    }

    /**
     * A deposit is busy while something works on its files: an analysis, a preparation of the feature reference or the
     * preparation of a simulation or of an import that waits, or runs with a worker still beating (a run that says it runs
     * and has not beaten for too long lost its worker and holds nothing), an import that waits or runs, or an import that claimed the deposit a moment ago and has not
     * recorded its job yet.
     */
    public function isBusy(int $id): bool
    {
        $statement = Propel::getConnection()->prepare(
            'SELECT'
            .' EXISTS(SELECT 1 FROM `catalog_assistant_analysis_run` WHERE `deposit_id` = :deposit'
            .' AND (`status` = :queued OR (`status` = :running AND `heartbeat_at` IS NOT NULL AND `heartbeat_at` >= :analysis_limit)))'
            .' OR EXISTS(SELECT 1 FROM `catalog_assistant_feature_run` WHERE `deposit_id` = :deposit'
            .' AND (`status` = :queued OR (`status` = :running AND `heartbeat_at` IS NOT NULL AND `heartbeat_at` >= :feature_limit)))'
            .' OR '.self::livingPreparation()
            .' OR EXISTS(SELECT 1 FROM `catalog_assistant_deposit` AS `deposit`'
            .' INNER JOIN `csv_importer_job` AS `job` ON `job`.`id` = `deposit`.`import_job_id`'
            .' WHERE `deposit`.`id` = :deposit AND `job`.`status` IN (:queued, :running))'
            .' OR EXISTS(SELECT 1 FROM `catalog_assistant_deposit` WHERE `id` = :deposit'
            .' AND `import_job_id` = :claimed AND `updated_at` >= :claim_limit)',
        );
        $statement->execute([
            'deposit' => $id,
            'queued' => JobStatus::Queued->value,
            'running' => JobStatus::Running->value,
            'analysis_limit' => AnalysisRunRepository::staleLimit(),
            'feature_limit' => FeatureRunRepository::staleLimit(),
            'preparation_limit' => ImportRunRepository::staleLimit(),
            'claimed' => self::IMPORT_CLAIMED,
            'claim_limit' => (new \DateTimeImmutable())->modify('-'.DepositImport::CLAIM_LIFETIME_SECONDS.' seconds')->format('Y-m-d H:i:s'),
        ]);

        return 1 === (int) $statement->fetchColumn();
    }

    /**
     * The files of a deposit no longer change once something has read them: an analysis that waits, runs or is done, a
     * preparation of the feature reference that waits or runs, a simulation, an import (done or not), or a work that holds them at the moment (a merge).
     */
    public function filesAreLocked(int $id): bool
    {
        if ($this->isBusy($id) || $this->filesAreBeingRead($id)) {
            return true;
        }

        $statement = Propel::getConnection()->prepare(
            'SELECT EXISTS(SELECT 1 FROM `catalog_assistant_analysis_run` WHERE `deposit_id` = :deposit AND `status` = :done)'
            .' OR EXISTS(SELECT 1 FROM `catalog_assistant_deposit` WHERE `id` = :deposit'
            .' AND (`simulation_job_id` IS NOT NULL OR `import_job_id` IS NOT NULL))',
        );
        $statement->execute(['deposit' => $id, 'done' => AnalysisStatus::Done->value]);

        return 1 === (int) $statement->fetchColumn();
    }

    /**
     * Replaces the file list of a deposit, once: the row is locked (the lock an analysis takes to start), the deposit is
     * read again under the lock and handed to the callback, which decides the new list or refuses by throwing. Two
     * changes at once, or a change and the start of an analysis, are told apart.
     *
     * @param \Closure(Deposit): list<DepositedFile> $change
     *
     * @throws DepositRefused
     */
    public function changeFiles(int $id, \Closure $change): Deposit
    {
        $connection = Propel::getConnection();
        $connection->beginTransaction();

        try {
            $statement = $connection->prepare('SELECT `id` FROM `catalog_assistant_deposit` WHERE `id` = ? FOR UPDATE');
            $statement->execute([$id]);

            if ((int) $statement->fetchColumn() !== $id) {
                throw new DepositRefused('The deposit does not exist');
            }

            DepositTableMap::clearInstancePool();
            $deposit = $this->find($id) ?? throw new DepositRefused('The deposit does not exist');
            $files = $change($deposit);

            DepositQuery::create()->filterById($id)->update(['Files' => json_encode(array_map(static fn (DepositedFile $file): array => $file->toArray(), $files), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE)]);
            DepositTableMap::clearInstancePool();
            $connection->commit();
        } catch (\Throwable $failure) {
            $connection->rollBack();
            DepositTableMap::clearInstancePool();

            throw $failure;
        }

        return $this->find($id) ?? throw new \LogicException('A deposit just changed cannot be read back');
    }

    /**
     * Runs a short check-and-write under the lock of the row of a deposit (the lock that adding a file, removing one and
     * starting an analysis take): the deposit is read again under the lock and handed to the callback, and the lock goes
     * with the commit. Nothing long runs in here.
     *
     * @template T
     *
     * @param \Closure(Deposit): T $work
     *
     * @return T
     *
     * @throws DepositRefused
     */
    public function underLock(int $id, \Closure $work): mixed
    {
        $connection = Propel::getConnection();
        $connection->beginTransaction();

        try {
            $statement = $connection->prepare('SELECT `id` FROM `catalog_assistant_deposit` WHERE `id` = ? FOR UPDATE');
            $statement->execute([$id]);

            if ((int) $statement->fetchColumn() !== $id) {
                throw new DepositRefused('The deposit does not exist or was removed');
            }

            DepositTableMap::clearInstancePool();
            $result = $work($this->find($id) ?? throw new DepositRefused('The deposit does not exist or was removed'));
            $connection->commit();
        } catch (\Throwable $failure) {
            $connection->rollBack();
            DepositTableMap::clearInstancePool();

            throw $failure;
        }

        return $result;
    }

    /**
     * Marks the files of a deposit as being read, for a work that takes long (a merge of the files): the row is locked
     * for the time of the mark only, and the work then runs outside any transaction. While the mark is fresh, no file is
     * added or taken out and no analysis or preparation starts. The caller releases the mark when it is done.
     *
     * @throws DepositRefused when the files are already being read
     */
    public function holdFiles(int $id): Deposit
    {
        return $this->underLock($id, function (Deposit $deposit) use ($id): Deposit {
            if ($this->filesAreBeingRead($id)) {
                throw new DepositRefused(self::FILES_BEING_READ);
            }

            Propel::getConnection()->prepare('UPDATE `catalog_assistant_deposit` SET `files_held_at` = ? WHERE `id` = ?')->execute([(new \DateTimeImmutable())->format('Y-m-d H:i:s'), $id]);

            return $deposit;
        });
    }

    public function releaseFiles(int $id): void
    {
        Propel::getConnection()->prepare('UPDATE `catalog_assistant_deposit` SET `files_held_at` = NULL WHERE `id` = ?')->execute([$id]);
        DepositTableMap::clearInstancePool();
    }

    /**
     * Whether a work that reads the files holds them: a mark younger than the limit, or a preparation of a simulation or
     * of an import that waits (however long the queue is) or runs. An older mark is the one of a process that was
     * killed, and so is a fresher one when the last preparation is taken for lost: they hold nothing.
     */
    public function filesAreBeingRead(int $id): bool
    {
        $statement = Propel::getConnection()->prepare(
            'SELECT (EXISTS(SELECT 1 FROM `catalog_assistant_deposit` WHERE `id` = :deposit AND `files_held_at` IS NOT NULL AND `files_held_at` >= :held_limit)'
            .' AND NOT '.self::lostPreparation().')'
            .' OR '.self::livingPreparation(),
        );
        $statement->execute([
            'deposit' => $id,
            'held_limit' => self::filesHeldLimit(),
            'queued' => ImportRunStatus::Queued->value,
            'running' => ImportRunStatus::Running->value,
            'preparation_limit' => ImportRunRepository::staleLimit(),
        ]);

        return 1 === (int) $statement->fetchColumn();
    }

    private static function lostPreparation(): string
    {
        return 'EXISTS(SELECT 1 FROM `catalog_assistant_import_run` AS `latest` WHERE `latest`.`id` ='
            .' (SELECT MAX(`id`) FROM `catalog_assistant_import_run` WHERE `deposit_id` = :deposit)'
            .' AND `latest`.`status` = :running AND (`latest`.`heartbeat_at` IS NULL OR `latest`.`heartbeat_at` < :preparation_limit))';
    }

    private static function livingPreparation(): string
    {
        return 'EXISTS(SELECT 1 FROM `catalog_assistant_import_run` WHERE `deposit_id` = :deposit'
            .' AND (`status` = :queued OR (`status` = :running AND `heartbeat_at` IS NOT NULL AND `heartbeat_at` >= :preparation_limit)))';
    }

    public static function filesHeldLimit(): string
    {
        return (new \DateTimeImmutable())->modify('-'.self::FILES_HELD_LIFETIME_SECONDS.' seconds')->format('Y-m-d H:i:s');
    }

    public function delete(int $id): void
    {
        DepositQuery::create()->filterById($id)->delete();
        DepositTableMap::clearInstancePool();
    }

    public function recordSimulation(int $id, int $jobId, string $fingerprint, \DateTimeImmutable $at): void
    {
        DepositQuery::create()->filterById($id)->update([
            'SimulationJobId' => $jobId,
            'SimulationFingerprint' => $fingerprint,
            'SimulatedAt' => $at->format('Y-m-d H:i:s'),
        ]);
        DepositTableMap::clearInstancePool();
    }

    /**
     * Gives the model to a deposit that has none: a deposit that already has a model keeps it.
     */
    public function attachModel(int $depositId, int $supplierModelId): void
    {
        DepositQuery::create()->filterById($depositId)->filterBySupplierModelId(null, Criteria::ISNULL)->update(['SupplierModelId' => $supplierModelId]);
        DepositTableMap::clearInstancePool();
    }

    /**
     * Takes the deposit for an import, once: of two imports that read the same state of the deposit, one takes it and
     * the other finds it taken.
     *
     * @param int|null                $observed        the job id the caller read, null when it read none
     * @param \DateTimeImmutable|null $observedClaimAt when the caller read the claim of an import that never recorded its job, the moment of that claim
     */
    public function claimImport(int $id, ?int $observed, ?\DateTimeImmutable $observedClaimAt = null): bool
    {
        $query = DepositQuery::create()->filterById($id);

        if (null !== $observedClaimAt) {
            $query->filterByImportJobId(self::IMPORT_CLAIMED)->filterByUpdatedAt($observedClaimAt->format('Y-m-d H:i:s'));
        } elseif (null === $observed) {
            $query->filterByImportJobId(null, Criteria::ISNULL);
        } else {
            $query->filterByImportJobId($observed);
        }

        // The claim carries its moment, so that two imports taking over the same old claim are told apart.
        $changed = $query->update(['ImportJobId' => self::IMPORT_CLAIMED, 'UpdatedAt' => (new \DateTimeImmutable())->format('Y-m-d H:i:s')]);
        DepositTableMap::clearInstancePool();

        return 1 === $changed;
    }

    public function recordImport(int $id, int $jobId): void
    {
        DepositQuery::create()->filterById($id)->update(['ImportJobId' => $jobId]);
        DepositTableMap::clearInstancePool();
    }

    /**
     * Gives the deposit back after an import that did not start: it is as it was before the claim.
     */
    public function releaseImport(int $id, ?int $previous): void
    {
        DepositQuery::create()->filterById($id)->filterByImportJobId(self::IMPORT_CLAIMED)->update(['ImportJobId' => $previous]);
        DepositTableMap::clearInstancePool();
    }

    private function toDeposit(DepositRow $row): Deposit
    {
        $files = [];

        foreach (json_decode($row->getFiles(), true, 8) ?: [] as $file) {
            if (\is_array($file)) {
                $files[] = DepositedFile::fromArray($file);
            }
        }

        $importJobId = $row->getImportJobId();

        return new Deposit(
            $row->getId(),
            $row->getSupplierModelId(),
            $row->getModelName(),
            $files,
            $row->getSimulationJobId(),
            null === $importJobId || self::IMPORT_CLAIMED === $importJobId ? null : $importJobId,
            $this->moment($row->getCreatedAt()) ?? new \DateTimeImmutable(),
            $row->getSimulationFingerprint(),
            $this->moment($row->getSimulatedAt()),
            $row->getAdminId(),
            self::IMPORT_CLAIMED === $importJobId,
            $this->moment($row->getUpdatedAt()),
            $this->exclusionsOf($row->getCategoryExclusions()),
        );
    }

    /**
     * @return list<string>
     */
    private function exclusionsOf(?string $json): array
    {
        $names = null === $json || '' === $json ? [] : json_decode($json, true, 4);

        return \is_array($names) ? array_values(array_filter($names, static fn (mixed $name): bool => \is_string($name) && '' !== trim($name))) : [];
    }

    private function moment(mixed $value): ?\DateTimeImmutable
    {
        return $value instanceof \DateTimeInterface ? \DateTimeImmutable::createFromInterface($value) : null;
    }
}
