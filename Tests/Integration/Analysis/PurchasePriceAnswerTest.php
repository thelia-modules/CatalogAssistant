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

namespace CatalogAssistant\Tests\Integration\Analysis;

use CatalogAssistant\Analysis\InvalidAnswer;
use CatalogAssistant\Analysis\Proposal;
use CatalogAssistant\Analysis\ProposalKind;
use CatalogAssistant\Analysis\PurchasePriceUnanswered;
use CatalogAssistant\Analysis\SeriesRepository;
use CatalogAssistant\Analysis\SeriesService;
use CatalogAssistant\Model\AnalysisQuestionQuery;
use CatalogAssistant\Supplier\SupplierModelRepository;
use Thelia\Test\IntegrationTestCase;

/**
 * What a purchase price becomes is the answer of the merchant to the question of its column: a coefficient written as a
 * rule, the price as it stands, or no price. It is never decided by a proposed answer, by an answer in bulk or by the box
 * that takes what is proposed.
 */
final class PurchasePriceAnswerTest extends IntegrationTestCase
{
    use AnalysisFixtures;

    private const PRICE = ['field' => 'price', 'name' => null, 'locale' => null];

    protected function setUp(): void
    {
        parent::setUp();

        $this->createShop();
    }

    public function testACoefficientIsWrittenAsARuleAndTakenAwayWhenTheAnswerChanges(): void
    {
        [$question] = $this->series();

        $this->service()->answer($question, [...self::PRICE, 'price' => 'coefficient', 'factor' => '1,8', 'ending' => '0.90']);
        self::assertSame([['type' => 'coefficient', 'column' => 'Prix', 'factor' => '1.8', 'ending' => '0.90']], $this->rules());
        self::assertSame('price', $this->columns()['Prix']['field']);

        $this->service()->revise($question, [...self::PRICE, 'price' => 'coefficient', 'factor' => '2', 'ending' => null]);
        self::assertSame([['type' => 'coefficient', 'column' => 'Prix', 'factor' => '2']], $this->rules(), 'the new coefficient replaces the old one');

        $this->service()->revise($question, [...self::PRICE, 'price' => 'as-is']);
        self::assertSame([], $this->rules(), 'the price as it stands needs no rule');
        self::assertSame('price', $this->columns()['Prix']['field']);

        $this->service()->revise($question, [...self::PRICE, 'price' => 'coefficient', 'factor' => '1.5']);
        $this->service()->revise($question, ['field' => 'ignore']);
        self::assertSame([], $this->rules());
        self::assertArrayNotHasKey('Prix', $this->columns(), 'no price is imported');
    }

    public function testThePriceAsItStandsWritesNoRule(): void
    {
        [$question] = $this->series();

        $this->service()->answer($question, [...self::PRICE, 'price' => 'as-is']);

        self::assertSame([], $this->rules());
        self::assertSame('price', $this->columns()['Prix']['field']);
    }

    public function testAnotherRuleOnTheColumnIsLeftAlone(): void
    {
        $model = $this->saveAcme();
        $other = ['type' => 'regex', 'column' => 'Prix', 'pattern' => '/ EUR$/', 'replacement' => ''];
        (new SupplierModelRepository())->save($model->withChanges(['profile' => [...$model->profile, 'rules' => [...$model->profile['rules'], $other]]]));
        $question = $this->questionId((new SeriesRepository())->create('Price zz', 'en_US', $model->id, null, [$this->purchase()]));

        $this->service()->answer($question, [...self::PRICE, 'price' => 'coefficient', 'factor' => '1.8']);
        self::assertSame([$other, ['type' => 'coefficient', 'column' => 'Prix', 'factor' => '1.8']], $this->rules());

        $this->service()->revise($question, ['field' => 'ignore']);
        self::assertSame([$other], $this->rules());
    }

    public function testTheProposedAnswerDoesNotAnswerTheQuestionOfAPurchasePrice(): void
    {
        [$question, $series] = $this->series();
        $before = $this->profile();

        foreach ([self::PRICE, [...self::PRICE, 'price' => 'maybe'], [...self::PRICE, 'price' => 'coefficient']] as $answer) {
            try {
                $this->service()->answer($question, $answer);
                self::fail('The answer must be refused.');
            } catch (InvalidAnswer) {
            }
        }

        self::assertSame($before, $this->profile(), 'nothing was written');
        self::assertSame($question, (new SeriesRepository())->find($series)->openQuestions()[0]->id, 'the question is still open');
    }

