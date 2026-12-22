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

use CatalogAssistant\Admin\Presenter\CreationsPresenter;
use CatalogAssistant\Ai\AiCallFailed;
use CatalogAssistant\Analysis\AnalysisOutcome;
use CatalogAssistant\Analysis\DepositInput;
use CatalogAssistant\Analysis\OutcomeStatus;
use CatalogAssistant\Analysis\Run\AnalysisRunLost;
use CatalogAssistant\Analysis\Run\AnalysisRunner;
use CatalogAssistant\Analysis\Run\AnalysisRunRepository;
use CatalogAssistant\Analysis\Run\RunAnalysis;
use CatalogAssistant\Analysis\Run\RunAnalysisHandler;
use CatalogAssistant\Analysis\SeriesRepository;
use CatalogAssistant\Analysis\ValueMatcher;
use CatalogAssistant\Deposit\Deposit;
use CatalogAssistant\Model\AnalysisSeriesQuery;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CatalogAssistant\Tests\Ai\ScriptedGateway;
use CatalogAssistant\Tests\Integration\Writing\RecordingBus;
use CatalogAssistant\Tests\Unit\Analysis\FileAnalyzerTest;
use Thelia\Domain\Ai\Exception\AiBudgetExceededException;
use Thelia\Domain\Ai\Exception\InactiveAiUsageException;
use Thelia\Model\Lang;
use Thelia\Test\IntegrationTestCase;

