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

use CatalogAssistant\Analysis\Proposal;
use CatalogAssistant\Analysis\ProposalKind;
use CatalogAssistant\Analysis\Run\AnalysisRefused;
use CatalogAssistant\Analysis\Run\AnalysisRunRepository;
use CatalogAssistant\Analysis\SeriesRepository;
use CatalogAssistant\Deposit\Deposit;
use CatalogAssistant\Deposit\DepositRefused;
use CatalogAssistant\Deposit\DepositRepository;
use CatalogAssistant\Deposit\Run\DepositImportRunner;
use CatalogAssistant\Deposit\Run\ImportRunRepository;
use CatalogAssistant\Deposit\Run\RunDepositImport;
use CatalogAssistant\Merge\ReaderFactoryWorkSourceOpener;
use CatalogAssistant\Merge\WorkSource;
use CatalogAssistant\Merge\WorkSourceOpener;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CatalogAssistant\Tests\Integration\RecordingJobStarter;
use CatalogAssistant\Tests\Integration\Writing\RecordingBus;
use CatalogAssistant\Tests\Unit\Supplier\SupplierModelDefinitionTest;
use CsvImporter\Job\JobStatus;
use CsvImporter\Model\CsvImporterJobQuery;
use CsvImporter\Reader\ReaderFactory;
use Propel\Runtime\Propel;
use Thelia\Model\Lang;

/**
 * The merge of a deposit runs away from the web request: the request checks, takes the deposit and queues; a worker
 * merges, fingerprints and starts the job of CsvImporter.
 */
final class DepositImportRunTest extends DepositTestCase
{
    use PreparesImports;

    private const TARIFF = "Référence;Désignation;Famille;Marque;Prix achat HT;Stock;Poids (g);EAN;Taille;Descriptif\nCA-100-S;CASQUE JET ABS;CASQUES JET;Acme;40,00;5;1250;;S;Jet helmet\n";
    private const FEATURES = "Référence;Caractéristique;Valeur\nCA-100-S;Couleur;NR\nCA-100-S;Matière;ABS\n";

    private function model(): SupplierModelDefinition
    {
        $model = SupplierModelDefinitionTest::example();
        $model['files'][0]['pattern'] = 'acme_tarif_*.csv';
        $model['files'][0]['sheet'] = null;
        $locale = Lang::getDefaultLanguage()->getLocale();
        $profile = json_decode(str_replace('fr_FR', $locale, (string) json_encode($model['profile'])), true, 32, \JSON_THROW_ON_ERROR);
        $profile['columns']['Descriptif'] = ['field' => 'description', 'locale' => $locale];
        $model['profile'] = $profile;

        return (new SupplierModelRepository())->save(SupplierModelDefinition::fromArray($model));
    }

    private function deposited(): Deposit
    {
        return $this->store()->store([$this->upload('acme_tarif_2026.csv', self::TARIFF), $this->upload('acme_caracteristiques_2026.csv', self::FEATURES)], $this->model()->id, null, 3);
    }

    private function fresh(Deposit $deposit): Deposit
    {
        return (new DepositRepository())->find($deposit->id);
    }

    private function progress(int $runId): \CatalogAssistant\Deposit\Run\ImportRunProgress
    {
        return (new ImportRunRepository())->progress($runId);
    }

    private function ageRun(int $runId, string $age): void
    {
        Propel::getConnection()->prepare('UPDATE `catalog_assistant_import_run` SET `heartbeat_at` = ? WHERE `id` = ?')->execute([(new \DateTimeImmutable($age))->format('Y-m-d H:i:s'), $runId]);
    }

    private function refusal(callable $action): string
    {
        try {
            $action();
        } catch (DepositRefused $refused) {
            return $refused->getMessage();
        }

        self::fail('A refusal was expected');
    }

    /**
     * A simulated deposit whose simulation is done: an import may be asked.
     */
    private function simulated(): Deposit
    {
        $deposit = $this->deposited();
        $job = $this->prepare(true, $deposit->id, 3)['job'];
        $job->setStatus(JobStatus::Done->value)->setCreatedRows(1)->save();

        return $this->fresh($deposit);
    }

