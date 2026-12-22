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

use Symfony\Component\Messenger\Attribute\AsMessage;
use Thelia\Messenger\Message\DescribedJob;
use Thelia\Messenger\Message\ReplayableJob;

/**
 * Prepares one row of catalog_assistant_import_run: merges the files of its deposit and starts the job of CsvImporter.
 * Only the id travels. Heavy queue, like an import.
 */
#[AsMessage('async_heavy')]
final readonly class RunDepositImport implements DescribedJob, ReplayableJob
{
    public function __construct(public int $runId)
    {
    }

    public function describe(): string
    {
        return \sprintf('Deposit preparation run %d', $this->runId);
    }

    public function forReplay(): static
    {
        return new static($this->runId);
    }
}
