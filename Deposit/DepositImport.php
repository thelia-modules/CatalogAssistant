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

use CatalogAssistant\Import\ImportLauncher;
use CatalogAssistant\Merge\BuiltDeposit;
use CatalogAssistant\Merge\CollisionStore;
use CatalogAssistant\Merge\WorkFileBuilder;
use CatalogAssistant\Supplier\InvalidSupplierModel;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CsvImporter\Job\ImportJobRepository;
use CsvImporter\Job\JobStatus;
use CsvImporter\Model\CsvImporterJob;

/**
 * Simulates and imports a deposit through CsvImporter. The import reads the same files as the simulation: the work
 * file is merged again from the files of the deposit, which the launch of a simulation consumes, and the import is
 * refused when what the merchant saw in the simulation is no longer what would be imported.
 */
final readonly class DepositImport
{
    /**
     * A simulation older than this has not seen the catalog as it is: it is made again.
     */
    public const SIMULATION_LIFETIME_SECONDS = 86400;

    /**
     * An import that claimed the deposit and never recorded its job (a worker killed on the way) gives it back after this.
     */
    public const CLAIM_LIFETIME_SECONDS = 600;

    public function __construct(
        private DepositRepository $deposits,
        private SupplierModelRepository $models,
        private WorkFileBuilder $builder,
        private ImportLauncher $launcher,
        private ImportJobRepository $jobs,
        private ?CollisionStore $collisions = null,
    ) {
    }

    /**
     * @return array{job: CsvImporterJob, started: bool}
     *
     * @throws DepositRefused
     * @throws InvalidSupplierModel when the deposit has no supplier model yet, or the model cannot be imported
     */
    public function simulate(int $depositId, ?int $adminId): array
    {
        // The files are held (a short mark, no transaction) while they are merged: no file is added or taken out meanwhile
        $deposit = $this->deposits->holdFiles($depositId);

        try {
            $model = $this->modelOf($deposit);
            $fingerprint = $this->fingerprint($deposit, $model);
            $built = $this->merge($deposit, $model);
            $launched = $this->launch($built, $model, true, $adminId);
            $this->deposits->recordSimulation($deposit->id, (int) $launched['job']->getId(), $fingerprint, new \DateTimeImmutable());
        } finally {
            // Once recorded, the simulation keeps the files shut; a failure gives them back
            $this->deposits->releaseFiles($deposit->id);
        }

        return $launched;
    }

    /**
     * @return array{job: CsvImporterJob, started: bool}
     *
     * @throws DepositRefused
     * @throws InvalidSupplierModel
     */
    public function import(int $depositId, ?int $adminId): array
    {
        // Checked and claimed under the lock of the deposit (short), then merged: a claimed deposit takes no more file
        [$deposit, $model] = $this->deposits->underLock($depositId, function (Deposit $held): array {
            $model = $this->modelOf($held);
            $this->assertSimulatedAndUnchanged($held, $model);
            $this->assertNotImported($held);

            if (!$this->deposits->claimImport($held->id, $held->importJobId, $held->importStarting ? $held->updatedAt : null)) {
                throw new DepositRefused('The import of this deposit has already started');
            }

            return [$held, $model];
        });

        try {
            $launched = $this->launch($this->merge($deposit, $model), $model, false, $adminId);
        } catch (\Throwable $failure) {
            $this->deposits->releaseImport($deposit->id, $deposit->importJobId);

            throw $failure;
        }

        $this->deposits->recordImport($deposit->id, (int) $launched['job']->getId());

        return $launched;
    }

    /**
     * @throws InvalidSupplierModel
     */
    private function modelOf(Deposit $deposit): SupplierModelDefinition
    {
        if (null === $deposit->supplierModelId) {
            throw new InvalidSupplierModel('The deposit has no supplier model: validate the model of the supplier first');
        }

        return $this->models->find($deposit->supplierModelId) ?? throw new InvalidSupplierModel('The supplier model of the deposit does not exist anymore');
    }

    /**
     * @throws DepositRefused
     */
    private function assertSimulatedAndUnchanged(Deposit $deposit, SupplierModelDefinition $model): void
    {
        $simulation = null === $deposit->simulationJobId || null === $deposit->simulationFingerprint ? null : $this->jobs->find($deposit->simulationJobId);

        if (null === $simulation) {
            throw new DepositRefused('This deposit has not been simulated: simulate it first');
        }

        if (1 !== $simulation->getDryRun() || JobStatus::Done->value !== $simulation->getStatus()) {
            throw new DepositRefused('The simulation is not finished, or it failed: wait for it, or simulate again');
        }

        $created = $simulation->getCreatedAt();

        if (null === $created || $created->getTimestamp() < time() - self::SIMULATION_LIFETIME_SECONDS) {
            throw new DepositRefused('The simulation is too old: simulate again');
        }

        if (!hash_equals((string) $deposit->simulationFingerprint, $this->fingerprint($deposit, $model))) {
            throw new DepositRefused('The files or the supplier model changed since the simulation: simulate again');
        }

        if (!$this->jobs->writesAnything($simulation)) {
            throw new DepositRefused('The simulation creates and updates nothing: there is nothing to import');
        }
    }

    /**
     * @throws DepositRefused
     */
    private function assertNotImported(Deposit $deposit): void
    {
        if ($deposit->importStarting && null !== $deposit->updatedAt && $deposit->updatedAt->getTimestamp() >= time() - self::CLAIM_LIFETIME_SECONDS) {
            throw new DepositRefused('The import of this deposit has already started');
        }

        $previous = null === $deposit->importJobId ? null : $this->jobs->find($deposit->importJobId);

        if (null !== $previous && JobStatus::Failed->value !== $previous->getStatus()) {
            throw new DepositRefused('The import of this deposit has already started');
        }
    }

    /**
     * What the simulation shows is the merge of these files by this model: the hash of the content the files hold now,
     * in the order of the deposit, then the model as a merchant could have edited it.
     *
     * @throws DepositRefused
     */
    private function fingerprint(Deposit $deposit, SupplierModelDefinition $model): string
    {
        $hashes = '';

        foreach ($deposit->files as $file) {
            $hash = is_file($file->path) && !is_link($file->path) ? hash_file('sha256', $file->path) : false;

            if (false === $hash) {
                throw new DepositRefused('The files of the deposit are no longer available: deposit them again');
            }

            $hashes .= $hash;
        }

        return hash('sha256', $hashes.json_encode($model->toArray(), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_PRESERVE_ZERO_FRACTION));
    }

    private function merge(Deposit $deposit, SupplierModelDefinition $model): BuiltDeposit
    {
        $names = [];

        foreach ($deposit->files as $file) {
            $names[$file->path] = $file->name;
        }

        $built = $this->builder->build($model, $deposit->paths(), [], $names);
        $this->collisions?->remember($model, $deposit->paths(), $built->report);

        return $built;
    }

    /**
     * @return array{job: CsvImporterJob, started: bool}
     */
    private function launch(BuiltDeposit $built, SupplierModelDefinition $model, bool $dryRun, ?int $adminId): array
    {
        try {
            return $this->launcher->launch($model, $built->path, $dryRun, $adminId, $built->report->columns);
        } catch (\Throwable $failure) {
            @unlink($built->path);

            throw $failure;
        }
    }
}