    public function testAnImportIsRefusedWhileAValueTheAiDidNotAnswerWaits(): void
    {
        $deposit = $this->simulated();
        $series = (new SeriesRepository())->create('Acme', 'en_US', $deposit->supplierModelId, null, [new Proposal(ProposalKind::Family, 'GLOVES', 'Famille', ['%value%' => 'GLOVES'], ['category' => ''], [], 0.0, Proposal::UNANSWERED_REASON, 1, false, [Proposal::UNANSWERED => true])]);

        self::assertStringContainsString('wait for your answer', $this->refusal(fn () => $this->launcher()->import($deposit->id, 3)));

        $question = (new SeriesRepository())->find($series)->openQuestions()[0];
        (new SeriesRepository())->markAnswered($question->id, ['category' => 'Gloves']);

        self::assertSame('queued', $this->launcher()->import($deposit->id, 3)->status);
    }

    public function testAValueThatWaitsInAnOlderSeriesRefusesTheImportToo(): void
    {
        $deposit = $this->simulated();
        $repository = new SeriesRepository();
        $repository->create('Acme', 'en_US', $deposit->supplierModelId, null, [new Proposal(ProposalKind::Family, 'GLOVES', 'Famille', ['%value%' => 'GLOVES'], ['category' => ''], [], 0.0, Proposal::UNANSWERED_REASON, 1, false, [Proposal::UNANSWERED => true])]);
        $repository->create('Acme', 'en_US', $deposit->supplierModelId, null, [new Proposal(ProposalKind::Family, 'BOOTS', 'Famille', ['%value%' => 'BOOTS'], ['category' => 'Boots'], [], 0.5, 'Unsure', 1, true)]);

        self::assertStringContainsString('wait for your answer', $this->refusal(fn () => $this->launcher()->import($deposit->id, 3)));
    }

    public function testAnImportIsRefusedWhileTheQuestionOfACategoryOrAValueWaits(): void
    {
        $deposit = $this->simulated();
        $repository = new SeriesRepository();
        $series = $repository->create('Acme', 'en_US', $deposit->supplierModelId, null, [
            new Proposal(ProposalKind::Family, 'GLOVES', 'Famille', ['%value%' => 'GLOVES'], ['category' => 'Gloves'], [], 0.79, 'Unsure', 1),
            new Proposal(ProposalKind::AttributeValue, 'XXXL', 'Taille', ['%value%' => 'XXXL'], ['value' => '2XL'], [], 0.3, 'Unsure', 1, false, ['attribute' => 'Taille', 'isNew' => false]),
        ]);

        self::assertStringContainsString('wait for your answer', $this->refusal(fn () => $this->launcher()->import($deposit->id, 3)));

        [$family, $value] = $repository->find($series)->openQuestions();
        $repository->markAnswered($family->id, ['category' => 'Gloves']);

        self::assertStringContainsString('wait for your answer', $this->refusal(fn () => $this->launcher()->import($deposit->id, 3)), 'an attribute value waits as a category does');

        $repository->markAnswered($value->id, ['value' => '2XL']);
        $repository->append($series, [new Proposal(ProposalKind::Family, 'BOOTS', 'Famille', ['%value%' => 'BOOTS'], ['category' => 'Boots'], [], 0.95, 'Sure', 1, true)]);

        self::assertStringContainsString('wait for your answer', $this->refusal(fn () => $this->launcher()->import($deposit->id, 3)), 'a category to create waits too, however sure the AI is');

        $repository->markAnswered($repository->find($series)->openQuestions()[0]->id, ['category' => 'Boots']);

        self::assertSame('queued', $this->launcher()->import($deposit->id, 3)->status);
    }

    public function testAnImportIsRefusedWhileItsFilesHoldAValueLeftWithoutAMatch(): void
    {
        $deposit = $this->deposited();
        $this->leaveWithoutAMatch((int) $deposit->supplierModelId, 'CASQUES JET');
        $this->prepare(true, $deposit->id, 3)['job']->setStatus(JobStatus::Done->value)->setCreatedRows(1)->save();
        $starter = new RecordingJobStarter();
        $run = $this->launcher(new RecordingBus())->import($deposit->id, 3);

        self::assertSame('queued', $run->status, 'the request reads no file');

        $this->runner($starter)->run($run->runId);

        self::assertSame([], $starter->started);
        self::assertSame('failed', $this->progress($run->runId)->status);
        self::assertStringContainsString('or answer for them yourself', (string) $this->progress($run->runId)->error);
    }

    public function testAValueLeftWithoutAMatchThatTheFilesDoNotHoldRefusesNothing(): void
    {
        $deposit = $this->deposited();
        $this->leaveWithoutAMatch((int) $deposit->supplierModelId, 'CASQUES MODULABLES');
        $this->prepare(true, $deposit->id, 3)['job']->setStatus(JobStatus::Done->value)->setCreatedRows(1)->save();

        $run = $this->launcher(new RecordingBus())->import($deposit->id, 3);
        $this->runner(new RecordingJobStarter())->run($run->runId);

        self::assertSame('done', $this->progress($run->runId)->status);
    }

