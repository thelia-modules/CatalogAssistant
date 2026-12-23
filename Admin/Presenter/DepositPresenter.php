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

use CatalogAssistant\Analysis\Question;
use CatalogAssistant\Analysis\Run\AnalysisLauncher;
use CatalogAssistant\Analysis\Run\AnalysisProgress;
use CatalogAssistant\Analysis\SeriesRepository;
use CatalogAssistant\Deposit\Deposit;
use CatalogAssistant\Deposit\Run\DepositImportRunner;
use CatalogAssistant\Deposit\Run\ImportRunProgress;
use CatalogAssistant\Deposit\Run\ImportRunRepository;
use CatalogAssistant\Deposit\Run\ImportRunStatus;
use CatalogAssistant\Import\SimulationCreations;
use CatalogAssistant\Merge\CollisionStore;
use CatalogAssistant\Model\AnalysisRunQuery;
use CatalogAssistant\Profile\WeightUnit;
use CatalogAssistant\Recognition\DepositFile;
use CatalogAssistant\Recognition\SupplierRecognizer;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CsvImporter\Admin\ReportPresenter;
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

    /**
     * The files of the deposit that no file of the model reads: a few are named, the others counted.
     */
    public const MAX_UNMATCHED_SHOWN = 20;

    public function __construct(
        private SupplierModelRepository $models,
        private SupplierRecognizer $recognizer,
        private AnalysisLauncher $analyses,
        private ImportJobRepository $jobs,
        private CollisionStore $collisions,
        private WeightUnit $weightUnit,
        private ImportRunRepository $preparations,
        private DepositFeedback $feedback,
        private CreationsPresenter $creations,
        private SimulationCreations $simulationCreations,
        private SeriesRepository $series = new SeriesRepository(),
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
        $preparation = $this->preparation($deposit);
        $unmatched = null === $model ? [] : $this->collisions->recallUnmatchedFiles($model, $deposit->paths());
        $moving = ($preparation['living'] ?? false) || 'queued' === ($analysis['status'] ?? null) || 'running' === ($analysis['status'] ?? null)
            || $this->isMoving($simulation) || $this->isMoving($import) || $deposit->importStarting;

        return [
            'deposit' => $deposit,
            'files' => array_map(static fn ($file): array => ['name' => $file->name, 'size' => $file->size], $deposit->files),
            'model' => $model,
            'recognition' => $this->recognition($deposit),
            'analysis' => $analysis,
            'asked_again' => $this->askedAgain($deposit, $analysis['series_id'] ?? null),
            'waiting_series' => null === $model?->id ? null : $this->series->openIdOfModel($model->id),
            'blocking_questions' => $this->blockingQuestions($model),
            'waiting_values' => $this->waitingValues($model, $analysis),
            'preparation' => $preparation,
            'unmatched_files' => \array_slice($unmatched, 0, self::MAX_UNMATCHED_SHOWN),
            'unmatched_count' => \count($unmatched),
            'simulation' => $simulation,
            'simulation_creations' => ($simulation['finished'] ?? false) ? $this->creationsOf($simulation['id']) : null,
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
     * The questions that hold back the import, counted by the series that asks them.
     *
     * @return array{total: int, series: array<int, int>}
     */
    private function blockingQuestions(?SupplierModelDefinition $model): array
    {
        $waiting = null === $model?->id ? [] : $this->series->questionsBlockingImport($model->id);

        return ['total' => \count($waiting), 'series' => array_count_values(array_map(static fn (Question $question): int => $question->seriesId, $waiting))];
    }

    /**
     * The values left without a match that still wait: those of the supplier, or of the series of a supplier the module
     * does not know yet.
     *
     * @param array<string, mixed>|null $analysis
     */
    private function waitingValues(?SupplierModelDefinition $model, ?array $analysis): int
    {
        if (null !== $model) {
            return \count($model->awaitedUnmatched());
        }

        $series = isset($analysis['series_id']) ? $this->series->find((int) $analysis['series_id']) : null;

        // A model that holds none leaves the word to the analysis
        if (null === $series?->proposedModel || [] === ($series->proposedModel['unmatched'] ?? [])) {
            return $analysis['unmatched_values'] ?? 0;
        }

        return \count(SupplierModelDefinition::fromArray($series->proposedModel)->awaitedUnmatched($series->openColumns()));
    }

    /**
     * The kinds are named as the reports of CsvImporter name them.
     *
     * @return array{total: int, items: list<array{kind: string, name: string}>}
     */
    private function creationsOf(int $jobId): array
    {
        $creations = $this->simulationCreations->ofJob($jobId);
        $creations['items'] = array_map(fn (array $item): array => ['kind' => $this->feedback->reason('kind.'.$item['kind'], [], ReportPresenter::DOMAIN), 'name' => $item['name']], $creations['items']);

        return $creations;
    }

    /**
     * The sentence of a preparation that failed, in the language of the page: the reason a supplier model is refused for
     * is a sentence of the catalog too.
     */
    public function failureOf(ImportRunProgress $preparation): string
    {
        $domain = $preparation->errorDomain ?? DepositFeedback::DOMAIN;
        $parameters = $preparation->errorParameters;

        if (DepositImportRunner::MODEL_REFUSED === $preparation->error) {
            $parameters['%reason%'] = $this->feedback->reason((string) ($parameters['%reason%'] ?? ''));
        }

        return $this->feedback->reason((string) $preparation->error, $parameters, $domain);
    }

    /**
     * Where the last simulation or import asked stands, while the page has something to say about it.
     *
     * @return array{dry_run: bool, living: bool, queued: bool, stale: bool, not_started: bool, error: ?string, job_waiting: bool}|null
     */
    private function preparation(Deposit $deposit): ?array
    {
        $preparation = $this->preparations->latestOfDeposit($deposit->id);

        if (null === $preparation) {
            return null;
        }

        $age = null === $preparation->createdAt ? 0 : max(0, time() - $preparation->createdAt->getTimestamp());

        $jobQueued = 'queued' === ($this->job($preparation->dryRun ? $deposit->simulationJobId : $deposit->importJobId)['status'] ?? null);
        // The worker was lost once the job of the import was recorded: that job waits, and no second import can be asked
        $importWaits = $preparation->stale && !$preparation->dryRun && $jobQueued;

        return [
            'dry_run' => $preparation->dryRun,
            'living' => $preparation->isLiving(),
            'queued' => ImportRunStatus::Queued->value === $preparation->status,
            'stale' => $preparation->stale && !$importWaits,
            'not_started' => ImportRunStatus::Queued->value === $preparation->status && $age > self::WAITING_SECONDS,
            'error' => ImportRunStatus::Failed->value === $preparation->status ? $this->failureOf($preparation) : null,
            'job_waiting' => $importWaits || (ImportRunStatus::Done->value === $preparation->status && !$preparation->jobStarted && $jobQueued),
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
        $series = isset($outcome['seriesId']) ? $this->series->find((int) $outcome['seriesId']) : null;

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
            'open_questions' => true === $series?->isOpen() ? \count($series->openQuestions()) : 0,
            // The model of a supplier the module does not know yet is only saved when its series is finished
            'to_finish' => true === $series?->isOpen() && null === $series->supplierModelId,
            'creations' => isset($outcome['seriesId']) ? $this->creations->ofSeries((int) $outcome['seriesId']) : ['total' => 0, 'items' => []],
            'candidates' => $outcome['candidates'] ?? [],
            'cost' => $outcome['cost'] ?? null,
            'requests' => $outcome['requests'] ?? null,
            'applied_without_question' => $outcome['appliedWithoutQuestion'] ?? null,
            'unmatched_values' => $outcome['unmatchedValues'] ?? 0,
            // The values the analysis stopped before matching are counted apart: these are beyond its bounds
            'beyond_bounds' => max(0, ($outcome['deferredValues'] ?? 0) + ($outcome['deferredReferences'] ?? 0) - ($outcome['unmatchedValues'] ?? 0)),
        ];
    }

    /**
     * The values the AI gave no usable answer for, which a new analysis of this deposit asks it about again: those of the
     * supplier, or of the series of a supplier the module does not know yet.
     */
    private function askedAgain(Deposit $deposit, ?int $seriesId): int
    {
        $questions = match (true) {
            null !== $deposit->supplierModelId => $this->series->openQuestionsOfModel($deposit->supplierModelId),
            null !== $seriesId => $this->series->find($seriesId)?->openQuestions() ?? [],
            default => [],
        };

        return \count(array_filter($questions, static fn (Question $question): bool => $question->proposal->isUnanswered()));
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
