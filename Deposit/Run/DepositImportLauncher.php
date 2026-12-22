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

namespace CatalogAssistant\Deposit\Run;

use CatalogAssistant\Deposit\Deposit;
use CatalogAssistant\Deposit\DepositImport;
use CatalogAssistant\Deposit\DepositRefused;
use CatalogAssistant\Deposit\DepositRepository;
use CatalogAssistant\Supplier\InvalidSupplierModel;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The entry of the simulation and of the import of a deposit: checks what can be checked without reading a file, takes
 * the deposit, queues the preparation and answers. The merge is made by the worker.
 */
final readonly class DepositImportLauncher
{
    public const ALREADY_STARTED = 'The import of this deposit has already started';
    public const NOT_WAITING = 'Only a preparation that waits can be handed out again';
    public const NOT_CANCELLABLE = 'Only a preparation that waits can be cancelled';

    public function __construct(
        private DepositRepository $deposits,
        private ImportRunRepository $runs,
        private DepositImport $imports,
        private MessageBusInterface $bus,
    ) {
    }

    /**
     * @throws DepositRefused
     * @throws InvalidSupplierModel when the deposit has no supplier model
     */
    public function simulate(int $depositId, ?int $adminId): ImportRunProgress
    {
        return $this->queue($this->deposits->underLock($depositId, function (Deposit $held) use ($adminId): int {
            $held = $this->takeOverLost($held);
            $this->imports->assertCanSimulate($held);
            $this->deposits->holdFiles($held->id);

            return $this->runs->create($held->id, true, $adminId, null)->getId();
        }));
    }

    /**
     * The claim of the deposit is the reservation of the import: of two requests, one takes it.
     *
     * @param int|null $announcedAbsent the number of absent products the merchant was shown, asked for with $withdrawAbsent
     *
     * @throws DepositRefused
     * @throws InvalidSupplierModel
     */
    public function import(int $depositId, ?int $adminId, bool $withdrawAbsent = false, ?int $announcedAbsent = null): ImportRunProgress
    {
        return $this->queue($this->deposits->underLock($depositId, function (Deposit $held) use ($adminId, $withdrawAbsent, $announcedAbsent): int {
            $held = $this->takeOverLost($held);

            if (false === $this->runs->living($held->id)?->dryRun) {
                throw new DepositRefused(self::ALREADY_STARTED);
            }

            $this->imports->assertCanImport($held);

            if ($withdrawAbsent) {
                $this->imports->assertNoMoreAbsentThanAnnounced($held, $announcedAbsent);
            }

            $this->deposits->holdFiles($held->id);

            if (!$this->deposits->claimImport($held->id, $held->importJobId, $held->importStarting ? $held->updatedAt : null)) {
                throw new DepositRefused(self::ALREADY_STARTED);
            }

            return $this->runs->create($held->id, false, $adminId, $held->importJobId, $withdrawAbsent, $withdrawAbsent ? $announcedAbsent : null)->getId();
        }));
    }

    /**
     * Hands out again a preparation that waits: its message was lost, or no worker was there to take it.
     *
     * @throws DepositRefused
     */
    public function resume(int $runId): ImportRunProgress
    {
        if (ImportRunStatus::Queued->value !== $this->runs->progress($runId)?->status) {
            throw new DepositRefused(self::NOT_WAITING);
        }

        return $this->queue($runId);
    }

    /**
     * Gives up a preparation that waits, and gives back what it held: its message may be lost, and the deposit would
     * stay busy for ever.
     *
     * @throws DepositRefused
     */
    public function cancel(int $runId): void
    {
        $run = $this->runs->find($runId) ?? throw new DepositRefused(self::NOT_CANCELLABLE);

        $this->deposits->underLock($run->getDepositId(), function (Deposit $held) use ($run): void {
            if (!$this->runs->cancel($run->getId())) {
                throw new DepositRefused(self::NOT_CANCELLABLE);
            }

            if (!$run->getDryRun()) {
                $this->deposits->releaseImport($held->id, $run->getPreviousImportJobId());
            }

            $this->deposits->releaseFiles($held->id);
        });
    }

    public function latestOfDeposit(int $depositId): ?ImportRunProgress
    {
        return $this->runs->latestOfDeposit($depositId);
    }

    /**
     * A queue that refuses the preparation leaves it waiting: resume() hands it out again. In a shop without a queue the
     * preparation is made here, and its own status says how it ended.
     */
    private function queue(int $runId): ImportRunProgress
    {
        $dispatched = true;

        try {
            $this->bus->dispatch(new RunDepositImport($runId));
        } catch (\Throwable) {
            $dispatched = false;
        }

        $progress = $this->runs->progress($runId) ?? throw new DepositRefused('The deposit does not exist or was removed');

        return $dispatched ? $progress : $progress->notStarted();
    }

    /**
     * Gives back what the preparations of a lost worker held, before the deposit is asked again.
     */
    private function takeOverLost(Deposit $held): Deposit
    {
        $lost = $this->runs->abandonLost($held->id);

        foreach ($lost as $run) {
            if (!$run->getDryRun()) {
                $this->deposits->releaseImport($held->id, $run->getPreviousImportJobId());
            }

            $this->deposits->releaseFiles($held->id);
        }

        return [] === $lost ? $held : ($this->deposits->find($held->id) ?? $held);
    }
}
