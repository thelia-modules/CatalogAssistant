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

use CatalogAssistant\Analysis\Run\AnalysisRunRepository;
use CatalogAssistant\CatalogAssistant;
use CatalogAssistant\Command\PurgeDepositsCommand;
use CatalogAssistant\Deposit\Deposit;
use CatalogAssistant\Deposit\DepositPurger;
use CatalogAssistant\Deposit\DepositRepository;
use CatalogAssistant\Deposit\DepositRetention;
use CatalogAssistant\FeatureReference\Run\FeatureRunRepository;
use CatalogAssistant\Model\AnalysisRunQuery;
use CatalogAssistant\Model\DepositQuery;
use CatalogAssistant\Model\FeatureRunQuery;
use CatalogAssistant\Model\Map\AnalysisRunTableMap;
use CatalogAssistant\Model\Map\FeatureRunTableMap;
use CsvImporter\Job\JobStatus;
use CsvImporter\Model\CsvImporterJob;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Tester\CommandTester;
use Thelia\Model\ModuleConfigQuery;

final class DepositPurgerTest extends DepositTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        ModuleConfigQuery::resetConfigCache();
    }

    protected function tearDown(): void
    {
        ModuleConfigQuery::resetConfigCache();
        parent::tearDown();
    }

    private function purger(): DepositPurger
    {
        return new DepositPurger(new DepositRepository(), $this->store(), new DepositRetention());
    }

    private function deposit(int $ageInDays): Deposit
    {
        $deposit = $this->store()->store([$this->upload('a.csv', "Ref\nA1\n")], null, 'Acme '.bin2hex(random_bytes(3)), null);

        DepositQuery::create()->filterById($deposit->id)->update(['CreatedAt' => (new \DateTimeImmutable())->modify("-$ageInDays days")->format('Y-m-d H:i:s')]);

        return $deposit;
    }

    private function exists(Deposit $deposit): bool
    {
        return null !== (new DepositRepository())->find($deposit->id);
    }

    private function filesExist(Deposit $deposit): bool
    {
        return is_file($deposit->files[0]->path) || is_dir(\dirname($deposit->files[0]->path));
    }

    public function testADepositOfEightDaysIsRemovedWithItsFilesAndOneOfSixDaysIsKeptByDefault(): void
    {
        $old = $this->deposit(8);
        $recent = $this->deposit(6);
        $fresh = $this->deposit(0);

        self::assertSame(1, $this->purger()->purge());

        self::assertFalse($this->exists($old));
        self::assertFalse($this->filesExist($old), 'the file and the folder go with the row');
        self::assertTrue($this->exists($recent));
        self::assertTrue($this->filesExist($recent));
        self::assertTrue($this->exists($fresh));
        self::assertSame(0, $this->purger()->purge(), 'a second run finds nothing more');
    }

    public function testTheRetentionIsTheSettingOfTheModule(): void
    {
        CatalogAssistant::setConfigValue('deposit_retention_days', '30');
        $eightDays = $this->deposit(8);
        $thirtyOneDays = $this->deposit(31);

        self::assertSame(1, $this->purger()->purge());
        self::assertTrue($this->exists($eightDays));
        self::assertFalse($this->exists($thirtyOneDays));

        CatalogAssistant::setConfigValue('deposit_retention_days', '1');
        self::assertSame(1, $this->purger()->purge());
        self::assertFalse($this->exists($eightDays));
    }

    public function testAZeroRetentionKeepsEveryDeposit(): void
    {
        CatalogAssistant::setConfigValue('deposit_retention_days', '0');
        $ancient = $this->deposit(400);

        self::assertSame(0, (new DepositRetention())->days(), 'the zero of the setting is a value, not a missing setting');
        self::assertSame(0, $this->purger()->purge());
        self::assertTrue($this->exists($ancient));
        self::assertTrue($this->filesExist($ancient));
    }

    public function testASettingThatIsNotADayCountFallsBackToSevenDays(): void
    {
        foreach (['', 'abc', '-3', '1.5', '99999'] as $value) {
            CatalogAssistant::setConfigValue('deposit_retention_days', $value);
            ModuleConfigQuery::resetConfigCache();

            self::assertSame(7, (new DepositRetention())->days(), $value);
        }
    }

    public function testTheMomentOfThePurgeCanBeGiven(): void
    {
        $fresh = $this->deposit(0);

        self::assertSame(0, $this->purger()->purge());
        self::assertSame(1, $this->purger()->purge(new \DateTimeImmutable('+8 days')));
        self::assertFalse($this->exists($fresh));
    }

    public function testTheCommandPurgesAndIsInTheDailyScheduleOfTheShop(): void
    {
        $old = $this->deposit(9);
        $tester = new CommandTester(new PurgeDepositsCommand($this->purger()));

        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('1 deposits removed.', $tester->getDisplay());
        self::assertFalse($this->exists($old));

        $class = new \ReflectionClass(PurgeDepositsCommand::class);
        self::assertSame('catalog-assistant:purge-deposits', $class->getAttributes(AsCommand::class)[0]->newInstance()->name);
    }

    /**
     * @return list<string> the state of the deposits, to tell what a purge left
     */
    private function leftAfterPurge(Deposit ...$deposits): array
    {
        $this->purger()->purge();

        return array_map(fn (Deposit $deposit): string => $this->exists($deposit) ? 'kept' : 'removed', $deposits);
    }

    private function importJob(Deposit $deposit, JobStatus $status): void
    {
        $job = (new CsvImporterJob())->setStatus($status->value)->setMode('create_update')->setSourceName('work.csv')->setSourcePath('/tmp/none');
        $job->save();
        (new DepositRepository())->recordImport($deposit->id, (int) $job->getId());
    }

    private function ageTheBeat(string $table, int $depositId, string $age): void
    {
        if ('analysis' === $table) {
            AnalysisRunQuery::create()->filterByDepositId($depositId)->update(['HeartbeatAt' => (new \DateTimeImmutable($age))->format('Y-m-d H:i:s')]);
            AnalysisRunTableMap::clearInstancePool();

            return;
        }

        FeatureRunQuery::create()->filterByDepositId($depositId)->update(['HeartbeatAt' => (new \DateTimeImmutable($age))->format('Y-m-d H:i:s')]);
        FeatureRunTableMap::clearInstancePool();
    }

    public function testADepositWithAnAnalysisThatWaitsOrWorksIsKeptWhateverItsAge(): void
    {
        $waiting = $this->deposit(30);
        $working = $this->deposit(30);
        $lost = $this->deposit(30);
        $finished = $this->deposit(30);
        $runs = new AnalysisRunRepository();

        $runs->create($waiting->id, 'en_US', null);
        $run = $runs->create($working->id, 'en_US', null);
        $runs->claim($run->getId());
        $run = $runs->create($lost->id, 'en_US', null);
        $runs->claim($run->getId());
        $this->ageTheBeat('analysis', $lost->id, '-2 hours');
        $run = $runs->create($finished->id, 'en_US', null);
        $runs->fail($runs->claim($run->getId()), 'Nope', [], false);

        self::assertSame(['kept', 'kept', 'removed', 'removed'], $this->leftAfterPurge($waiting, $working, $lost, $finished), 'a run that waits or works holds its deposit; a run that lost its worker or ended does not');
    }

    public function testADepositWithAFeaturePreparationThatWaitsOrWorksIsKept(): void
    {
        $model = $this->savedModel();
        $waiting = $this->store()->store([$this->upload('a.csv', "Ref\nA1\n")], $model->id, null, null);
        DepositQuery::create()->filterById($waiting->id)->update(['CreatedAt' => (new \DateTimeImmutable('-30 days'))->format('Y-m-d H:i:s')]);
        $other = $this->deposit(30);
        $runs = new FeatureRunRepository();

        $runs->create($model->id, $waiting->id, [], null);

        self::assertSame(['kept', 'removed'], $this->leftAfterPurge($waiting, $other));

        $run = FeatureRunQuery::create()->findOne();
        $runs->claim($run->getId());
        $this->ageTheBeat('feature', $waiting->id, '-2 hours');

        self::assertSame(['removed'], $this->leftAfterPurge($waiting), 'a preparation that lost its worker holds nothing');
    }

    public function testADepositWhoseImportWaitsOrRunsIsKeptAndOneWhoseImportIsOverIsRemoved(): void
    {
        $queued = $this->deposit(30);
        $running = $this->deposit(30);
        $done = $this->deposit(30);
        $failed = $this->deposit(30);
        $this->importJob($queued, JobStatus::Queued);
        $this->importJob($running, JobStatus::Running);
        $this->importJob($done, JobStatus::Done);
        $this->importJob($failed, JobStatus::Failed);

        self::assertSame(['kept', 'kept', 'removed', 'removed'], $this->leftAfterPurge($queued, $running, $done, $failed));
    }

    public function testADepositAnImportJustClaimedIsKeptAndAnOldClaimIsNot(): void
    {
        $fresh = $this->deposit(30);
        $old = $this->deposit(30);
        $repository = new DepositRepository();

        self::assertTrue($repository->claimImport($fresh->id, null));
        self::assertTrue($repository->claimImport($old->id, null));
        DepositQuery::create()->filterById($old->id)->update(['UpdatedAt' => (new \DateTimeImmutable('-1 hour'))->format('Y-m-d H:i:s')]);

        self::assertSame(['kept', 'removed'], $this->leftAfterPurge($fresh, $old), 'a claim that never recorded its job is given back after ten minutes');
    }
}
