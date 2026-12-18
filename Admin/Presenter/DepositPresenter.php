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

namespace CatalogAssistant\Admin\Presenter;

use CatalogAssistant\Analysis\Run\AnalysisLauncher;
use CatalogAssistant\Analysis\Run\AnalysisProgress;
use CatalogAssistant\Deposit\Deposit;
use CatalogAssistant\Merge\CollisionStore;
use CatalogAssistant\Model\AnalysisRunQuery;
use CatalogAssistant\Profile\WeightUnit;
use CatalogAssistant\Recognition\DepositFile;
use CatalogAssistant\Recognition\SupplierRecognizer;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CsvImporter\Job\ImportJobRepository;
use CsvImporter\Job\JobStatus;
use CsvImporter\Model\CsvImporterJob;

/**
 * What the page of a deposit shows: the files, who the supplier looks like, where the analysis stands, the simulation and
 * the import. Reading it calls no AI and writes nothing.
 */
final readonly class DepositPresenter
{
    public const REFRESH_SECONDS = 3;
    public const MAX_REFRESH_ROUNDS = 200;

    /**
     * A run that no worker took after this long: the command that starts a worker is shown.
     */
    public const WAITING_SECONDS = 60;

    public const CONSOLE_COMMAND = 'bin/console messenger:consume async_heavy';

    public function __construct(
        private SupplierModelRepository $models,
        private SupplierRecognizer $recognizer,
        private AnalysisLauncher $analyses,
        private ImportJobRepository $jobs,
        private CollisionStore $collisions,
        private WeightUnit $weightUnit,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function show(Deposit $deposit, int $round): array
    {
        $model = null === $deposit->supplierModelId ? null : $this->models->find($deposit->supplierModelId);
        $analysis = $this->analysis($deposit);
        $simulation = $this->job($deposit->simulationJobId);
        $import = $this->job($deposit->importJobId);
        $moving = 'queued' === ($analysis['status'] ?? null) || 'running' === ($analysis['status'] ?? null)
            || $this->isMoving($simulation) || $this->isMoving($import) || $deposit->importStarting;

        return [
            'deposit' => $deposit,
            'files' => array_map(static fn ($file): array => ['name' => $file->name, 'size' => $file->size], $deposit->files),
            'model' => $model,
            'recognition' => $this->recognition($deposit),
            'analysis' => $analysis,
            'simulation' => $simulation,
            'import_job' => $import,
            'merge_collisions' => null === $model ? [] : array_map(static fn ($collision): array => $collision->toArray(), $this->collisions->recall($model, $deposit->paths())),
            'merge_repeated_references' => null === $model ? [] : array_map(static fn ($references): array => $references->toArray(), $this->collisions->recallRepeatedReferences($model, $deposit->paths())),
            'merge_label_lines' => null === $model ? [] : array_map(static fn ($labels): array => $labels->toArray(), $this->collisions->recallLabelLines($model, $deposit->paths())),
            'weight_units' => null === $model ? [] : $this->weightUnit->unconverted($model),
            'import_open' => null === $import || 'failed' === $import['status'],
            'refresh_seconds' => self::REFRESH_SECONDS,
            'refresh_round' => $moving && $round < self::MAX_REFRESH_ROUNDS ? $round + 1 : null,
            'max_refresh_round' => self::MAX_REFRESH_ROUNDS,
            'console_command' => self::CONSOLE_COMMAND,
        ];
    }

    /**
     * Told from the headers read when the files were deposited: showing the page opens no file (it only checks that each
     * one is still there).
     *
     * @return array{status: string, candidates: list<array{modelId: ?int, name: string, percent: int}>}|null null when a file is gone, or was deposited before the headers were kept
     */
    private function recognition(Deposit $deposit): ?array
    {
        $files = [];

        foreach ($deposit->files as $file) {
            if (null === $file->headers || !is_file($file->path)) {
                return null;
            }

            $files[] = new DepositFile($file->name, $file->headers, $file->twoLineHeaders);
        }

        $result = $this->recognizer->recognize($this->models->all(), $files);

        return [
            'status' => $result->status->value,
            'candidates' => array_map(static fn ($candidate): array => ['modelId' => $candidate->modelId, 'name' => $candidate->modelName, 'percent' => (int) round($candidate->score * 100)], $result->candidates),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function analysis(Deposit $deposit): ?array
    {
        $progress = $this->analyses->latestOfDeposit($deposit->id);

        if (!$progress instanceof AnalysisProgress) {
            return null;
        }

        $created = AnalysisRunQuery::create()->findPk($progress->runId)?->getCreatedAt();
        $age = null === $created ? 0 : max(0, time() - $created->getTimestamp());
        $outcome = $progress->outcome ?? [];

        return [
            'run_id' => $progress->runId,
            'status' => $progress->status,
            'error' => $progress->error,
            'error_parameters' => $progress->errorParameters,
            'retry_later' => $progress->retryLater,
            'stale' => $progress->stale,
            'not_started' => 'queued' === $progress->status && $age > self::WAITING_SECONDS,
            'outcome_status' => $outcome['status'] ?? null,
            'model_id' => $outcome['modelId'] ?? null,
            'series_id' => $outcome['seriesId'] ?? null,
            'candidates' => $outcome['candidates'] ?? [],
            'cost' => $outcome['cost'] ?? null,
            'requests' => $outcome['requests'] ?? null,
            'applied_without_question' => $outcome['appliedWithoutQuestion'] ?? null,
        ];
    }

    /**
     * @return array{id: int, status: string, finished: bool, createdAt: ?\DateTimeInterface, writes: bool, unchanged: int, failed: int}|null
     */
    private function job(?int $jobId): ?array
    {
        $job = null === $jobId || $jobId < 1 ? null : $this->jobs->find($jobId);

        if (!$job instanceof CsvImporterJob) {
            return null;
        }

        return [
            'id' => (int) $job->getId(),
            'status' => $job->getStatus(),
            'finished' => JobStatus::Done->value === $job->getStatus(),
            'createdAt' => $job->getCreatedAt(),
            'writes' => $this->jobs->writesAnything($job),
            'unchanged' => (int) $job->getUnchangedRows(),
            'failed' => (int) $job->getFailedRows(),
        ];
    }

    /**
     * @param array{status: string}|null $job
     */
    private function isMoving(?array $job): bool
    {
        return null !== $job && \in_array($job['status'], [JobStatus::Queued->value, JobStatus::Running->value], true);
    }
}
