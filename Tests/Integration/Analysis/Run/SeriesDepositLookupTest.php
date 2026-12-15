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

use CatalogAssistant\Analysis\Run\AnalysisRunRepository;
use CatalogAssistant\Deposit\DepositRepository;
use CatalogAssistant\Deposit\SeriesDeposits;
use CatalogAssistant\Model\Deposit;
use Thelia\Test\IntegrationTestCase;

final class SeriesDepositLookupTest extends IntegrationTestCase
{
    use RunFixtures;

    private AnalysisRunRepository $runs;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createShop();
        $this->runs = new AnalysisRunRepository();
    }

    public function testTheDepositOfASeriesIsFoundWhenItsIdIsTheLastKeyOfTheOutcome(): void
    {
        $deposit = $this->storeDeposit($this->deposit($this->knownLines()));
        $this->finishedRun($deposit, ['status' => 'questions', 'modelId' => null, 'seriesId' => 987001]);

        self::assertSame($deposit->getId(), $this->runs->depositIdOfSeries(987001));
    }

    public function testASeriesNoRunMadeHasNoDeposit(): void
    {
        self::assertNull($this->runs->depositIdOfSeries(987002));
        self::assertNull($this->seriesDeposits()->depositOf(987002));
    }

    public function testTwoRunsOfTheSameSeriesGiveTheDepositOfTheLastOne(): void
    {
        $first = $this->storeDeposit($this->deposit($this->knownLines()));
        $second = $this->storeDeposit($this->deposit($this->knownLines()));
        $this->finishedRun($first, ['seriesId' => 987003]);
        $this->finishedRun($second, ['seriesId' => 987003]);

        self::assertSame($second->getId(), $this->runs->depositIdOfSeries(987003));
        self::assertSame($second->getId(), $this->seriesDeposits()->depositOf(987003)?->id);
    }

    public function testAnOutcomeWithoutASeriesLinksNothing(): void
    {
        $deposit = $this->storeDeposit($this->deposit($this->knownLines()));
        $this->finishedRun($deposit, ['status' => 'recognized', 'seriesId' => null]);

        self::assertNull($this->runs->depositIdOfSeries(0));
    }

    public function testTheFinishedModelIsGivenToTheDepositOfTheSeriesThatHasNone(): void
    {
        $model = $this->saveAcme();
        $deposit = $this->storeDeposit($this->deposit($this->knownLines()));
        $this->finishedRun($deposit, ['seriesId' => 987004]);

        $this->seriesDeposits()->attachFinishedModel(987004, $model->id);

        self::assertSame($model->id, $this->modelOfDeposit((int) $deposit->getId()));
    }

    public function testAFinishedModelOfAnUnknownSeriesChangesNothing(): void
    {
        $model = $this->saveAcme();
        $deposit = $this->storeDeposit($this->deposit($this->knownLines()));
        $this->finishedRun($deposit, ['seriesId' => 987006]);

        $this->seriesDeposits()->attachFinishedModel(987005, $model->id);

        self::assertNull($this->modelOfDeposit((int) $deposit->getId()));
    }

    public function testAttachingAModelKeepsTheModelOfADepositThatHasOne(): void
    {
        $kept = $this->saveAcme('Acme zz A');
        $other = $this->saveAcme('Acme zz B');
        $deposit = $this->storeDeposit($this->deposit($this->knownLines()), $kept->id);

        (new DepositRepository())->attachModel((int) $deposit->getId(), $other->id);

        self::assertSame($kept->id, $this->modelOfDeposit((int) $deposit->getId()));
    }

    public function testAttachingAModelToADepositWithoutOnePutsIt(): void
    {
        $model = $this->saveAcme();
        $deposit = $this->storeDeposit($this->deposit($this->knownLines()));

        (new DepositRepository())->attachModel((int) $deposit->getId(), $model->id);

        self::assertSame($model->id, $this->modelOfDeposit((int) $deposit->getId()));
    }

    /**
     * @param array<string, mixed> $outcome
     */
    private function finishedRun(Deposit $deposit, array $outcome): void
    {
        $run = $this->runs->create((int) $deposit->getId(), 'en_US', null);
        $owned = $this->runs->claim($run->getId());
        $this->runs->finish($owned, $outcome, null);
    }

    private function seriesDeposits(): SeriesDeposits
    {
        return new SeriesDeposits($this->runs, new DepositRepository());
    }
}
