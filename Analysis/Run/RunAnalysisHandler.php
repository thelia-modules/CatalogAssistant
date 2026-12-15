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

use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A queue may hand a run out twice: the runner takes a run only once, so the second delivery analyses nothing.
 */
#[AsMessageHandler]
final readonly class RunAnalysisHandler
{
    public function __construct(private AnalysisRunner $runner)
    {
    }

    public function __invoke(RunAnalysis $message): void
    {
        $this->runner->run($message->runId);
    }
}
