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

namespace CatalogAssistant\Tests\Integration\Writing;

use CatalogAssistant\Writing\RunWriting;
use CatalogAssistant\Writing\RunWritingHandler;
use CatalogAssistant\Writing\SheetAuthor;
use CatalogAssistant\Writing\SheetTranslator;
use Symfony\Component\Messenger\Envelope;
use Thelia\Domain\Ai\AiAudience;
use Thelia\Domain\Ai\AiCapability;
use Thelia\Domain\Ai\AiTier;
use Thelia\Domain\Ai\AiTransparency;
use Thelia\Domain\Ai\AiUsageRegistryInterface;
use Thelia\Test\IntegrationTestCase;

final class WritingWiringTest extends IntegrationTestCase
{
    public function testTheRunMessageIsRoutedToTheHeavyQueueByTheShopConfiguration(): void
    {
        $locator = static::getContainer()->get('messenger.senders_locator');

        $aliases = [];

        foreach ($locator->getSenders(new Envelope(new RunWriting(1))) as $alias => $sender) {
            $aliases[] = $alias;
        }

        self::assertSame(['async_heavy'], $aliases);
    }

    public function testAMessageOfNoRouteWouldNotBeSentToTheHeavyQueue(): void
    {
        $locator = static::getContainer()->get('messenger.senders_locator');

        $aliases = [];

        foreach ($locator->getSenders(new Envelope(new \stdClass())) as $alias => $sender) {
            $aliases[] = $alias;
        }

        self::assertNotContains('async_heavy', $aliases);
    }

    public function testTheRunMessageHasAHandlerThatTheContainerCanBuild(): void
    {
        $handlers = static::getContainer()->get('messenger.bus.default.messenger.handlers_locator');
        $found = [];

        foreach ($handlers->getHandlers(new Envelope(new RunWriting(1))) as $handler) {
            $found[] = $handler->getName();
        }

        self::assertSame([RunWritingHandler::class.'::__invoke'], $found);
    }

    public function testTheWritingUsageIsDeclaredForTheAdministrationInTheStandardTier(): void
    {
        $usage = static::getContainer()->get(AiUsageRegistryInterface::class)->get(SheetAuthor::USAGE);

        self::assertSame('catalogassistant.product_writing', $usage->id);
        self::assertSame(AiAudience::Admin, $usage->audience);
        self::assertSame(AiTier::Standard, $usage->tier);
        self::assertSame([AiCapability::StructuredOutput], $usage->capabilities);
        self::assertSame(AiTransparency::Generative, $usage->transparency);
    }

    public function testTheTranslationUsageIsDeclaredForTheAdministrationInTheFastTier(): void
    {
        $usage = static::getContainer()->get(AiUsageRegistryInterface::class)->get(SheetTranslator::USAGE);

        self::assertSame('catalogassistant.product_translation', $usage->id);
        self::assertSame(AiAudience::Admin, $usage->audience);
        self::assertSame(AiTier::Fast, $usage->tier);
        self::assertSame([AiCapability::StructuredOutput], $usage->capabilities);
        self::assertSame(AiTransparency::Generative, $usage->transparency);
    }
}
