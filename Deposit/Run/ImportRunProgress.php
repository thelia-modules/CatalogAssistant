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

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Where the preparation of a simulation or of an import stands. The error, when there is one, is an English text of a
 * translation catalog.
 */
#[Exclude]
final readonly class ImportRunProgress
{
    /**
     * @param bool                  $dryRun          a simulation, else an import
     * @param string                $status          one of queued, running, done, failed
     * @param bool                  $jobStarted      the job of CsvImporter was handed over; false when it waits without a worker
     * @param array<string, string> $errorParameters values of the placeholders of the error
     * @param bool                  $stale           the preparation says it runs and has not beaten for too long: its worker is lost
     * @param bool                  $started         the preparation was handed to the queue
     */
    public function __construct(
        public int $runId,
        public int $depositId,
        public bool $dryRun,
        public string $status,
        public bool $jobStarted,
        public ?string $error,
        public ?string $errorDomain,
        public array $errorParameters,
        public bool $stale,
        public ?\DateTimeImmutable $createdAt,
        public bool $started = true,
    ) {
    }

    /**
     * A worker has, or will have, to do something with it.
     */
    public function isLiving(): bool
    {
        return ImportRunStatus::Queued->value === $this->status || (ImportRunStatus::Running->value === $this->status && !$this->stale);
    }

    public function notStarted(): self
    {
        return new self($this->runId, $this->depositId, $this->dryRun, $this->status, $this->jobStarted, $this->error, $this->errorDomain, $this->errorParameters, $this->stale, $this->createdAt, false);
    }
}
