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

use Symfony\Component\Messenger\Attribute\AsMessage;
use Thelia\Messenger\Message\DescribedJob;
use Thelia\Messenger\Message\ReplayableJob;

/**
 * Runs the analysis of one row of catalog_assistant_analysis_run. Only the id travels: the deposit and the language are
 * read from the row when the run starts. Heavy queue, like an import.
 */
#[AsMessage('async_heavy')]
final readonly class RunAnalysis implements DescribedJob, ReplayableJob
{
    public function __construct(public int $runId)
    {
    }

    public function describe(): string
    {
        return \sprintf('Deposit analysis run %d', $this->runId);
    }

    public function forReplay(): static
    {
        return new static($this->runId);
    }
}