    public function testACoefficientThatIsNotBetweenOneAndTenIsRefused(): void
    {
        [$question] = $this->series();

        foreach (['0', '-1', 'abc', '', '0.8', '18', '10.5'] as $factor) {
            try {
                $this->service()->answer($question, [...self::PRICE, 'price' => 'coefficient', 'factor' => $factor]);
                self::fail('The factor "'.$factor.'" must be refused.');
            } catch (InvalidAnswer) {
            }
        }

        self::assertSame([], $this->rules());
    }

    public function testAnAnswerInBulkLeavesThePurchasePriceOpen(): void
    {
        [$question, $series] = $this->series();

        $accepted = $this->service()->acceptAllAboveThreshold($series);

        self::assertSame(0, $accepted, 'the AI is sure of the column, the merchant still has to answer');
        self::assertSame([$question], array_map(static fn ($open): int => $open->id, (new SeriesRepository())->find($series)->openQuestions()));
    }

    public function testASeriesIsNotFinishedWhileAPurchasePriceHasNoAnswerEvenWithTheBoxThatTakesTheProposals(): void
    {
        [$question, $series] = $this->series();

        foreach ([false, true] as $accept) {
            try {
                $this->service()->finish($series, $accept);
                self::fail('The series must stay open.');
            } catch (PurchasePriceUnanswered $unanswered) {
                self::assertSame(1, $unanswered->columns);
            }
        }

        self::assertTrue((new SeriesRepository())->find($series)->isOpen());

        $this->service()->answer($question, [...self::PRICE, 'price' => 'as-is']);
        $this->service()->finish($series);

        self::assertFalse((new SeriesRepository())->find($series)->isOpen());
    }

    public function testARefusedCoefficientAsksTheColumnAgainWhateverTheOrderOfTheAnswers(): void
    {
        [$column, $rule, $series] = $this->coveredSeries();

        $this->service()->answer($column, self::PRICE);
        $this->service()->answer($rule, ['accept' => false]);

        $reopened = (new SeriesRepository())->find($series)->openQuestions();
        self::assertSame([$column], array_map(static fn ($open): int => $open->id, $reopened), 'the column is asked again');
        self::assertTrue($reopened[0]->proposal->mustBeAnswered());
        self::assertFalse($reopened[0]->isAcceptableInBlock(0.5));
        self::assertNull($reopened[0]->given);

        foreach ([false, true] as $accept) {
            $this->expectFinishRefused($series, $accept);
        }

        $this->service()->answer($column, [...self::PRICE, 'price' => 'coefficient', 'factor' => '2']);
        $this->service()->finish($series);

        self::assertSame([['type' => 'coefficient', 'column' => 'Prix', 'factor' => '2']], $this->rules());
    }

    public function testAColumnCoveredByACoefficientIsAcceptedInABlockWithIt(): void
    {
        [, , $series] = $this->coveredSeries();

        self::assertSame(2, $this->service()->acceptAllAboveThreshold($series), 'the column and its coefficient');

        $this->service()->finish($series);

        self::assertSame([['type' => 'coefficient', 'column' => 'Prix', 'factor' => '1.8']], $this->rules());
    }

    public function testACoefficientRefusedBeforeTheColumnIsAnsweredMakesTheColumnMustBeAnswered(): void
    {
        [$column, $rule, $series] = $this->coveredSeries();

        $this->service()->answer($rule, ['accept' => false]);

        self::assertTrue((new SeriesRepository())->findQuestion($column)->proposal->mustBeAnswered());
        self::assertSame(0, $this->service()->acceptAllAboveThreshold($series), 'the column is not taken in a block any more');
        $this->expectFinishRefused($series, true);

        $this->service()->answer($column, [...self::PRICE, 'price' => 'as-is']);
        $this->service()->finish($series);

        self::assertSame([], $this->rules());
    }

    public function testACoefficientTheMerchantAcceptsCoversTheColumn(): void
    {
        [$column, $rule, $series] = $this->coveredSeries();

        $this->service()->answer($column, self::PRICE);
        $this->service()->answer($rule, ['accept' => true]);
        $this->service()->finish($series);

        self::assertSame([['type' => 'coefficient', 'column' => 'Prix', 'factor' => '1.8']], $this->rules(), 'the coefficient of the analysis is written, and the answer of the column leaves it alone');
    }

    public function testTheFinalModelNeedsACoefficientOrTheAnswerThatThePriceIsASellingPrice(): void
    {
        $model = $this->saveAcme();
        $series = (new SeriesRepository())->create('Price zz', 'en_US', $model->id, null, [$this->covered()]);
        $column = $this->questionId($series);
        $this->service()->answer($column, self::PRICE);

        foreach ([false, true] as $accept) {
            $this->expectFinishRefused($series, $accept);
        }

        $this->service()->revise($column, [...self::PRICE, 'price' => 'as-is']);
        $this->service()->finish($series);

        self::assertFalse((new SeriesRepository())->find($series)->isOpen());
    }

