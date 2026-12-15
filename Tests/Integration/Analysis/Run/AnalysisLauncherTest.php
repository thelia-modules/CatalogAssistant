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

use CatalogAssistant\Analysis\Run\AnalysisRefused;
use CatalogAssistant\Analysis\Run\AnalysisRunRepository;
use CatalogAssistant\Analysis\Run\RunAnalysis;
use CatalogAssistant\Model\AnalysisRunQuery;
use CatalogAssistant\Tests\Integration\Writing\RecordingBus;
use Thelia\Test\IntegrationTestCase;

final class AnalysisLauncherTest extends IntegrationTestCase
{
    use RunFixtures;

    private int $depositId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createShop();
        $this->depositId = (int) $this->storeDeposit($this->deposit($this->knownLines()), null, 'Some supplier')->getId();
    }

    public function testALaunchCreatesAQueuedRunAndSendsItsMessageToTheQueue(): void
    {
        $bus = new RecordingBus();

        $progress = $this->launcher($bus)->launch($this->depositId, 'fr_FR', 7);

        self::assertSame('queued', $progress->status);
        self::assertSame($this->depositId, $progress->depositId);
        self::assertTrue($progress->started);
        self::assertFalse($progress->stale);
        self::assertNull($progress->outcome);
        self::assertNull($progress->error);
        self::assertSame([], $progress->errorParameters);
        self::assertFalse($progress->retryLater);
        self::assertCount(1, $bus->messages);
        self::assertInstanceOf(RunAnalysis::class, $bus->messages[0]);
        self::assertSame($progress->runId, $bus->messages[0]->runId);

        $run = $this->reloaded($progress->runId);

        self::assertSame('fr_FR', $run->getLocale());
        self::assertSame(7, $run->getAdminId());
    }

    public function testAnUnknownDepositIsRefusedAndNoRunIsCreated(): void
    {
        $bus = new RecordingBus();
        $before = AnalysisRunQuery::create()->count();

        try {
            $this->launcher($bus)->launch($this->depositId + 100000, 'fr_FR', null);
            self::fail('The launch must be refused.');
        } catch (AnalysisRefused $refused) {
            self::assertSame('This deposit does not exist.', $refused->getMessage());
        }

        self::assertSame($before, AnalysisRunQuery::create()->count());
        self::assertSame([], $bus->messages);
    }

    public function testADepositWithARunThatWaitsOrWorksRefusesASecondRunUntilTheFirstEnds(): void
    {
        $launcher = $this->launcher(new RecordingBus());
        $first = $launcher->launch($this->depositId, 'fr_FR', null);
        $runs = new AnalysisRunRepository();

        $this->assertSecondRunRefused($launcher);

        $claimed = $runs->claim($first->runId);

        $this->assertSecondRunRefused($launcher);
        self::assertSame(1, AnalysisRunQuery::create()->filterByDepositId($this->depositId)->count());

        $runs->finish($claimed, ['status' => 'recognized'], null);

        $second = $launcher->launch($this->depositId, 'fr_FR', null);

        self::assertNotSame($first->runId, $second->runId);
    }

    private function assertSecondRunRefused(\CatalogAssistant\Analysis\Run\AnalysisLauncher $launcher): void
    {
        try {
            $launcher->launch($this->depositId, 'fr_FR', null);
            self::fail('A run that waits or works must refuse a second one.');
        } catch (AnalysisRefused $refused) {
            self::assertSame('An analysis of this deposit is already waiting or running.', $refused->getMessage());
        }
    }

    public function testARunThatLostItsWorkerDoesNotBlockTheDepositAndIsFailedAsLost(): void
    {
        $launcher = $this->launcher(new RecordingBus());
        $first = $launcher->launch($this->depositId, 'fr_FR', null);
        $runs = new AnalysisRunRepository();
        $runs->claim($first->runId);

        $this->ageTheBeat($first->runId, '-10 minutes');

        try {
            $launcher->launch($this->depositId, 'fr_FR', null);
            self::fail('A worker that beat ten minutes ago is alive.');
        } catch (AnalysisRefused) {
        }

        $this->ageTheBeat($first->runId, '-30 minutes');

        self::assertTrue($launcher->progress($first->runId)->stale);

        $second = $launcher->launch($this->depositId, 'fr_FR', null);
        $lost = $launcher->progress($first->runId);

        self::assertNotSame($first->runId, $second->runId);
        self::assertSame('failed', $lost->status);
        self::assertSame(AnalysisRunRepository::ABANDONED, $lost->error);
        self::assertTrue($lost->retryLater);
        self::assertFalse($lost->stale);
    }

    public function testAQueueThatRefusesTheMessageLeavesTheRunWaitingAndResumeHandsItOutAgain(): void
    {
        $launcher = $this->launcher(new RecordingBus(true));
        $progress = $launcher->launch($this->depositId, 'fr_FR', null);

        self::assertSame('queued', $progress->status);
        self::assertFalse($progress->started);

        $bus = new RecordingBus();

        self::assertTrue($this->launcher($bus)->resume($progress->runId));
        self::assertCount(1, $bus->messages);
        self::assertSame($progress->runId, $bus->messages[0]->runId);
        self::assertFalse($this->launcher(new RecordingBus(true))->resume($progress->runId), 'a refused queue is told, not thrown');
    }

    public function testAFailedRunIsStartedAgainAndADoneOrUnknownOneIsRefused(): void
    {
        $launcher = $this->launcher($bus = new RecordingBus());
        $runs = new AnalysisRunRepository();
        $runId = $launcher->launch($this->depositId, 'fr_FR', null)->runId;
        $runs->fail($runs->claim($runId), 'The AI provider does not answer right now. Try again in a few minutes.', ['count' => 3], true);

        $failed = $launcher->progress($runId);

        self::assertSame('failed', $failed->status);
        self::assertTrue($failed->retryLater);
        self::assertSame(['count' => 3], $failed->errorParameters);
        self::assertSame('The AI provider does not answer right now. Try again in a few minutes.', $failed->error);

        self::assertTrue($launcher->resume($runId));
        self::assertSame('queued', $launcher->progress($runId)->status);
        self::assertCount(2, $bus->messages);

        $claimed = $runs->claim($runId);
        $working = $launcher->progress($runId);

        self::assertSame('running', $working->status);
        self::assertNull($working->error, 'a run taken again shows no old error');
        self::assertFalse($working->retryLater);

        $runs->finish($claimed, ['status' => 'recognized'], null);

        foreach ([$runId, $runId + 100000] as $refusedId) {
            try {
                $launcher->resume($refusedId);
                self::fail('Only a run that waits or has failed can be started again.');
            } catch (AnalysisRefused) {
            }
        }
    }

    public function testAFailedRunOfADepositThatHasAnotherRunCannotBeStartedAgain(): void
    {
        $launcher = $this->launcher(new RecordingBus());
        $runs = new AnalysisRunRepository();
        $failedId = $launcher->launch($this->depositId, 'fr_FR', null)->runId;
        $runs->fail($runs->claim($failedId), 'x', [], false);
        $launcher->launch($this->depositId, 'fr_FR', null);

        $this->expectException(AnalysisRefused::class);

        $launcher->resume($failedId);
    }

    public function testTheLatestRunOfADepositIsTheNewestOneAndADepositWithoutRunHasNone(): void
    {
        $launcher = $this->launcher(new RecordingBus());
        $other = (int) $this->storeDeposit($this->deposit($this->knownLines(), 'other.csv'), null, 'Other')->getId();

        self::assertNull($launcher->latestOfDeposit($other));
        self::assertNull($launcher->progress(999999));

        $runs = new AnalysisRunRepository();
        $first = $launcher->launch($this->depositId, 'fr_FR', null)->runId;
        $runs->fail($runs->claim($first), 'x', [], false);
        $second = $launcher->launch($this->depositId, 'en_US', null)->runId;

        self::assertSame($second, $launcher->latestOfDeposit($this->depositId)->runId);
        self::assertNull($launcher->latestOfDeposit($other));
    }
}
