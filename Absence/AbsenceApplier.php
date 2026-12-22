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

use CatalogAssistant\Deposit\Deposit;
use CatalogAssistant\Deposit\DepositRepository;
use CatalogAssistant\Model\Map\DepositTableMap;
use CsvImporter\Job\ImportJobRepository;
use CsvImporter\Job\JobStatus;
use CsvImporter\Model\CsvImporterJob;
use CsvImporter\Model\Map\CsvImporterJobTableMap;

/**
 * What follows a real import of a deposit: the withdrawn products its files hold again go back to review and, when the
 * merchant asked for it, the products its files no longer hold are taken offline. Done once for a job: a job handed out
 * again must not take offline what the merchant has put back online since. Nothing is done once a later import of the
 * supplier was asked, or long after the import ended: the references listed are those of older files. Only what was
 * chosen and announced when the job was asked counts.
 */
final readonly class AbsenceApplier
{
    /**
     * What follows an import is not run later than this after its end: a newer file may have been imported since with
     * another profile, which nothing here would see.
     */
    public const FOLLOW_UP_LIFETIME_SECONDS = 86400;

    public function __construct(
        private FileListRepository $lists,
        private ImportJobRepository $jobs,
        private DepositRepository $deposits,
        private Withdrawals $withdrawals,
        private SupplierImports $imports,
        private AbsentProducts $absent,
        private int $supplierWaitSeconds = 60,
    ) {
    }

    /**
     * @return bool false when another process is handling this job: two at once would compare the products with a list
     *              the first one is already emptying
     *
     * @throws SupplierBusy when what follows another import of the supplier does not end in time
     */
    public function apply(int $jobId): bool
    {
        if (!$this->lists->lockJob($jobId)) {
            return false;
        }

        try {
            $this->applyLocked($jobId);
        } finally {
            $this->lists->unlockJob($jobId);
        }

        return true;
    }

    /**
     * @return AbsenceRetry|null null when nothing is left to follow: the import did not succeed, it was followed to the
     *                           end, or nothing of its files was listed and no product was to be taken offline
     */
    public function retryOf(Deposit $deposit): ?AbsenceRetry
    {
        if (null === $deposit->importJobId || null === $deposit->supplierModelId) {
            return null;
        }

        $job = $this->doneRealImport($deposit->importJobId);

        if (null === $job) {
            return null;
        }

        $list = $this->lists->ofJob($deposit->importJobId);

        if (null === $list || $list->applied) {
            return null;
        }

        if ($this->imports->askedAfter($job, $deposit->supplierModelId)) {
            return AbsenceRetry::Superseded;
        }

        if ($this->isTooOld($job)) {
            return AbsenceRetry::Expired;
        }

        return $this->lists->holdsReferences($list->id) ? AbsenceRetry::Available : AbsenceRetry::Impossible;
    }

    /**
     * @return bool whether the box was ticked when the import of the deposit was asked
     */
    public function withdrawalAsked(Deposit $deposit): bool
    {
        return null !== $deposit->importJobId && true === $this->lists->ofJob($deposit->importJobId)?->withdrawAbsent;
    }

    /**
     * @return bool whether what followed the import left the absent products online, there being more than announced
     */
    public function withdrawalRefused(Deposit $deposit): bool
    {
        return null !== $deposit->importJobId && true === $this->lists->ofJob($deposit->importJobId)?->withdrawalRefused;
    }

    private function applyLocked(int $jobId): void
    {
        $list = $this->lists->ofJob($jobId);

        if (null === $list || $list->applied) {
            return;
        }

        DepositTableMap::clearInstancePool();
        $deposit = $this->deposits->find($list->depositId);

        if (null === $deposit || $deposit->importJobId !== $jobId || null === $deposit->supplierModelId) {
            return;
        }

        // Two imports of a supplier can both be followed at once: the second waits for the first
        if (!$this->lists->lockSupplier($deposit->supplierModelId, $this->supplierWaitSeconds)) {
            throw new SupplierBusy(\sprintf('What follows the import job %d waits for another import of the supplier', $jobId));
        }

        try {
            $this->follow($jobId, $deposit->supplierModelId);
        } finally {
            $this->lists->unlockSupplier($deposit->supplierModelId);
        }
    }

    private function follow(int $jobId, int $supplierModelId): void
    {
        $list = $this->lists->ofJob($jobId);
        $job = $this->doneRealImport($jobId);

        if (null === $list || $list->applied || null === $job || !$this->lists->holdsReferences($list->id)) {
            return;
        }

        if ($this->imports->askedAfter($job, $supplierModelId) || $this->isTooOld($job)) {
            return;
        }

        $this->withdrawals->bringBack($list->id, $supplierModelId);
        $overtaken = false;
        $refused = false;

        // A line nothing can read names no product: what the file no longer holds cannot be told
        if ($list->withdrawAbsent && 0 === $list->unreadableLines) {
            // What is left of the number the merchant agreed to, after a run that was cut
            $allowed = (int) $list->announcedAbsent - $list->withdrawnCount;
            $refused = $this->absent->count($list->id, $supplierModelId) > $allowed;

            if (!$refused) {
                $this->withdrawals->withdrawAbsent($list->id, $supplierModelId, $allowed, function () use (&$overtaken, $job, $supplierModelId): bool {
                    return $overtaken = $this->imports->askedAfter($job, $supplierModelId);
                });
            }
        }

        // Stopped on the way by a later import: the list stays as not applied, and the page says it is out of date
        if ($overtaken) {
            return;
        }

        $this->lists->markApplied($list->id, $refused);
        $this->lists->forgetReferences($list->id);
    }

    private function isTooOld(CsvImporterJob $job): bool
    {
        $finished = $job->getFinishedAt();

        return null === $finished || $finished->getTimestamp() < time() - self::FOLLOW_UP_LIFETIME_SECONDS;
    }

    private function doneRealImport(int $jobId): ?CsvImporterJob
    {
        CsvImporterJobTableMap::clearInstancePool();
        $job = $this->jobs->find($jobId);

        return null === $job || 0 !== (int) $job->getDryRun() || JobStatus::Done->value !== $job->getStatus() ? null : $job;
    }
}
