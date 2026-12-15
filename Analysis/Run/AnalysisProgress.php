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

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Where an analysis stands. The error, when there is one, is an English text of the translation catalog of the module.
 */
#[Exclude]
final readonly class AnalysisProgress
{
    /**
     * @param string               $status          one of queued, running, done, failed
     * @param array<string, mixed> $outcome         what the analysis gave once it is done (see AnalysisOutcomeSerializer)
     * @param array<string, mixed> $errorParameters values of the placeholders of the error
     * @param bool                 $started         the run was handed to the queue (a run read later is started once a worker took it)
     * @param bool                 $stale           the run says it runs and has not beaten for too long: its worker is lost
     */
    public function __construct(
        public int $runId,
        public int $depositId,
        public string $status,
        public ?array $outcome,
        public ?string $error,
        public array $errorParameters,
        public bool $retryLater,
        public bool $started,
        public bool $stale,
    ) {
    }

    public function withStarted(bool $started): self
    {
        return new self($this->runId, $this->depositId, $this->status, $this->outcome, $this->error, $this->errorParameters, $this->retryLater, $started, $this->stale);
    }
}
