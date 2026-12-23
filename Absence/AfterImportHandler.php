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

namespace CatalogAssistant\Absence;

use CsvImporter\Import\CatalogImportRunner;
use CsvImporter\Job\ImportJobRepository;
use CsvImporter\Job\JobStatus;
use CsvImporter\Job\RunCatalogImportJob;
use CsvImporter\Model\Map\CsvImporterJobTableMap;
use CsvImporter\Report\ReportMessage;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Runs after the import itself, in a shop with a queue: the lower priority puts it second. An import that failed leaves
 * a job that is not done, and nothing is applied. One that stopped on an error is run again by the next delivery of the
 * message: this handler fails too, or that delivery would skip it.
 */
#[AsMessageHandler(priority: -10)]
final readonly class AfterImportHandler
{
    public function __construct(
        private AbsenceApplier $applier,
        private FileListRepository $lists,
        private ImportJobRepository $jobs,
    ) {
    }

    public function __invoke(RunCatalogImportJob $message): void
    {
        if ($this->stoppedOnAnError($message->jobId)) {
            throw new ImportToBeReplayed(\sprintf('The import job %d stopped on an error: what follows it is not done', $message->jobId));
        }

        $this->applier->apply($message->jobId);
    }

    /**
     * Only for an import this module has something to follow: a job cancelled, refused or waiting is left as it is.
     */
    private function stoppedOnAnError(int $jobId): bool
    {
        if (null === $this->lists->ofJob($jobId)) {
            return false;
        }

        CsvImporterJobTableMap::clearInstancePool();
        $job = $this->jobs->find($jobId);

        return null !== $job
            && 0 === (int) $job->getDryRun()
            && JobStatus::Failed->value === $job->getStatus()
            && (new ReportMessage(CatalogImportRunner::UNEXPECTED_ERROR))->toJson() === $job->getError();
    }
}
