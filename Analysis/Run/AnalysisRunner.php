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

use CatalogAssistant\Ai\AiCallFailed;
use CatalogAssistant\Ai\CallObserver;
use CatalogAssistant\Analysis\AnalysisOutcome;
use CatalogAssistant\Analysis\DepositAnalyzer;
use CatalogAssistant\Analysis\OutcomeStatus;
use CatalogAssistant\Analysis\TooManyFileKinds;
use CatalogAssistant\Deposit\Deposit;
use CatalogAssistant\Deposit\DepositRepository;
use CatalogAssistant\Model\AnalysisRun;
use CsvImporter\Reader\UnreadableFileException;
use Thelia\Model\Lang;

/**
 * Analyses the files of the deposit of a run: a deposit of a known supplier gets its new values matched, an unknown one
 * gets a model proposed with its questions. A deposit that was recognised as a known supplier is put under its model
 * when one model fits, and left alone when two fit (the outcome then says so). A refusal of the AI stops the run with
 * the reason, and says whether trying later can change it. The worker takes the run with a beat and beats again before
 * each try of each call of the AI, so that an analysis of several calls, each as long as the provider takes, is never
 * taken for lost while it works.
 */
final readonly class AnalysisRunner
{
    public const UNEXPECTED_ERROR = 'The analysis stopped on an unexpected error. Try again, and tell the person who looks after the shop if it lasts.';
    public const TOO_MANY_KINDS = 'This deposit holds %found% different kinds of files, and at most %max% can be analysed at once. Remove the files you do not need to import, or split the deposit, then start the analysis again.';
    public const UNREADABLE_FILE = 'A file of the deposit cannot be read. Check that it is a CSV file or an xlsx workbook, and deposit it again.';
    public const MISSING_DEPOSIT = 'This deposit does not exist.';
    public const MISSING_MODEL = 'This supplier model does not exist.';

    public function __construct(
        private AnalysisRunRepository $runs,
        private DepositRepository $deposits,
        private DepositAnalyzer $analyzer,
        private AnalysisOutcomeSerializer $serializer,
        private CallObserver $observer,
    ) {
    }

    public function run(int $runId): void
    {
        $run = $this->runs->claim($runId);

        if (null === $run) {
            return;
        }

        try {
            $this->process($run);
        } catch (AnalysisRunLost) {
            return;
        } catch (AiCallFailed $failure) {
            $this->fail($run, $failure->getMessage(), $failure->retryLater);
        } catch (TooManyFileKinds $refused) {
            $this->fail($run, self::TOO_MANY_KINDS, false, ['%found%' => (string) $refused->found, '%max%' => (string) $refused->maximum]);
        } catch (UnreadableFileException) {
            $this->fail($run, self::UNREADABLE_FILE, false);
        } catch (\Throwable $exception) {
            $this->fail($run, self::UNEXPECTED_ERROR, false);

            throw $exception;
        }
    }

    private function process(AnalysisRun $run): void
    {
        $deposit = $this->deposits->find($run->getDepositId());

        if (null === $deposit) {
            $this->runs->fail($run, self::MISSING_DEPOSIT, [], false);

            return;
        }

        if (null === $deposit->supplierModelId && null === $deposit->modelName) {
            $this->runs->fail($run, self::MISSING_MODEL, [], false);

            return;
        }

        $this->observer->arm(fn () => $this->runs->beat($run));

        try {
            $outcome = $this->analyse($deposit, $run->getLocale());
        } finally {
            $this->observer->disarm();
        }

        $this->runs->finish($run, $this->serializer->serialize($outcome), $this->recognisedModelOf($deposit, $outcome));
    }

    /**
     * The run keeps the language of the merchant who started it: the reasons are written in it. The shop is read in its own default language.
     */
    private function analyse(Deposit $deposit, string $reasonLocale): AnalysisOutcome
    {
        $shopLocale = Lang::getDefaultLanguage()->getLocale();

        if (null !== $deposit->supplierModelId) {
            return $this->analyzer->resolveNewValues($deposit->supplierModelId, $deposit->inputs(), $shopLocale, $reasonLocale);
        }

        return $this->analyzer->analyse((string) $deposit->modelName, $deposit->inputs(), $shopLocale, $deposit->categoryExclusions, $reasonLocale);
    }

    /**
     * The model a deposit of a new name was recognised as: one model only, an ambiguous outcome attaches nothing.
     */
    public function recognisedModelOf(Deposit $deposit, AnalysisOutcome $outcome): ?int
    {
        if (null !== $deposit->supplierModelId || OutcomeStatus::Recognized !== $outcome->status) {
            return null;
        }

        return $outcome->model?->id;
    }

    /**
     * A worker that lost its run has no status to write: the run is the new worker's.
     *
     * @param array<string, string> $parameters
     */
    private function fail(AnalysisRun $run, string $message, bool $retryLater, array $parameters = []): void
    {
        try {
            $this->runs->fail($run, $message, $parameters, $retryLater);
        } catch (AnalysisRunLost) {
        }
    }
}
