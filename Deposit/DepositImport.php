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
 *
 * The checks a request makes read no file. The simulation and the import themselves take as long as the files are
 * long: a worker makes them, and tells it is alive through the beat it is given.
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
     * @throws InvalidSupplierModel when the deposit has no supplier model yet
     */
    public function assertCanSimulate(Deposit $deposit): void
    {
        $this->modelOf($deposit);
    }

    /**
     * @throws DepositRefused
     * @throws InvalidSupplierModel
     */
    public function assertCanImport(Deposit $deposit): void
    {
        $this->modelOf($deposit);
        $this->simulationOf($deposit);
        $this->assertNotImported($deposit);
    }

    /**
     * @param \Closure(bool=): void $beat
     *
     * @return array{job: CsvImporterJob, started: bool}
     *
     * @throws DepositRefused
     * @throws InvalidSupplierModel when the model cannot be imported
     */
    public function simulate(Deposit $deposit, ?int $adminId, \Closure $beat): array
    {
        $model = $this->modelOf($deposit);
        $fingerprint = $this->fingerprint($deposit, $model, $beat);

        return $this->launch($this->merge($deposit, $model, $beat), $model, true, $adminId, $beat, function (CsvImporterJob $job) use ($deposit, $fingerprint): void {
            $this->deposits->recordSimulation($deposit->id, (int) $job->getId(), $fingerprint, new \DateTimeImmutable());
        });
    }

    /**
     * The deposit was claimed by the request that asked for the import.
     *
     * @param \Closure(bool=): void $beat
     *
     * @return array{job: CsvImporterJob, started: bool}
     *
     * @throws DepositRefused
     * @throws InvalidSupplierModel
     */
    public function import(Deposit $deposit, ?int $adminId, \Closure $beat): array
    {
        $model = $this->modelOf($deposit);
        $this->assertUnchangedSinceSimulation($deposit, $model, $beat);

        // A worker stopped while the job is handed over leaves a deposit that knows it: it is never imported twice
        return $this->launch($this->merge($deposit, $model, $beat), $model, false, $adminId, $beat, function (CsvImporterJob $job) use ($deposit): void {
            $this->deposits->recordImport($deposit->id, (int) $job->getId());
        });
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
     * The simulation the merchant saw, when an import can follow it.
     *
     * @throws DepositRefused
     */
    private function simulationOf(Deposit $deposit): CsvImporterJob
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

        return $simulation;
    }

    /**
     * @param \Closure(bool=): void $beat
     *
     * @throws DepositRefused
     */
    private function assertUnchangedSinceSimulation(Deposit $deposit, SupplierModelDefinition $model, \Closure $beat): void
    {
        $simulation = $this->simulationOf($deposit);

        if (!hash_equals((string) $deposit->simulationFingerprint, $this->fingerprint($deposit, $model, $beat))) {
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
     * @param \Closure(bool=): void $beat
     *
     * @throws DepositRefused
     */
    private function fingerprint(Deposit $deposit, SupplierModelDefinition $model, \Closure $beat): string
    {
        $hashes = '';

        foreach ($deposit->files as $file) {
            $beat();
            $hash = is_file($file->path) && !is_link($file->path) ? hash_file('sha256', $file->path) : false;

            if (false === $hash) {
                throw new DepositRefused('The files of the deposit are no longer available: deposit them again');
            }

            $hashes .= $hash;
        }

        return hash('sha256', $hashes.json_encode($model->toArray(), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_PRESERVE_ZERO_FRACTION));
    }

    private function merge(Deposit $deposit, SupplierModelDefinition $model, \Closure $beat): BuiltDeposit
    {
        $names = [];

        foreach ($deposit->files as $file) {
            $names[$file->path] = $file->name;
        }

        $built = $this->builder->build($model, $deposit->paths(), [], $names, $beat);
        $this->collisions?->remember($model, $deposit->paths(), $built->report);

        return $built;
    }

    /**
     * The beat made just before the job is created is the last moment a preparation taken over stops: from there the
     * preparation is fresh for longer than the launch takes.
     *
     * @param \Closure(bool=): void          $beat
     * @param \Closure(CsvImporterJob): void $record
     *
     * @return array{job: CsvImporterJob, started: bool}
     */
    private function launch(BuiltDeposit $built, SupplierModelDefinition $model, bool $dryRun, ?int $adminId, \Closure $beat, \Closure $record): array
    {
        try {
            $beat(true);

            return $this->launcher->launch($model, $built->path, $dryRun, $adminId, $built->report->columns, $record);
        } catch (\Throwable $failure) {
            @unlink($built->path);

            throw $failure;
        }
    }
}
