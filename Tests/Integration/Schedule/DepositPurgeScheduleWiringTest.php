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

namespace CatalogAssistant\Tests\Integration\Schedule;

use CatalogAssistant\Schedule\DepositPurgeSchedule;
use CatalogAssistant\Schedule\PurgeScheduleDefault;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Scheduler\Generator\MessageContext;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Thelia\Scheduler\TheliaSchedule;
use Thelia\Test\IntegrationTestCase;

/**
 * The purge is in the schedule of the shop as the container builds it, not only in the class that adds it, and the
 * expression it runs on is the default one while the environment does not set it.
 */
final class DepositPurgeScheduleWiringTest extends IntegrationTestCase
{
    /**
     * @return array<string, string> the cron expression of each command of the schedule
     */
    public static function tasksOf(Schedule $schedule): array
    {
        $tasks = [];
        $now = new \DateTimeImmutable();

        foreach ($schedule->getRecurringMessages() as $recurring) {
            $trigger = $recurring->getTrigger();

            foreach ($recurring->getMessages(new MessageContext('thelia', $recurring->getId(), $trigger, $now)) as $message) {
                if ($message instanceof RunCommandMessage) {
                    $tasks[$message->input] = (string) $trigger;
                }
            }
        }

        return $tasks;
    }

    public function testTheScheduleOfTheShopHoldsThePurgeOnItsDefaultExpression(): void
    {
        $schedule = static::getContainer()->get(TheliaSchedule::class);

        self::assertInstanceOf(DepositPurgeSchedule::class, $schedule, 'the schedule of the shop is the one the module decorates');
        self::assertInstanceOf(ScheduleProviderInterface::class, $schedule);

        $tasks = self::tasksOf($schedule->getSchedule());

        self::assertSame(PurgeScheduleDefault::DEFAULT_EXPRESSION, $tasks[DepositPurgeSchedule::COMMAND] ?? null);
        self::assertArrayHasKey('maintenance:purge', $tasks, 'the tasks of the core are still there');
    }

    public function testTheEnvironmentVariableHasADefaultTheEnvironmentDoesNotNeedToSet(): void
    {
        self::assertSame('45 3 * * *', static::getContainer()->getParameter('env(CATALOG_ASSISTANT_SCHEDULE_PURGE)'));
    }
}