    public function testACoefficientIsAfterTheRulesThatCleanTheColumnWhateverTheOrderOfTheAnswers(): void
    {
        $model = $this->saveAcme();
        $clean = ['type' => 'regex', 'column' => 'Prix', 'pattern' => '/ EUR$/', 'replacement' => ''];
        $cleaning = new Proposal(ProposalKind::Rule, '1', 'Prix', ['%column%' => 'Prix', '%description%' => 'remove EUR'], ['accept' => true], [], 0.9, 'Reason', 12, false, ['rule' => $clean]);
        $series = (new SeriesRepository())->create('Price zz', 'en_US', $model->id, null, [$this->purchase(), $cleaning]);
        $questions = AnalysisQuestionQuery::create()->filterBySeriesId($series)->orderByPosition()->find();

        $this->service()->answer($questions[0]->getId(), [...self::PRICE, 'price' => 'coefficient', 'factor' => '1.8']);
        $this->service()->answer($questions[1]->getId(), ['accept' => true]);

        self::assertSame([$clean, ['type' => 'coefficient', 'column' => 'Prix', 'factor' => '1.8']], $this->rules(), 'the coefficient answered first is still read after the cleaning');

        $this->service()->revise($questions[0]->getId(), [...self::PRICE, 'price' => 'coefficient', 'factor' => '2']);

        self::assertSame([$clean, ['type' => 'coefficient', 'column' => 'Prix', 'factor' => '2']], $this->rules());
    }

    private function expectFinishRefused(int $series, bool $accept): void
    {
        try {
            $this->service()->finish($series, $accept);
            self::fail('The series must stay open.');
        } catch (PurchasePriceUnanswered $unanswered) {
            self::assertSame(1, $unanswered->columns);
        }

        self::assertTrue((new SeriesRepository())->find($series)->isOpen());
    }

    /**
     * A column that looks like a purchase price and the coefficient the analysis proposed for it.
     *
     * @return array{int, int, int} the question of the column, the one of the coefficient, the series
     */
    private function coveredSeries(): array
    {
        $name = 'Price zz';
        $model = $this->saveAcme();
        $rule = new Proposal(ProposalKind::Rule, '1', 'Prix', ['%column%' => 'Prix', '%description%' => 'times 1.8'], ['accept' => true], [], 0.97, 'Reason', 12, false, ['rule' => ['type' => 'coefficient', 'column' => 'Prix', 'factor' => '1.8']]);
        $series = (new SeriesRepository())->create($name, 'en_US', $model->id, null, [$this->covered(), $rule]);
        $questions = AnalysisQuestionQuery::create()->filterBySeriesId($series)->orderByPosition()->find();

        return [(int) $questions[0]->getId(), (int) $questions[1]->getId(), $series];
    }

    private function covered(): Proposal
    {
        return new Proposal(ProposalKind::Column, 'Prix', 'Prix', ['%column%' => 'Prix'], self::PRICE, [], 0.97, 'The header says so', 12, false, [Proposal::PURCHASE_PRICE => true, Proposal::PRICED_BY_RULE => true]);
    }

    /**
     * @return array{int, int} the question of the column, the series
     */
    private function series(): array
    {
        $model = $this->saveAcme();
        $series = (new SeriesRepository())->create('Price zz', 'en_US', $model->id, null, [$this->purchase()]);

        return [$this->questionId($series), $series];
    }

    private function purchase(): Proposal
    {
        return new Proposal(ProposalKind::Column, 'Prix', 'Prix', ['%column%' => 'Prix'], self::PRICE, [], 0.97, 'The header says so', 12, false, [Proposal::PURCHASE_PRICE => true]);
    }

    private function questionId(int $series): int
    {
        return (int) AnalysisQuestionQuery::create()->filterBySeriesId($series)->orderByPosition()->findOne()->getId();
    }

    private function service(): SeriesService
    {
        return $this->seriesService();
    }

    /**
     * @return list<array<string, mixed>> the rules of the price column
     */
    private function rules(): array
    {
        return array_values(array_filter($this->profile()['rules'] ?? [], static fn (array $rule): bool => 'Prix' === ($rule['column'] ?? null)));
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function columns(): array
    {
        return $this->profile()['columns'];
    }

    /**
     * @return array<string, mixed>
     */
    private function profile(): array
    {
        return (new SupplierModelRepository())->findByName('Acme zz')->profile;
    }
}
