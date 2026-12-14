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

namespace CatalogAssistant\Writing;

use Symfony\Component\Messenger\Attribute\AsMessage;
use Thelia\Messenger\Message\DescribedJob;
use Thelia\Messenger\Message\ReplayableJob;

/**
 * Runs the writing of one row of catalog_assistant_writing_run. Only the id travels: what to write is read from the
 * rows when the run starts, so a run that waited sees the sheets as they are then. Heavy queue, like an import.
 */
#[AsMessage('async_heavy')]
final readonly class RunWriting implements DescribedJob, ReplayableJob
{
    public function __construct(public int $runId)
    {
    }

    public function describe(): string
    {
        return \sprintf('Product texts writing run %d', $this->runId);
    }

    public function forReplay(): static
    {
        return new static($this->runId);
    }
}
