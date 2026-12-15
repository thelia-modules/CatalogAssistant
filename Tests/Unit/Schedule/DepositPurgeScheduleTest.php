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

namespace CatalogAssistant\Tests\Unit\Schedule;

use CatalogAssistant\Schedule\DepositPurgeSchedule;
use CatalogAssistant\Schedule\PurgeScheduleDefault;
use CatalogAssistant\Tests\Integration\Schedule\DepositPurgeScheduleWiringTest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;

final class DepositPurgeScheduleTest extends TestCase
{
    private function core(): ScheduleProviderInterface
    {
        return new class implements ScheduleProviderInterface {
            public function getSchedule(): Schedule
            {
                return (new Schedule())->add(RecurringMessage::cron('30 3 * * *', new RunCommandMessage('maintenance:purge')));
            }
        };
    }

    /**
     * @return iterable<string, array{string, ?string}> the value of the variable, and the expression the purge runs on
     */
    public static function expressions(): iterable
    {
        yield 'an expression of the shop' => ['0 5 * * 1', '0 5 * * 1'];
        yield 'an expression with spaces around' => ["  */10 * * * * \n", '*/10 * * * *'];
        yield 'an empty expression leaves the task out' => ['', null];
        yield 'blanks leave the task out' => ['   ', null];
    }

    #[DataProvider('expressions')]
    public function testTheExpressionOfTheEnvironmentDecidesWhenThePurgeRunsOrWhetherItDoes(string $value, ?string $expected): void
    {
        $tasks = DepositPurgeScheduleWiringTest::tasksOf((new DepositPurgeSchedule($this->core(), $value))->getSchedule());

        self::assertSame($expected, $tasks[DepositPurgeSchedule::COMMAND] ?? null);
        self::assertSame('30 3 * * *', $tasks['maintenance:purge'], 'the task of the core is kept');
    }

    public function testTheDefaultIsDeclaredOnlyWhenTheShopDeclaresNone(): void
    {
        $container = new ContainerBuilder();
        (new PurgeScheduleDefault())->process($container);

        self::assertSame('45 3 * * *', $container->getParameterBag()->all()['env(CATALOG_ASSISTANT_SCHEDULE_PURGE)']);

        $container = new ContainerBuilder();
        $container->setParameter('env(CATALOG_ASSISTANT_SCHEDULE_PURGE)', '');
        (new PurgeScheduleDefault())->process($container);

        self::assertSame('', $container->getParameterBag()->all()['env(CATALOG_ASSISTANT_SCHEDULE_PURGE)'], 'a shop that declares it empty keeps it empty');
    }
}
