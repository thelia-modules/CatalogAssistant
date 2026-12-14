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

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Thelia\Tools\URL;

/**
 * A queue may hand a run out twice: the runner takes a run only once, so the second delivery writes nothing.
 */
#[AsMessageHandler]
final readonly class RunWritingHandler
{
    public function __construct(
        private WritingRunner $runner,
        #[Autowire(service: 'thelia.url.manager')] private URL $urlManagerThatTheRewritingReadsThroughItsInstance,
    ) {
    }

    public function __invoke(RunWriting $message): void
    {
        $this->runner->run($message->runId);
    }
}
