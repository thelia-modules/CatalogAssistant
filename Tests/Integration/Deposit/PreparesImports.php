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

namespace CatalogAssistant\Tests\Integration\Deposit;

use CatalogAssistant\Absence\AbsentProducts;
use CatalogAssistant\Absence\FileListRepository;
use CatalogAssistant\Absence\FileReferenceCollector;
use CatalogAssistant\Absence\SupplierImports;
use CatalogAssistant\Ai\StructuredCaller;
use CatalogAssistant\Analysis\AnswerApplier;
use CatalogAssistant\Analysis\NewValueResolver;
use CatalogAssistant\Analysis\ProfileRows;
use CatalogAssistant\Analysis\UnmatchedValues;
use CatalogAssistant\Analysis\ValueMatcher;
use CatalogAssistant\Deposit\DepositImport;
use CatalogAssistant\Deposit\DepositRefused;
use CatalogAssistant\Deposit\DepositRepository;
use CatalogAssistant\Deposit\Run\DepositImportLauncher;
use CatalogAssistant\Deposit\Run\DepositImportRunner;
use CatalogAssistant\Deposit\Run\ImportRunProgress;
use CatalogAssistant\Deposit\Run\ImportRunRepository;
use CatalogAssistant\Deposit\Run\RunDepositImport;
use CatalogAssistant\Import\ImportLauncher;
use CatalogAssistant\Merge\DepositMerger;
use CatalogAssistant\Merge\ReaderFactoryWorkSourceOpener;
use CatalogAssistant\Merge\WorkFileBuilder;
use CatalogAssistant\Merge\WorkFileStore;
use CatalogAssistant\Merge\WorkSourceOpener;
use CatalogAssistant\Merge\WorkTable;
use CatalogAssistant\Profile\ProfileGenerator;
use CatalogAssistant\Referential\ShopReferential;
use CatalogAssistant\Supplier\InvalidSupplierModel;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CatalogAssistant\Tests\Ai\ScriptedGateway;
use CatalogAssistant\Tests\Integration\RecordingJobStarter;
use CatalogAssistant\Tests\Integration\Writing\RecordingBus;
use CsvImporter\Admin\ImageArchiveExtractor;
use CsvImporter\Admin\JobStarter;
use CsvImporter\Admin\UploadStore;
use CsvImporter\Job\ImportJobRepository;
use CsvImporter\Mapping\MappingValidator;
use CsvImporter\Model\CsvImporterJob;
use CsvImporter\Parsing\NumberParser;
use CsvImporter\Profile\ProfileRepository;
use CsvImporter\Reader\ReaderFactory;
use CsvImporter\Rule\RuleSetFactory;

/**
 * The preparation of a simulation or of an import, as the request asks it and as the worker makes it.
 */
trait PreparesImports
{
    protected function importer(?JobStarter $starter = null, ?WorkSourceOpener $opener = null): DepositImport
    {
        $table = new WorkTable();
        $models = new SupplierModelRepository();

        return new DepositImport(
            new DepositRepository(),
            $models,
            new WorkFileBuilder(new DepositMerger($table, $opener ?? new ReaderFactoryWorkSourceOpener(new ReaderFactory())), $table, new WorkFileStore($this->directory())),
            new ImportLauncher(
                new ProfileGenerator(new MappingValidator(), new RuleSetFactory(new NumberParser())),
                new ProfileRepository(),
                new ImportJobRepository(),
                $starter ?? new RecordingJobStarter(),
                $models,
                new UploadStore($this->projectDirectory(), new ImageArchiveExtractor()),
            ),
            new ImportJobRepository(),
            new FileReferenceCollector(new FileListRepository(), $opener ?? new ReaderFactoryWorkSourceOpener(new ReaderFactory()), new ReaderFactory(), new RuleSetFactory(new NumberParser())),
            new FileListRepository(),
            new AbsentProducts(),
            new SupplierImports($models),
            unmatched: new UnmatchedValues($this->silentResolver($opener ?? new ReaderFactoryWorkSourceOpener(new ReaderFactory())), new ShopReferential()),
        );
    }

    /**
     * The resolver as the import uses it: it reads the files, it asks the AI nothing.
     */
    private function silentResolver(WorkSourceOpener $opener): NewValueResolver
    {
        $rules = new RuleSetFactory(new NumberParser());

        return new NewValueResolver($opener, $rules, new ValueMatcher(new StructuredCaller(new ScriptedGateway([]))), new AnswerApplier(), new ProfileRows($opener, $rules), new ProfileGenerator(new MappingValidator(), $rules));
    }

    protected function launcher(?RecordingBus $bus = null): DepositImportLauncher
    {
        return new DepositImportLauncher(new DepositRepository(), new ImportRunRepository(), $this->importer(), $bus ?? new RecordingBus());
    }

    protected function runner(?JobStarter $starter = null, ?WorkSourceOpener $opener = null): DepositImportRunner
    {
        return new DepositImportRunner(new DepositRepository(), new ImportRunRepository(), $this->importer($starter, $opener), 0);
    }

    /**
     * Asks and prepares at once; a refusal of the worker is thrown as the request would have thrown it.
     *
     * @return array{job: CsvImporterJob, started: bool}
     */
    protected function prepare(bool $dryRun, int $depositId, ?int $adminId, ?RecordingJobStarter $starter = null, bool $withdrawAbsent = false): array
    {
        $starter ??= new RecordingJobStarter();
        $bus = new RecordingBus();
        $asked = $dryRun ? $this->launcher($bus)->simulate($depositId, $adminId) : $this->launcher($bus)->import($depositId, $adminId, $withdrawAbsent, $withdrawAbsent ? $this->announcedAbsent($depositId) : null);
        $message = $bus->messages[0];
        \assert($message instanceof RunDepositImport);
        $this->runner($starter)->run($message->runId);
        $progress = (new ImportRunRepository())->progress($asked->runId);
        \assert($progress instanceof ImportRunProgress);

        if ('failed' === $progress->status) {
            throw DepositImportRunner::MODEL_REFUSED === $progress->error ? new InvalidSupplierModel((string) $progress->errorParameters['%reason%']) : new DepositRefused((string) $progress->error, $progress->errorParameters);
        }

        return ['job' => $starter->started[array_key_last($starter->started)], 'started' => $progress->jobStarted];
    }

    /**
     * The number of absent products the page of the deposit shows before the import.
     */
    protected function announcedAbsent(int $depositId): int
    {
        $deposit = (new DepositRepository())->find($depositId);
        $list = null === $deposit ? null : (new FileListRepository())->shownBy($deposit);

        return null === $list ? 0 : (new AbsentProducts())->count($list->id, (int) $deposit->supplierModelId);
    }
}
