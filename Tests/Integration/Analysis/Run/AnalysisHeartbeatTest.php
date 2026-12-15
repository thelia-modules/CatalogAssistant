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

use CatalogAssistant\Ai\CallObserver;
use CatalogAssistant\Analysis\DepositInput;
use CatalogAssistant\Analysis\Run\AnalysisOutcomeSerializer;
use CatalogAssistant\Analysis\Run\AnalysisRunner;
use CatalogAssistant\Analysis\Run\AnalysisRunRepository;
use CatalogAssistant\Deposit\DepositRepository;
use CatalogAssistant\Model\AnalysisRunQuery;
use CatalogAssistant\Tests\Ai\ScriptedGateway;
use CatalogAssistant\Tests\Integration\Writing\RecordingBus;
use CatalogAssistant\Tests\Unit\Analysis\FileAnalyzerTest;
use Thelia\Test\IntegrationTestCase;

/**
 * An analysis of several calls beats between its calls: a call that lasts as long as a provider can take must not leave
 * the run to be taken for lost, and started twice, while it works.
 */
final class AnalysisHeartbeatTest extends IntegrationTestCase
{
    use RunFixtures;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createShop();
    }

    /**
     * @return array{0: int, 1: ScriptedGateway} the run of an unknown supplier, and the two answers its analysis asks for
     */
    private function unknownSupplier(): array
    {
        $path = $this->writeFile('tarif.csv', "Référence;Désignation;Famille;Taille;Prix achat;Marque\nHJ-1-S;Casque jet ABS 1;CASQUES JET;S;40,50;ACME\nHJ-1-M;Casque jet ABS 1;CASQUES JET;M;41,50;ACME\nHJ-2-M;Casque jet ABS 2;CASQUES JET;M;42,50;ACME\n");
        $deposit = $this->storeDeposit([new DepositInput($path, 'tarif.csv')], null, 'Tarif supplier');
        $gateway = new ScriptedGateway([
            ScriptedGateway::structured(FileAnalyzerTest::answer(), '0.020000'),
            self::matchesAnswer([['id' => 1, 'target' => 'Casques zz > Jet zz', 'alternatives' => [], 'certainty' => 0.9, 'reason' => 'Helmets']]),
        ]);

        return [$this->launcher(new RecordingBus())->launch((int) $deposit->getId(), 'fr_FR', null)->runId, $gateway];
    }

    public function testTheRunBeatsBeforeEachCallOfTheAnalysis(): void
    {
        [$runId, $inner] = $this->unknownSupplier();
        $ages = [];
        $gateway = $this->hooked($inner, function () use ($runId, &$ages): void {
            $run = $this->reloaded($runId);
            $ages[] = time() - (int) $run->getHeartbeatAt('U');
            $this->ageTheBeat($runId, '-20 minutes');
        });

        $this->runner($gateway)->run($runId);

        self::assertCount(2, $ages, 'the analysis makes two calls');
        self::assertLessThan(30, $ages[0], 'the beat is fresh when the first call starts');
        self::assertLessThan(30, $ages[1], 'the first call lasted twenty minutes: the beat was renewed before the second');
        self::assertSame('done', $this->progressOfRun($runId)->status);
    }

    public function testARunThatBeatsIsNeverTakenForLostBetweenItsCalls(): void
    {
        [$runId, $inner] = $this->unknownSupplier();
        $staleBetweenCalls = [];
        $gateway = $this->hooked($inner, function () use ($runId, &$staleBetweenCalls): void {
            $staleBetweenCalls[] = $this->progressOfRun($runId)->stale;
            $this->ageTheBeat($runId, '-20 minutes');
        });

        $this->runner($gateway)->run($runId);

        self::assertSame([false, false], $staleBetweenCalls);
    }

    public function testAWorkerThatLostItsRunMakesNoCallMore(): void
    {
        [$runId, $inner] = $this->unknownSupplier();
        $gateway = $this->hooked($inner, static function () use ($runId): void {
            AnalysisRunQuery::create()->filterById($runId)->update(['OwnerToken' => 'another-worker']);
        });

        $this->runner($gateway)->run($runId);

        self::assertCount(1, $inner->requests, 'the second call is not paid for a run that now belongs to another worker');
        self::assertSame('running', $this->progressOfRun($runId)->status, 'the worker that lost the run writes nothing about it');
    }

    public function testTheObserverIsDisarmedWhenTheAnalysisEnds(): void
    {
        [$runId, $inner] = $this->unknownSupplier();
        $observer = new CallObserver();
        $runner = new AnalysisRunner(new AnalysisRunRepository(), new DepositRepository(), $this->analyzerOn($inner, $observer), new AnalysisOutcomeSerializer(), $observer);

        $runner->run($runId);

        AnalysisRunQuery::create()->filterById($runId)->update(['OwnerToken' => null]);
        $observer->beforeAttempt();

        self::assertTrue(true, 'an observer still armed would have beaten a run it no longer owns and thrown');
    }

    private function progressOfRun(int $runId): \CatalogAssistant\Analysis\Run\AnalysisProgress
    {
        return (new AnalysisRunRepository())->progress($runId) ?? throw new \LogicException('The run exists');
    }
}
