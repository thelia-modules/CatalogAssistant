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
     * A deposit is busy while something works on its files: an analysis or a preparation of the feature reference that
     * waits, or runs with a worker still beating (a run that says it runs and has not beaten for too long lost its worker
     * and holds nothing), an import that waits or runs, or an import that claimed the deposit a moment ago and has not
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
            'claimed' => self::IMPORT_CLAIMED,
            'claim_limit' => (new \DateTimeImmutable())->modify('-'.DepositImport::CLAIM_LIFETIME_SECONDS.' seconds')->format('Y-m-d H:i:s'),
        ]);

        return 1 === (int) $statement->fetchColumn();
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
        );
    }

    private function moment(mixed $value): ?\DateTimeImmutable
    {
        return $value instanceof \DateTimeInterface ? \DateTimeImmutable::createFromInterface($value) : null;
    }
}
