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

namespace CatalogAssistant\Tests\Integration\Deposit;

use CatalogAssistant\Deposit\Run\RunDepositImport;
use CatalogAssistant\Deposit\Run\RunDepositImportHandler;
use Symfony\Component\Messenger\Envelope;
use Thelia\Test\IntegrationTestCase;

final class DepositImportRunWiringTest extends IntegrationTestCase
{
    public function testTheMessageIsRoutedToTheHeavyQueueByTheShopConfiguration(): void
    {
        $aliases = [];

        foreach (static::getContainer()->get('messenger.senders_locator')->getSenders(new Envelope(new RunDepositImport(1))) as $alias => $sender) {
            $aliases[] = $alias;
        }

        self::assertSame(['async_heavy'], $aliases);
    }

    public function testTheMessageHasAHandlerThatTheContainerCanBuild(): void
    {
        $found = [];

        foreach (static::getContainer()->get('messenger.bus.default.messenger.handlers_locator')->getHandlers(new Envelope(new RunDepositImport(1))) as $handler) {
            $found[] = $handler->getName();
        }

        self::assertSame([RunDepositImportHandler::class.'::__invoke'], $found);
    }

    public function testTheMessageIsDescribedAndReplayableForTheJobsOfTheShop(): void
    {
        $message = new RunDepositImport(42);

        self::assertSame('Deposit preparation run 42', $message->describe());
        self::assertSame(42, $message->forReplay()->runId);
    }
}
