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

namespace CatalogAssistant\Schedule;

use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Thelia\Scheduler\TheliaSchedule;

/**
 * Adds the purge of the old deposits to the schedule of the shop, the way the tasks of the core are added: the cron
 * expression comes from the environment (CATALOG_ASSISTANT_SCHEDULE_PURGE, every day at 03:45 when it is not set, see PurgeScheduleDefault) and
 * an empty one leaves the task out. A task declared with an attribute would have no way to be left out.
 */
#[AsDecorator(decorates: TheliaSchedule::class)]
final readonly class DepositPurgeSchedule implements ScheduleProviderInterface
{
    public const COMMAND = 'catalog-assistant:purge-deposits';

    public function __construct(
        #[AutowireDecorated]
        private ScheduleProviderInterface $inner,
        #[Autowire(env: 'CATALOG_ASSISTANT_SCHEDULE_PURGE')]
        private string $expression,
    ) {
    }

    public function getSchedule(): Schedule
    {
        $schedule = $this->inner->getSchedule();

        if ('' !== trim($this->expression)) {
            $schedule->add(RecurringMessage::cron(trim($this->expression), new RunCommandMessage(self::COMMAND)));
        }

        return $schedule;
    }
}
