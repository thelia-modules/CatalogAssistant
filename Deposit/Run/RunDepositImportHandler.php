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

use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A queue may hand a preparation out twice: the runner takes it only once, so the second delivery merges nothing.
 */
#[AsMessageHandler]
final readonly class RunDepositImportHandler
{
    public function __construct(private DepositImportRunner $runner)
    {
    }

    public function __invoke(RunDepositImport $message): void
    {
        $this->runner->run($message->runId);
    }
}
