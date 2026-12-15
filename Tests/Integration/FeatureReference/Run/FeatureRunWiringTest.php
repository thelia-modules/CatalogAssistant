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

namespace CatalogAssistant\Tests\Integration\FeatureReference\Run;

use CatalogAssistant\FeatureReference\Run\PrepareFeatures;
use CatalogAssistant\FeatureReference\Run\PrepareFeaturesHandler;
use Symfony\Component\Messenger\Envelope;
use Thelia\Test\IntegrationTestCase;

final class FeatureRunWiringTest extends IntegrationTestCase
{
    public function testThePreparationIsRoutedToTheHeavyQueueByTheShopConfiguration(): void
    {
        $locator = static::getContainer()->get('messenger.senders_locator');
        $aliases = [];

        foreach ($locator->getSenders(new Envelope(new PrepareFeatures(1))) as $alias => $sender) {
            $aliases[] = $alias;
        }

        self::assertSame(['async_heavy'], $aliases);
    }

    public function testThePreparationHasAHandlerThatTheContainerCanBuild(): void
    {
        $handlers = static::getContainer()->get('messenger.bus.default.messenger.handlers_locator');
        $found = [];

        foreach ($handlers->getHandlers(new Envelope(new PrepareFeatures(1))) as $handler) {
            $found[] = $handler->getName();
        }

        self::assertSame([PrepareFeaturesHandler::class.'::__invoke'], $found);
        self::assertInstanceOf(PrepareFeaturesHandler::class, static::getContainer()->get(PrepareFeaturesHandler::class));
    }

    public function testTheMessageIsDescribedAndReplayableForTheJobsOfTheShop(): void
    {
        $message = new PrepareFeatures(42);

        self::assertSame('Feature reference preparation run 42', $message->describe());
        self::assertSame(42, $message->forReplay()->runId);
    }
}