    private function leaveWithoutAMatch(int $modelId, string $family): void
    {
        $repository = new SupplierModelRepository();
        $model = $repository->find($modelId);
        $dictionaries = $model->dictionaries;
        unset($dictionaries['families'][$family]);

        $repository->save($model->withChanges(['dictionaries' => $dictionaries])->withUnmatched([['kind' => 'family', 'column' => 'Famille', 'value' => $family, 'attribute' => null]]));
    }

    public function testAQueuedImportFailsWhenAValueStartedToWaitMeanwhile(): void
    {
        $deposit = $this->simulated();
        $bus = new RecordingBus();
        $starter = new RecordingJobStarter();
        $run = $this->launcher($bus)->import($deposit->id, 3);
        (new SeriesRepository())->create('Acme', 'en_US', $deposit->supplierModelId, null, [new Proposal(ProposalKind::Family, 'GLOVES', 'Famille', ['%value%' => 'GLOVES'], ['category' => ''], [], 0.0, Proposal::UNANSWERED_REASON, 1, false, [Proposal::UNANSWERED => true])]);

        $this->runner($starter)->run($run->runId);

        self::assertSame([], $starter->started);
        self::assertSame('failed', $this->progress($run->runId)->status);
    }

    public function testTheRequestOnlyReservesAndQueuesNothingIsReadOrStarted(): void
    {
        $deposit = $this->deposited();
        $bus = new RecordingBus();
        unlink($deposit->files[0]->path);

        $progress = $this->launcher($bus)->simulate($deposit->id, 3);

        self::assertSame('queued', $progress->status);
        self::assertTrue($progress->dryRun);
        self::assertEquals([new RunDepositImport($progress->runId)], $bus->messages);
        self::assertSame(0, CsvImporterJobQuery::create()->count());
        self::assertNull($this->fresh($deposit)->simulationJobId);
        self::assertTrue((new DepositRepository())->filesAreBeingRead($deposit->id));
        self::assertTrue((new DepositRepository())->isBusy($deposit->id), 'the purge leaves it alone');
    }

    public function testASecondDeliveryOfTheSameMessageDoesNothing(): void
    {
        $deposit = $this->simulated();
        $bus = new RecordingBus();
        $starter = new RecordingJobStarter();
        $run = $this->launcher($bus)->import($deposit->id, 3);

        $this->runner($starter)->run($run->runId);
        $this->runner($starter)->run($run->runId);

        self::assertCount(1, $starter->started);
        self::assertSame('done', $this->progress($run->runId)->status);
        self::assertSame($starter->started[0]->getId(), $this->fresh($deposit)->importJobId);
    }

    public function testTheFilesAreGivenBackOnceTheSimulationIsMade(): void
    {
        $deposit = $this->simulated();

        self::assertFalse((new DepositRepository())->filesAreBeingRead($deposit->id));
        self::assertFalse((new DepositRepository())->isBusy($deposit->id));
    }

    public function testWhileAPreparationWaitsNothingElseIsStartedOnTheDeposit(): void
    {
        $deposit = $this->simulated();
        $bus = new RecordingBus();
        $this->launcher($bus)->simulate($deposit->id, 3);
        $old = (new \DateTimeImmutable('-2 days'))->format('Y-m-d H:i:s');
        Propel::getConnection()->prepare('UPDATE `catalog_assistant_deposit` SET `files_held_at` = ? WHERE `id` = ?')->execute([$old, $deposit->id]);

        self::assertSame(DepositRepository::FILES_BEING_READ, $this->refusal(fn () => $this->launcher($bus)->simulate($deposit->id, 3)), 'a double click, however long the queue is');
        self::assertSame(DepositRepository::FILES_BEING_READ, $this->refusal(fn () => $this->launcher($bus)->import($deposit->id, 3)));
        self::assertSame(DepositRepository::FILES_BEING_READ, $this->refusal(fn () => $this->store()->remove($deposit->id, 0)));
        self::assertSame(DepositRepository::FILES_BEING_READ, $this->refusal(fn () => $this->store()->add($deposit->id, [$this->upload('more.csv', "Ref\nA1\n")])));
        self::assertCount(1, $bus->messages);

        $this->expectException(AnalysisRefused::class);
        (new AnalysisRunRepository())->create($deposit->id, 'fr_FR', 3);
    }

