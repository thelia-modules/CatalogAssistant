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

use CatalogAssistant\Absence\AbsentProducts;
use CatalogAssistant\Absence\FileListRepository;
use CatalogAssistant\Absence\FileReferenceCollector;
use CatalogAssistant\Absence\SupplierImports;
use CatalogAssistant\Analysis\Question;
use CatalogAssistant\Analysis\SeriesRepository;
use CatalogAssistant\Analysis\UnmatchedValues;
use CatalogAssistant\Deposit\Run\ImportRunRepository;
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
use CsvImporter\Reader\UnreadableFileException;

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
        private FileReferenceCollector $references,
        private FileListRepository $lists,
        private AbsentProducts $absent,
        private SupplierImports $supplierImports,
        private UnmatchedValues $unmatched,
        private ?CollisionStore $collisions = null,
        private SeriesRepository $series = new SeriesRepository(),
        private ImportRunRepository $runs = new ImportRunRepository(),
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
        // Asked by the web request, under the lock of the deposit: no file is read here, import() reads them
        $this->assertNoQuestionWaits($this->modelOf($deposit));
        $simulation = $this->simulationOf($deposit);
        $this->assertNotImported($deposit);
        $this->assertNoImportSince($deposit, $simulation, $deposit->importJobId);
    }

    /**
     * Taking products offline was agreed to with a number on the page: never more than it.
     *
     * @param int|null $announced the number of absent products the page showed, null when the request says none
     *
     * @throws DepositRefused
     */
    public function assertNoMoreAbsentThanAnnounced(Deposit $deposit, ?int $announced): void
    {
        $list = $this->lists->shownBy($deposit);

        if (null === $announced || null === $list || $this->absent->count($list->id, (int) $deposit->supplierModelId) > $announced) {
            throw new DepositRefused('The number of absent products is no longer the one shown: simulate again');
        }
    }

    /**
     * The failed imports of this deposit read the files of its simulation: they do not make them out of date.
     *
     * @throws DepositRefused
     */
    private function assertNoImportSince(Deposit $deposit, CsvImporterJob $simulation, ?int $ownFailedJobId): void
    {
        $ownFailedJobIds = $this->runs->failedImportJobIds($deposit->id);

        if (null !== $ownFailedJobId) {
            $ownFailedJobIds[] = $ownFailedJobId;
        }

        if ($this->supplierImports->askedAfter($simulation, (int) $deposit->supplierModelId, $ownFailedJobIds)) {
            throw new DepositRefused('Another import of this supplier was made since the simulation: simulate again');
        }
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

        return $this->launch($deposit, $this->merge($deposit, $model, $beat), $model, true, $adminId, $beat, function (CsvImporterJob $job) use ($deposit, $fingerprint): void {
            $this->deposits->recordSimulation($deposit->id, (int) $job->getId(), $fingerprint, new \DateTimeImmutable());
        });
    }

    /**
     * The deposit was claimed by the request that asked for the import.
     *
     * @param \Closure(bool=): void $beat
     * @param int|null              $previousImportJobId the job of the import of this deposit that failed before
     * @param bool                  $withdrawAbsent      what the merchant ticked: whether the products the files no longer hold go offline
     * @param int|null              $announcedAbsent     the number of them the merchant was shown
     *
     * @return array{job: CsvImporterJob, started: bool}
     *
     * @throws DepositRefused
     * @throws InvalidSupplierModel
     */
    public function import(Deposit $deposit, ?int $adminId, \Closure $beat, ?int $previousImportJobId = null, bool $withdrawAbsent = false, ?int $announcedAbsent = null): array
    {
        $model = $this->modelOf($deposit);
        $this->assertNoQuestionWaits($model);
        $this->assertEveryValueMatched($deposit, $model);
        $this->assertUnchangedSinceSimulation($deposit, $model, $beat, $previousImportJobId, $withdrawAbsent);

        // A worker stopped while the job is handed over leaves a deposit that knows it: it is never imported twice
        return $this->launch($deposit, $this->merge($deposit, $model, $beat), $model, false, $adminId, $beat, function (CsvImporterJob $job) use ($deposit): void {
            $this->deposits->recordImport($deposit->id, (int) $job->getId());
        }, $withdrawAbsent, $announcedAbsent);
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
     * A value the AI gave no usable answer for, or was never asked about to the end, is in no dictionary yet: imported now,
     * the text of the file would be taken for a category or a value of the shop.
     *
     * @throws DepositRefused
     */
    private function assertNoQuestionWaits(SupplierModelDefinition $model): void
    {
        $waiting = null === $model->id ? [] : array_filter($this->series->openQuestionsOfModel($model->id), static fn (Question $question): bool => $question->proposal->mustBeAnswered());

        if ([] !== $waiting) {
            throw new DepositRefused('%count% value(s) the AI gave no usable answer for wait for yours: answer the questions of this supplier before importing', ['%count%' => (string) \count($waiting)]);
        }
    }

    /**
     * The values left without a match have no question: the files of the deposit say whether they hold one.
     *
     * @throws DepositRefused
     */
    private function assertEveryValueMatched(Deposit $deposit, SupplierModelDefinition $model): void
    {
        try {
            $unmatched = $this->unmatched->countIn($model, $deposit->inputs());
        } catch (UnreadableFileException) {
            throw new DepositRefused('The files of the deposit are no longer available: deposit them again');
        }

        if ($unmatched > 0) {
            throw new DepositRefused('%count% value(s) of these files were not matched yet: analyse the files again, or answer for them yourself on this page, before importing', ['%count%' => (string) $unmatched]);
        }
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
    private function assertUnchangedSinceSimulation(Deposit $deposit, SupplierModelDefinition $model, \Closure $beat, ?int $previousImportJobId, bool $withdrawAbsent): void
    {
        $simulation = $this->simulationOf($deposit);
        $this->assertNoImportSince($deposit, $simulation, $previousImportJobId);

        if (!hash_equals((string) $deposit->simulationFingerprint, $this->fingerprint($deposit, $model, $beat))) {
            throw new DepositRefused('The files or the supplier model changed since the simulation: simulate again');
        }

        if (!$this->jobs->writesAnything($simulation) && !$this->changesTheProductsOfTheSupplier($deposit, (int) $model->id, $withdrawAbsent)) {
            throw new DepositRefused('The simulation creates and updates nothing: there is nothing to import');
        }
    }

    /**
     * An import whose lines change nothing is still one that takes products offline, or brings withdrawn ones back.
     */
    private function changesTheProductsOfTheSupplier(Deposit $deposit, int $supplierModelId, bool $withdrawAbsent): bool
    {
        $list = $this->lists->latestOfDeposit($deposit->id);

        if (null === $list || !$this->lists->holdsReferences($list->id)) {
            return false;
        }

        if ($withdrawAbsent && 0 === $list->unreadableLines && $this->absent->count($list->id, $supplierModelId) > 0) {
            return true;
        }

        return $this->absent->returningCount($list->id, $supplierModelId) > 0;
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
    private function launch(Deposit $deposit, BuiltDeposit $built, SupplierModelDefinition $model, bool $dryRun, ?int $adminId, \Closure $beat, \Closure $record, bool $withdrawAbsent = false, ?int $announcedAbsent = null): array
    {
        try {
            $listId = $this->references->collect($deposit, $model, $built->path, fn () => $this->launcher->mappingOf($model, $built->path, $built->report->columns), $beat);
            // The choice follows the job even when nothing could be listed: the page then says nothing was taken offline
            if (null === $listId && $withdrawAbsent) {
                $listId = $this->lists->open($deposit->id);
            }

            $beat(true);

            return $this->launcher->launch($model, $built->path, $dryRun, $adminId, $built->report->columns, function (CsvImporterJob $job) use ($listId, $record, $withdrawAbsent, $announcedAbsent): void {
                null === $listId || $this->lists->attach($listId, (int) $job->getId(), $withdrawAbsent, $announcedAbsent);
                $record($job);
            });
        } catch (\Throwable $failure) {
            @unlink($built->path);

            throw $failure;
        }
    }
}
