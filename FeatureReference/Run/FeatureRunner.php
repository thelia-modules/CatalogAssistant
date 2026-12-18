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

namespace CatalogAssistant\FeatureReference\Run;

use CatalogAssistant\Ai\AiCallFailed;
use CatalogAssistant\Ai\CallObserver;
use CatalogAssistant\Deposit\DepositRepository;
use CatalogAssistant\FeatureReference\FeatureReferenceService;
use CatalogAssistant\FeatureReference\InvalidFeatureProposal;
use CatalogAssistant\FeatureReference\InvalidMappingTable;
use CatalogAssistant\FeatureReference\MappingTableStore;
use CatalogAssistant\Model\FeatureRun;
use CatalogAssistant\Supplier\InvalidSupplierModel;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CsvImporter\Reader\UnreadableFileException;
use Thelia\Model\AdminQuery;

/**
 * Prepares the feature reference of the model of a run, from the files of its deposit: the same preparation the merchant
 * used to wait for in the request. A refusal of the AI stops the run with the reason, and says whether trying later can
 * change it; the proposal is stored only when the preparation succeeds. The worker takes the run with a beat and beats
 * again before each try of each call of the AI.
 */
final readonly class FeatureRunner
{
    public const UNEXPECTED_ERROR = 'The preparation stopped on an unexpected error. Try again, and tell the person who looks after the shop if it lasts.';
    public const UNREADABLE_FILE = 'A file of the deposit cannot be read. Check that it is a CSV file or an xlsx workbook, and deposit it again.';
    public const MISSING_DEPOSIT = 'This deposit does not exist.';
    public const MISSING_MODEL = 'This supplier model does not exist.';
    public const CANNOT_PREPARE = 'The proposal cannot be made: %reason%';
    public const MISSING_TABLE = 'The mapping table is no longer there: send it again with the preparation.';

    public function __construct(
        private FeatureRunRepository $runs,
        private DepositRepository $deposits,
        private SupplierModelRepository $models,
        private FeatureReferenceService $service,
        private CallObserver $observer,
        private MappingTableStore $tables,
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
        } catch (FeatureRunLost) {
            return;
        } catch (AiCallFailed $failure) {
            $this->fail($run, $failure->getMessage(), [], $failure->retryLater);
        } catch (UnreadableFileException) {
            $this->fail($run, self::UNREADABLE_FILE, [], false);
        } catch (InvalidMappingTable $refused) {
            $this->fail($run, $refused->template, $refused->parameters, false);
        } catch (InvalidFeatureProposal|InvalidSupplierModel $refused) {
            $this->fail($run, self::CANNOT_PREPARE, ['%reason%' => $refused->getMessage()], false);
        } catch (\Throwable $exception) {
            $this->fail($run, self::UNEXPECTED_ERROR, [], false);

            throw $exception;
        }
    }

    private function process(FeatureRun $run): void
    {
        $model = $this->models->find($run->getSupplierModelId());

        if (null === $model) {
            $this->runs->fail($run, self::MISSING_MODEL, [], false);

            return;
        }

        $deposit = $this->deposits->find($run->getDepositId());

        if (null === $deposit || $deposit->supplierModelId !== $model->id) {
            $this->runs->fail($run, self::MISSING_DEPOSIT, [], false);

            return;
        }

        $names = [];

        foreach ($deposit->files as $file) {
            $names[$file->path] = $file->name;
        }

        $locales = array_values(array_map('strval', json_decode($run->getLocales(), true, 4, \JSON_THROW_ON_ERROR)));

        $table = $run->getMappingTable();

        if (null !== $table && !$this->tables->isKept($table)) {
            $this->runs->fail($run, self::MISSING_TABLE, [], false);

            return;
        }

        $this->observer->arm(fn () => $this->runs->beat($run));

        try {
            $stored = $this->service->prepare($model, $deposit->paths(), $locales, $table, $names, $this->reasonLocaleOf($run));
        } finally {
            $this->observer->disarm();
        }

        $this->runs->finish($run, $stored->id);
        $this->tables->discard($table);
    }

    /**
     * The reasons are written in the language of the admin who started the preparation; the shop language when there is
     * none or when his account has none.
     */
    private function reasonLocaleOf(FeatureRun $run): ?string
    {
        $adminId = $run->getAdminId();
        $locale = null === $adminId ? null : AdminQuery::create()->findPk($adminId)?->getLocale();

        return null === $locale || '' === $locale ? null : $locale;
    }

    /**
     * A worker that lost its run has no status to write: the run is the new worker's.
     *
     * @param array<string, scalar> $parameters
     */
    private function fail(FeatureRun $run, string $message, array $parameters, bool $retryLater): void
    {
        try {
            $this->runs->fail($run, $message, $parameters, $retryLater);
        } catch (FeatureRunLost) {
        }
    }
}