    public function testAnImportThatWaitsLongerThanAClaimLivesIsStillTaken(): void
    {
        $deposit = $this->simulated();
        $this->launcher()->import($deposit->id, 3);
        Propel::getConnection()->prepare('UPDATE `catalog_assistant_deposit` SET `updated_at` = ? WHERE `id` = ?')->execute([(new \DateTimeImmutable('-2 hours'))->format('Y-m-d H:i:s'), $deposit->id]);
        \CatalogAssistant\Model\Map\DepositTableMap::clearInstancePool();

        self::assertSame('The import of this deposit has already started', $this->refusal(fn () => $this->launcher()->import($deposit->id, 3)));
        self::assertTrue((new DepositRepository())->isBusy($deposit->id));
    }

    public function testAWorkerThatWasKilledLeavesADepositThatCanBeAskedAgainAfterTheDelayAndNotBefore(): void
    {
        $deposit = $this->simulated();
        $repository = new ImportRunRepository();
        $run = $this->launcher()->import($deposit->id, 3);
        self::assertNotNull($repository->claim($run->runId));

        $this->ageRun($run->runId, '-9 minutes');
        self::assertFalse($this->progress($run->runId)->stale);
        self::assertSame('The import of this deposit has already started', $this->refusal(fn () => $this->launcher()->import($deposit->id, 3)));

        $this->ageRun($run->runId, '-11 minutes');
        self::assertTrue($this->progress($run->runId)->stale);
        Propel::getConnection()->prepare('UPDATE `catalog_assistant_deposit` SET `updated_at` = ? WHERE `id` = ?')->execute([(new \DateTimeImmutable('-11 minutes'))->format('Y-m-d H:i:s'), $deposit->id]);
        \CatalogAssistant\Model\Map\DepositTableMap::clearInstancePool();

        $again = $this->launcher()->import($deposit->id, 3);

        self::assertNotSame($run->runId, $again->runId);
        self::assertSame('failed', $this->progress($run->runId)->status);
        self::assertSame(ImportRunRepository::ABANDONED, $this->progress($run->runId)->error);
        self::assertSame('queued', $this->progress($again->runId)->status);
    }

    public function testAKilledSimulationGivesTheFilesBackAtOnce(): void
    {
        $deposit = $this->deposited();
        $run = $this->launcher()->simulate($deposit->id, 3);
        (new ImportRunRepository())->claim($run->runId);
        $this->ageRun($run->runId, '-11 minutes');

        self::assertFalse((new DepositRepository())->isBusy($deposit->id));
        self::assertSame('queued', $this->launcher()->simulate($deposit->id, 3)->status);
    }

    /**
     * The merge of a worker taken for lost goes on: it starts nothing once another preparation took the deposit.
     */
    public function testAWorkerWhosePreparationWasTakenOverStartsNoJobAndReleasesNothing(): void
    {
        $deposit = $this->simulated();
        $run = $this->launcher()->import($deposit->id, 3);
        $again = null;
        $probe = $this->opener(function () use ($deposit, $run, &$again): void {
            if (null !== $again) {
                return;
            }

            $this->ageRun($run->runId, '-11 minutes');
            Propel::getConnection()->prepare('UPDATE `catalog_assistant_deposit` SET `updated_at` = ? WHERE `id` = ?')->execute([(new \DateTimeImmutable('-11 minutes'))->format('Y-m-d H:i:s'), $deposit->id]);
            \CatalogAssistant\Model\Map\DepositTableMap::clearInstancePool();
            $again = $this->launcher()->import($deposit->id, 3);
        });
        $starter = new RecordingJobStarter();

        $this->runner($starter, $probe)->run($run->runId);

        self::assertSame([], $starter->started);
        self::assertSame('queued', $this->progress($again->runId)->status);
        self::assertTrue($this->fresh($deposit)->importStarting, 'the claim is the one of the new preparation');
        self::assertTrue((new DepositRepository())->filesAreBeingRead($deposit->id));
    }