final class AnalysisRunnerTest extends IntegrationTestCase
{
    use RunFixtures;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createShop();
    }

    /**
     * @return list<string>
     */
    private function blousons(int $count): array
    {
        return array_map(static fn (int $number): string => \sprintf('BL-%d-M;Blouson %d;BLOUSONS HIVER;M;80,00', $number, $number), range(1, $count));
    }

    private function queued(int $depositId, string $locale = 'fr_FR'): int
    {
        return $this->launcher(new RecordingBus())->launch($depositId, $locale, null)->runId;
    }

    private function progressOf(int $runId): \CatalogAssistant\Analysis\Run\AnalysisProgress
    {
        return $this->launcher(new RecordingBus())->progress($runId);
    }

    public function testAnUnknownSupplierIsAnalysedAndTheOutcomeIsKeptWithItsSeries(): void
    {
        $path = $this->writeFile('tarif.csv', "Référence;Désignation;Famille;Taille;Prix achat;Marque\nHJ-1-S;Casque jet ABS 1;CASQUES JET;S;40,50;ACME\nHJ-1-M;Casque jet ABS 1;CASQUES JET;M;41,50;ACME\nHJ-2-M;Casque jet ABS 2;CASQUES JET;M;42,50;ACME\n");
        $deposit = $this->storeDeposit([new DepositInput($path, 'tarif.csv')], null, 'Tarif supplier');
        $gateway = new ScriptedGateway([
            ScriptedGateway::structured(FileAnalyzerTest::answer(), '0.020000'),
            self::matchesAnswer([['id' => 1, 'target' => 'Casques zz > Jet zz', 'alternatives' => [], 'certainty' => 0.9, 'reason' => 'Helmets']]),
        ]);
        $runId = $this->queued((int) $deposit->getId());

        $this->runner($gateway)->run($runId);

        $progress = $this->progressOf($runId);

        self::assertSame('done', $progress->status);
        self::assertNull($progress->error);
        self::assertCount(2, $gateway->requests);
        self::assertSame('analysed', $progress->outcome['status']);
        self::assertNull($progress->outcome['modelId'], 'a model proposed is not saved before its questions are answered');
        self::assertSame([], $progress->outcome['candidates']);
        self::assertSame('0.021000', $progress->outcome['cost']);
        self::assertSame(2, $progress->outcome['requests']);
        // the family "CASQUES JET" was matched with certainty: taken without a question, and counted
        self::assertSame([1, 0, 0], [$progress->outcome['appliedWithoutQuestion'], $progress->outcome['deferredReferences'], $progress->outcome['deferredValues']]);
        self::assertSame(
            ['status', 'modelId', 'seriesId', 'candidates', 'cost', 'requests', 'appliedWithoutQuestion', 'deferredReferences', 'deferredValues'],
            array_keys($progress->outcome),
        );
        self::assertNotNull(AnalysisSeriesQuery::create()->findPk($progress->outcome['seriesId']), 'the series of the outcome exists');
        self::assertNull($this->modelOfDeposit((int) $deposit->getId()), 'a model that is only proposed is not the model of the deposit');
    }

    public function testADepositOfTooManyKindsOfFilesFailsWithTheirNumberAndNoRequest(): void
    {
        $inputs = [];

        foreach (range('A', 'I') as $kind) {
            $inputs[] = new DepositInput($this->writeFile("kind $kind.csv", "Code $kind;Label $kind\nA;B\n"), "kind $kind.csv");
        }

        $runId = $this->queued($this->storeDeposit($inputs, null, 'Many kinds')->getId());
        $gateway = new ScriptedGateway([]);

        $this->runner($gateway)->run($runId);

        $progress = $this->progressOf($runId);

        self::assertSame(AnalysisRunner::TOO_MANY_KINDS, $progress->error);
        self::assertSame(['%found%' => '9', '%max%' => '8'], $progress->errorParameters);
        self::assertFalse($progress->retryLater);
        self::assertSame([], $gateway->requests);
    }

    public function testWhatIsCreatedBeyondTheQuestionsIsListedForTheSeries(): void
    {
        $saved = $this->saveAcme();
        $matches = array_map(static fn (int $id): array => ['id' => $id, 'target' => 'Casques zz > Trial zz', 'alternatives' => [], 'certainty' => 0.9, 'reason' => 'Trial helmets'], range(1, 25));
        $families = array_map(static fn (int $number): string => \sprintf('%02d-1-M;Item;FAMILY %02d;M;10,00', $number, $number), range(1, 25));
        $runId = $this->queued($this->storeDeposit($this->deposit([...$this->knownLines(), ...$families]), $saved->id)->getId());

        $this->runner(new ScriptedGateway([self::matchesAnswer($matches)]))->run($runId);

        $presenter = new CreationsPresenter($this->launcher(new RecordingBus()));
        $seriesId = (int) $this->progressOf($runId)->outcome['seriesId'];

        self::assertSame(
            ['total' => 1, 'items' => [['kind' => 'category', 'name' => 'Casques zz > Trial zz', 'column' => 'Famille', 'attribute' => null, 'rows' => 5]]],
            $presenter->ofSeries($seriesId),
            'the twenty questions ask for twenty families, the five others are created without a question',
        );
        self::assertSame(['total' => 0, 'items' => []], $presenter->ofSeries($seriesId + 1));
    }

    public function testADepositOfAKnownSupplierWithoutNewValueCostsNoRequestAndWritesAnOutcomeOfNoRequest(): void
    {
        $acme = $this->saveAcme();
        $deposit = $this->storeDeposit($this->deposit($this->knownLines()), $acme->id);
        $gateway = new ScriptedGateway([]);
        $runId = $this->queued((int) $deposit->getId());

        $this->runner($gateway)->run($runId);

        $progress = $this->progressOf($runId);

        self::assertSame([], $gateway->requests);
        self::assertSame('done', $progress->status);
        self::assertSame('recognized', $progress->outcome['status']);
        self::assertSame($acme->id, $progress->outcome['modelId']);
        self::assertNull($progress->outcome['seriesId']);
        self::assertSame(0, $progress->outcome['requests']);
        self::assertSame('0', $progress->outcome['cost']);
    }

    public function testANewValueOfAKnownSupplierIsMatchedAndTheSeriesIsInTheOutcome(): void
    {
        $acme = $this->saveAcme();
        $deposit = $this->storeDeposit($this->deposit([...$this->knownLines(), ...$this->blousons(12)]), $acme->id);
        $gateway = new ScriptedGateway([self::matchesAnswer([['id' => 1, 'target' => 'Blousons zz > Hiver zz', 'alternatives' => [], 'certainty' => 0.6, 'reason' => 'Winter jackets']])]);
        $runId = $this->queued((int) $deposit->getId());

        $this->runner($gateway)->run($runId);

        $outcome = $this->progressOf($runId)->outcome;

        self::assertCount(1, $gateway->requests);
        self::assertSame(ValueMatcher::USAGE, $gateway->requests[0]->usageId);
        self::assertSame(1, $outcome['requests']);
        self::assertSame($acme->id, $outcome['modelId']);
        self::assertNotNull($outcome['seriesId']);
        self::assertSame('0.001000', $outcome['cost']);
    }

    public function testADepositOfANewNameThatTheAnalysisRecognisesAsOneModelIsPutUnderThatModel(): void
    {
        $acme = $this->saveAcme();
        $deposit = $this->storeDeposit($this->deposit($this->knownLines()), null, 'A name the merchant typed');
        $runId = $this->queued((int) $deposit->getId());

        $this->runner(new ScriptedGateway([]))->run($runId);

        self::assertSame('recognized', $this->progressOf($runId)->outcome['status']);
        self::assertSame($acme->id, $this->modelOfDeposit((int) $deposit->getId()));
    }

    public function testTwoModelsThatFitAsWellAttachNothingAndTheOutcomeShowsBothCandidates(): void
    {
        $first = $this->saveAcme('Acme zz A');
        $second = $this->saveAcme('Acme zz B');
        $deposit = $this->storeDeposit($this->deposit($this->knownLines()), null, 'A name the merchant typed');
        $gateway = new ScriptedGateway([]);
        $runId = $this->queued((int) $deposit->getId());

        $this->runner($gateway)->run($runId);

        $progress = $this->progressOf($runId);

        self::assertSame('done', $progress->status);
        self::assertSame('ambiguous', $progress->outcome['status']);
        self::assertNull($progress->outcome['modelId']);
        self::assertSame([], $gateway->requests);
        self::assertEqualsCanonicalizing([$first->id, $second->id], array_column($progress->outcome['candidates'], 'modelId'));
        self::assertEqualsCanonicalizing(['Acme zz A', 'Acme zz B'], array_column($progress->outcome['candidates'], 'modelName'));
        self::assertIsFloat($progress->outcome['candidates'][0]['score']);
        self::assertNull($this->modelOfDeposit((int) $deposit->getId()));
    }

    public function testADepositThatHasAModelIsAnalysedForThatModelEvenWhenTwoModelsFit(): void
    {
        $first = $this->saveAcme('Acme zz A');
        $this->saveAcme('Acme zz B');
        $deposit = $this->storeDeposit($this->deposit($this->knownLines()), $first->id);
        $runId = $this->queued((int) $deposit->getId());

        $this->runner(new ScriptedGateway([]))->run($runId);

        $outcome = $this->progressOf($runId)->outcome;

        self::assertSame('recognized', $outcome['status']);
        self::assertSame($first->id, $outcome['modelId']);
        self::assertSame($first->id, $this->modelOfDeposit((int) $deposit->getId()));
    }

    public function testOnlyARecognisedModelIsEverPutOnTheDepositWhateverTheOutcomeCarries(): void
    {
        $model = $this->saveAcme();
        $runner = $this->runner(new ScriptedGateway([]));
        $new = new Deposit(1, null, 'A name', [], null, null, new \DateTimeImmutable());
        $known = new Deposit(2, $model->id, null, [], null, null, new \DateTimeImmutable());

        self::assertSame($model->id, $runner->recognisedModelOf($new, new AnalysisOutcome(OutcomeStatus::Recognized, $model)));
        self::assertNull($runner->recognisedModelOf($new, new AnalysisOutcome(OutcomeStatus::Ambiguous, $model)), 'two models fit: none is chosen');
        self::assertNull($runner->recognisedModelOf($new, new AnalysisOutcome(OutcomeStatus::Analysed, $model)), 'a model that is only proposed is not the model of the deposit');
        self::assertNull($runner->recognisedModelOf($known, new AnalysisOutcome(OutcomeStatus::Recognized, $model)), 'a deposit that has a model keeps it');
    }

    public function testTheModelOfADepositThatHasOneIsNeverChangedByTheEndOfARun(): void
    {
        $first = $this->saveAcme('Acme zz A');
        $second = $this->saveAcme('Acme zz B');
        $deposit = $this->storeDeposit($this->deposit($this->knownLines()), $first->id);
        $runs = new AnalysisRunRepository();
        $run = $runs->claim($this->queued((int) $deposit->getId()));

        $runs->finish($run, ['status' => 'recognized'], $second->id);

        self::assertSame($first->id, $this->modelOfDeposit((int) $deposit->getId()));
        self::assertSame('done', $this->reloaded($run->getId())->getStatus());
    }

    public function testARefusalOfTheAiFailsTheRunWithItsMessageAndWhetherToTryLaterAndResumeThenSucceeds(): void
    {
        $acme = $this->saveAcme();
        $deposit = $this->storeDeposit($this->deposit([...$this->knownLines(), ...$this->blousons(2)]), $acme->id);
        $launcher = $this->launcher(new RecordingBus());
        $runId = $launcher->launch((int) $deposit->getId(), 'fr_FR', null)->runId;

        foreach ([[new AiBudgetExceededException(ValueMatcher::USAGE), true], [new InactiveAiUsageException(ValueMatcher::USAGE), false]] as [$exception, $retryLater]) {
            $gateway = new ScriptedGateway([$exception]);

            $this->runner($gateway)->run($runId);

            $progress = $launcher->progress($runId);

            self::assertSame('failed', $progress->status);
            self::assertSame($retryLater, $progress->retryLater);
            self::assertNotSame('', (string) $progress->error);
            self::assertNull($progress->outcome);
            self::assertCount(1, $gateway->requests);

            self::assertTrue($launcher->resume($runId));
        }

        self::assertSame(AiCallFailed::inactiveUsage()->getMessage(), $progress->error);

        $this->runner(new ScriptedGateway([self::matchesAnswer([['id' => 1, 'target' => 'Blousons zz > Hiver zz', 'alternatives' => [], 'certainty' => 0.6, 'reason' => 'Winter jackets']])]))->run($runId);

        $progress = $launcher->progress($runId);

        self::assertSame('done', $progress->status);
        self::assertNull($progress->error);
        self::assertFalse($progress->retryLater);
        self::assertSame(1, $progress->outcome['requests']);
    }

    public function testTheReasonsAreWrittenInTheLanguageOfTheRunAndTheShopIsReadInItsOwn(): void
    {
        $acme = $this->saveAcme();
        $deposit = $this->storeDeposit($this->deposit([...$this->knownLines(), ...$this->blousons(12)]), $acme->id);
        $runId = $this->queued((int) $deposit->getId(), 'es_ES');
        $gateway = new ScriptedGateway([self::matchesAnswer([['id' => 1, 'target' => 'Blousons zz > Hiver zz', 'alternatives' => [], 'certainty' => 0.6, 'reason' => 'Winter jackets']])]);

        $this->runner($gateway)->run($runId);

        $series = (new SeriesRepository())->find($this->progressOf($runId)->outcome['seriesId']);
        $request = $gateway->requests[0];
        $settings = implode("\n", array_map(static fn ($content): string => $content->content, $request->untrustedContents));

        self::assertSame(Lang::getDefaultLanguage()->getLocale(), $series->locale, 'the shop is read in its default language');
        self::assertStringContainsString('Write every reason in the language Spanish (es_ES).', $request->messages[0]->content);
        self::assertStringContainsString('Language of the shop: '.Lang::getDefaultLanguage()->getLocale(), $settings);
    }

    public function testABudgetRefusalGivesTheMessageOfTheBudget(): void
    {
        $acme = $this->saveAcme();
        $deposit = $this->storeDeposit($this->deposit([...$this->knownLines(), ...$this->blousons(2)]), $acme->id);
        $runId = $this->queued((int) $deposit->getId());

        $this->runner(new ScriptedGateway([new AiBudgetExceededException(ValueMatcher::USAGE)]))->run($runId);

        self::assertSame(AiCallFailed::budgetExceeded()->getMessage(), $this->progressOf($runId)->error);
        self::assertTrue($this->progressOf($runId)->retryLater);
    }

    public function testTwoHandlersOnTheSameRunLeaveOneWorkingAndTheOtherAnalysesNothing(): void
    {
        $acme = $this->saveAcme();
        $deposit = $this->storeDeposit($this->deposit([...$this->knownLines(), ...$this->blousons(12)]), $acme->id);
        $runId = $this->queued((int) $deposit->getId());
        $second = new ScriptedGateway([]);
        $seen = [];
        $inner = new ScriptedGateway([self::matchesAnswer([['id' => 1, 'target' => 'Blousons zz > Hiver zz', 'alternatives' => [], 'certainty' => 0.6, 'reason' => 'Winter jackets']])]);
        $first = $this->hooked($inner, function () use ($runId, $second, &$seen): void {
            $run = $this->reloaded($runId);
            $seen = ['status' => $run->getStatus(), 'token' => $run->getOwnerToken(), 'beat' => $run->getHeartbeatAt('Y-m-d H:i:s')];

            $this->runner($second)->run($runId);
        });

        (new RunAnalysisHandler($this->runner($first)))(new RunAnalysis($runId));

        self::assertSame('running', $seen['status']);
        self::assertNotNull($seen['token']);
        self::assertNotNull($seen['beat'], 'the worker beats before it analyses');
        self::assertSame([], $second->requests, 'the second handler found the run taken');
        self::assertCount(1, $inner->requests);
        self::assertSame('done', $this->progressOf($runId)->status);

        $again = new ScriptedGateway([]);

        $this->runner($again)->run($runId);

        self::assertSame([], $again->requests, 'a run that is done is not taken again');
    }

    public function testARunWhoseWorkerDiedIsTakenAgainAndTheOldWorkerCanWriteNothingMore(): void
    {
        $acme = $this->saveAcme();
        $deposit = $this->storeDeposit($this->deposit($this->knownLines()), $acme->id);
        $runId = $this->queued((int) $deposit->getId());
        $runs = new AnalysisRunRepository();
        $old = $runs->claim($runId);

        $this->ageTheBeat($runId, '-10 minutes');
        $this->runner(new ScriptedGateway([]))->run($runId);

        self::assertSame('running', $this->progressOf($runId)->status, 'a worker that beat ten minutes ago is alive: nothing is taken');
        self::assertSame($old->getOwnerToken(), $this->reloaded($runId)->getOwnerToken());

        $this->ageTheBeat($runId, '-30 minutes');
        $this->runner(new ScriptedGateway([]))->run($runId);

        $progress = $this->progressOf($runId);

        self::assertSame('done', $progress->status);
        self::assertSame('recognized', $progress->outcome['status']);
        self::assertNotSame($old->getOwnerToken(), $this->reloaded($runId)->getOwnerToken());

        foreach ([
            'beat' => static fn () => $runs->beat($old),
            'finish' => static fn () => $runs->finish($old, ['status' => 'ambiguous'], null),
            'fail' => static fn () => $runs->fail($old, 'late', [], true),
        ] as $write => $attempt) {
            try {
                $attempt();
                self::fail('The old worker must not '.$write.'.');
            } catch (AnalysisRunLost) {
            }
        }

        $after = $this->progressOf($runId);

        self::assertSame('done', $after->status);
        self::assertSame('recognized', $after->outcome['status']);
        self::assertNull($after->error);
    }

    public function testAWorkerWhoseRunWasTakenWhileItAnalysedWritesNeitherTheOutcomeNorTheModelOfTheDeposit(): void
    {
        $acme = $this->saveAcme();
        $deposit = $this->storeDeposit($this->deposit([...$this->knownLines(), ...$this->blousons(12)]), null, 'A name the merchant typed');
        $runId = $this->queued((int) $deposit->getId());
        $inner = new ScriptedGateway([self::matchesAnswer([['id' => 1, 'target' => 'Blousons zz > Hiver zz', 'alternatives' => [], 'certainty' => 0.6, 'reason' => 'Winter jackets']])]);
        $gateway = $this->hooked($inner, function () use ($runId): void {
            $this->ageTheBeat($runId, '-30 minutes');
            self::assertNotNull((new AnalysisRunRepository())->claim($runId), 'another worker takes the run');
        });

        $this->runner($gateway)->run($runId);

        $progress = $this->progressOf($runId);

        self::assertSame('running', $progress->status, 'the old worker ended nothing');
        self::assertNull($progress->outcome);
        self::assertNull($this->modelOfDeposit((int) $deposit->getId()));
        self::assertSame($acme->id, (new SupplierModelRepository())->findByName('Acme zz')->id);
    }

    public function testAFileThatCannotBeReadFailsTheRunWithoutTryingAgain(): void
    {
        $deposit = $this->storeDeposit($this->deposit($this->knownLines()), null, 'Some supplier');
        $path = json_decode($deposit->getFiles(), true)[0]['path'];
        file_put_contents($path, '');
        $runId = $this->queued((int) $deposit->getId());

        $this->runner(new ScriptedGateway([]))->run($runId);

        $progress = $this->progressOf($runId);

        self::assertSame('failed', $progress->status);
        self::assertSame(AnalysisRunner::UNREADABLE_FILE, $progress->error);
        self::assertFalse($progress->retryLater);
    }

    public function testAnUnexpectedErrorFailsTheRunWithAGenericMessageAndComesOut(): void
    {
        $acme = $this->saveAcme();
        $deposit = $this->storeDeposit($this->deposit([...$this->knownLines(), ...$this->blousons(2)]), $acme->id);
        $runId = $this->queued((int) $deposit->getId());

        try {
            $this->runner(new ScriptedGateway([new \RuntimeException('boom')]))->run($runId);
            self::fail('An error the module does not know must come out.');
        } catch (\RuntimeException $exception) {
            self::assertSame('boom', $exception->getMessage());
        }

        $progress = $this->progressOf($runId);

        self::assertSame('failed', $progress->status);
        self::assertSame(AnalysisRunner::UNEXPECTED_ERROR, $progress->error);
        self::assertFalse($progress->retryLater);
    }

    public function testADepositWhoseModelWasDeletedFailsTheRunWithTheMissingModel(): void
    {
        $deposit = $this->storeDeposit($this->deposit($this->knownLines()), null, null);
        $runId = $this->queued((int) $deposit->getId());

        $this->runner(new ScriptedGateway([]))->run($runId);

        $progress = $this->progressOf($runId);

        self::assertSame('failed', $progress->status);
        self::assertSame(AnalysisRunner::MISSING_MODEL, $progress->error);
    }
}
