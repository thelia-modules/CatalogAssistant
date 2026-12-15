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

namespace CatalogAssistant\Tests\Integration\Analysis\Run;

use CatalogAssistant\Analysis\Run\RunAnalysis;
use CatalogAssistant\Analysis\Run\RunAnalysisHandler;
use Symfony\Component\Messenger\Envelope;
use Thelia\Test\IntegrationTestCase;

final class AnalysisRunWiringTest extends IntegrationTestCase
{
    public function testTheRunMessageIsRoutedToTheHeavyQueueByTheShopConfiguration(): void
    {
        $locator = static::getContainer()->get('messenger.senders_locator');
        $aliases = [];

        foreach ($locator->getSenders(new Envelope(new RunAnalysis(1))) as $alias => $sender) {
            $aliases[] = $alias;
        }

        self::assertSame(['async_heavy'], $aliases);
    }

    public function testTheRunMessageHasAHandlerThatTheContainerCanBuild(): void
    {
        $handlers = static::getContainer()->get('messenger.bus.default.messenger.handlers_locator');
        $found = [];

        foreach ($handlers->getHandlers(new Envelope(new RunAnalysis(1))) as $handler) {
            $found[] = $handler->getName();
        }

        self::assertSame([RunAnalysisHandler::class.'::__invoke'], $found);
    }

    public function testTheMessageIsDescribedAndReplayableForTheJobsOfTheShop(): void
    {
        $message = new RunAnalysis(42);

        self::assertSame('Deposit analysis run 42', $message->describe());
        self::assertSame(42, $message->forReplay()->runId);
    }
}