    public function testAMergeThatLastsKeepsItsBeatAndTheMarkOfTheFiles(): void
    {
        $deposit = $this->deposited();
        $run = $this->launcher()->simulate($deposit->id, 3);
        $seen = [];
        $probe = $this->opener(function () use ($deposit, $run, &$seen): void {
            if ([] === $seen) {
                $this->ageRun($run->runId, '-9 minutes');
                Propel::getConnection()->prepare('UPDATE `catalog_assistant_deposit` SET `files_held_at` = ? WHERE `id` = ?')->execute([(new \DateTimeImmutable('-29 minutes'))->format('Y-m-d H:i:s'), $deposit->id]);
                $seen[] = 'aged';

                return;
            }

            $statement = Propel::getConnection()->prepare('SELECT r.`heartbeat_at`, d.`files_held_at` FROM `catalog_assistant_import_run` r INNER JOIN `catalog_assistant_deposit` d ON d.`id` = r.`deposit_id` WHERE r.`id` = ?');
            $statement->execute([$run->runId]);
            $seen[] = $statement->fetch(\PDO::FETCH_NUM);
        });

        $this->runner(null, $probe)->run($run->runId);

        $limit = (new \DateTimeImmutable('-1 minute'))->format('Y-m-d H:i:s');
        self::assertGreaterThan(1, \count($seen));
        self::assertGreaterThan($limit, $seen[1][0]);
        self::assertGreaterThan($limit, $seen[1][1]);
        self::assertSame('done', $this->progress($run->runId)->status);
    }

    public function testAnImportWhoseFilesChangedWhileItWaitedFailsWithItsReasonAndGivesTheDepositBack(): void
    {
        $deposit = $this->simulated();
        $starter = new RecordingJobStarter();
        $run = $this->launcher()->import($deposit->id, 3);
        file_put_contents($deposit->files[0]->path, self::TARIFF."CA-999-S;CASQUE;CASQUES JET;Acme;1,00;1;1;;S;x\n");

        $this->runner($starter)->run($run->runId);

        self::assertSame('failed', $this->progress($run->runId)->status);
        self::assertSame('The files or the supplier model changed since the simulation: simulate again', $this->progress($run->runId)->error);
        self::assertSame([], $starter->started);
        self::assertNull($this->fresh($deposit)->importJobId);
        self::assertFalse($this->fresh($deposit)->importStarting);
        self::assertFalse((new DepositRepository())->filesAreBeingRead($deposit->id));
    }

    public function testAFailureNobodyForesawGivesAGeneralMessageAndGoesUp(): void
    {
        $deposit = $this->deposited();
        $run = $this->launcher()->simulate($deposit->id, 3);
        $probe = $this->opener(static function (): void {
            throw new \RuntimeException('SQLSTATE[HY000]: a detail of the server');
        });

        try {
            $this->runner(null, $probe)->run($run->runId);
            self::fail('The failure goes up, to the log and the failed jobs');
        } catch (\RuntimeException) {
        }

        self::assertSame(DepositImportRunner::UNEXPECTED_ERROR, $this->progress($run->runId)->error);
        self::assertFalse((new DepositRepository())->filesAreBeingRead($deposit->id));
    }

    public function testAQueueThatRefusesThePreparationLeavesItWaitingAndItCanBeHandedOutAgain(): void
    {
        $deposit = $this->deposited();

        $run = $this->launcher(new RecordingBus(true))->simulate($deposit->id, 3);

        self::assertFalse($run->started);
        self::assertSame('queued', $this->progress($run->runId)->status);

        $bus = new RecordingBus();
        self::assertTrue($this->launcher($bus)->resume($run->runId)->started);
        self::assertEquals([new RunDepositImport($run->runId)], $bus->messages);

        $this->runner()->run($run->runId);
        self::assertSame('Only a preparation that waits can be handed out again', $this->refusal(fn () => $this->launcher()->resume($run->runId)));
    }

    public function testARemovedDepositEndsItsPreparationQuietly(): void
    {
        $deposit = $this->deposited();
        $run = $this->launcher()->simulate($deposit->id, 3);
        $this->store()->discard($deposit->id);
        $starter = new RecordingJobStarter();

        $this->runner($starter)->run($run->runId);

        self::assertSame([], $starter->started);
        self::assertNull((new ImportRunRepository())->progress($run->runId));
    }

    private function opener(\Closure $before): WorkSourceOpener
    {
        return new class(new ReaderFactoryWorkSourceOpener(new ReaderFactory()), $before) implements WorkSourceOpener {
            public function __construct(private WorkSourceOpener $real, private \Closure $before)
            {
            }

            public function open(string $path, ?string $sheet = null, ?string $decimalSeparator = null, int $headerLines = 1): WorkSource
            {
                ($this->before)();

                return $this->real->open($path, $sheet, $decimalSeparator, $headerLines);
            }
        };
    }
}
