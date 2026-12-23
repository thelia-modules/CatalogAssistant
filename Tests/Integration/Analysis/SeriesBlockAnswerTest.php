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
use CatalogAssistant\Analysis\Question;
use CatalogAssistant\Analysis\ReviewMarkRepository;
use CatalogAssistant\Analysis\SeriesRepository;
use CatalogAssistant\Model\AnalysisQuestionQuery;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Supplier\SupplierModelRepository;
use Thelia\Test\IntegrationTestCase;

/**
 * The answers taken together: "accept everything above the threshold", and the end of a series with the proposed answers.
 */
final class SeriesBlockAnswerTest extends IntegrationTestCase
{
    use AnalysisFixtures;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createShop();
    }

    public function testTheBlockLeavesTheModelAndTheQuestionsAsAnsweringOneByOneDoes(): void
    {
        $proposals = [
            self::proposal(ProposalKind::Column, 'Matière', 'Matière', ['field' => 'feature', 'name' => 'Matière', 'locale' => 'fr_FR']),
            self::proposal(ProposalKind::DefaultCategory, 'default', null, ['category' => 'Casques zz']),
            self::proposal(ProposalKind::Family, 'JET HELMETS', 'Famille', ['category' => 'Casques zz > Jet zz']),
            self::proposal(ProposalKind::Family, 'SUMMER GLOVES', 'Famille', ['category' => 'Gants zz > Été zz']),
            self::proposal(ProposalKind::AttributeValue, 'XXXL', 'Taille', ['value' => '2XL zz'], 0.9, ['attribute' => 'Taille zz']),
            self::proposal(ProposalKind::Family, 'DOUBT', 'Famille', ['category' => 'Casques zz'], 0.3),
        ];
        $one = $this->saveAcme('Block zz one');
        $together = $this->saveAcme('Block zz together');
        $oneByOne = $this->series($one, $proposals);
        $block = $this->series($together, $proposals);

        foreach ($this->openQuestions($oneByOne) as $question) {
            if ($question->isAcceptableInBlock($one->certaintyThreshold)) {
                $this->seriesService()->answer($question->id, $question->proposal->answer);
            }
        }

        self::assertSame(5, $this->seriesService()->acceptAllAboveThreshold($block));

        $written = static fn (SupplierModelDefinition $model): array => array_diff_key((new SupplierModelRepository())->find((int) $model->id)->toArray(), ['name' => null]);
        $answers = static fn (int $series): array => array_map(static fn ($question): array => [$question->proposal->subject, $question->status, $question->given], (new SeriesRepository())->find($series)->questions);

        self::assertSame($written($one), $written($together));
        self::assertSame($answers($oneByOne), $answers($block));
    }

    public function testAnAnswerThatCannotBeUsedLeavesTheWholeBlockUnanswered(): void
    {
        $model = $this->saveAcme();
        $series = $this->series($model, [
            self::proposal(ProposalKind::Family, 'JET HELMETS', 'Famille', ['category' => 'Casques zz > Jet zz']),
            // Listed after the first one: the AI is surer of it
            self::proposal(ProposalKind::Family, 'OUTLET', 'Famille', ['category' => 'Promotions zz'], 0.95),
        ]);
        $before = (new SupplierModelRepository())->find((int) $model->id)->toArray();

        try {
            $this->seriesService()->acceptAllAboveThreshold($series);
            self::fail('an excluded category was accepted');
        } catch (InvalidAnswer) {
            // expected
        }

        self::assertCount(2, $this->openQuestions($series));
        self::assertSame($before, (new SupplierModelRepository())->find((int) $model->id)->toArray());
    }

    public function testAQuestionThatAnAnswerOfTheBlockLeavesWithNothingToAskIsNotAccepted(): void
    {
        $data = self::acmeShopData();
        unset($data['profile']['columns']['Famille']);
        $data['profile']['rules'] = [];
        $model = (new SupplierModelRepository())->save(SupplierModelDefinition::fromArray($data));
        $series = $this->series($model, [
            self::proposal(ProposalKind::Column, 'Famille', 'Famille', ['field' => 'category', 'name' => null, 'locale' => null]),
            self::proposal(ProposalKind::Reference, 'HJ-1', 'REF', ['category' => 'Casques zz']),
        ]);

        self::assertSame(1, $this->seriesService()->acceptAllAboveThreshold($series));

        self::assertArrayNotHasKey('HJ-1', (new SupplierModelRepository())->find((int) $model->id)->dictionaries['references']);
        self::assertSame(['open'], array_values(array_map(static fn ($question): string => $question->getStatus(), iterator_to_array(AnalysisQuestionQuery::create()->filterBySeriesId($series)->filterByKind('reference')->find()))));
    }

    public function testACoefficientRefusedInTheBlockLeavesThePurchasePriceToAnswer(): void
    {
        $model = $this->saveAcme();
        $series = $this->series($model, [
            self::proposal(ProposalKind::Column, 'Prix achat', 'Prix achat', ['field' => 'price', 'name' => null, 'locale' => null], 0.9, [Proposal::PURCHASE_PRICE => true, Proposal::PRICED_BY_RULE => true]),
            self::proposal(ProposalKind::Rule, '0', 'Prix achat', ['accept' => false], 0.9, ['rule' => ['type' => 'coefficient', 'column' => 'Prix achat', 'factor' => '1.8']]),
        ]);

        self::assertSame(2, $this->seriesService()->acceptAllAboveThreshold($series));

        $open = $this->openQuestions($series);

        self::assertCount(1, $open);
        self::assertTrue($open[0]->proposal->mustBeAnswered(), 'the column has no coefficient any more');
    }

    public function testACreationTakenWhenTheSeriesIsFinishedIsToReviewHoweverSureTheAiIs(): void
    {
        $model = $this->saveAcme();
        $series = $this->series($model, [
            self::proposal(ProposalKind::Family, 'JET HELMETS', 'Famille', ['category' => 'Casques zz > Jet zz'], 0.95),
            self::proposal(ProposalKind::Family, 'TRIAL HELMETS', 'Famille', ['category' => 'Casques zz > Trial zz'], 0.95, [], true),
            self::proposal(ProposalKind::AttributeValue, '5XL', 'Taille', ['value' => '5XL'], 0.95, ['attribute' => 'Taille zz', 'isNew' => true]),
        ]);

        $this->seriesService()->finish($series, true);

        $marked = array_column((new ReviewMarkRepository())->forModel((int) $model->id), 'value');
        sort($marked);

        self::assertSame(['5xl', 'trial helmets'], $marked);
    }

    /**
     * @param list<Proposal> $proposals
     */
    private function series(SupplierModelDefinition $model, array $proposals): int
    {
        return (new SeriesRepository())->create('Block zz', 'en_US', $model->id, null, $proposals);
    }

    /**
     * @return list<Question>
     */
    private function openQuestions(int $series): array
    {
        return (new SeriesRepository())->find($series)->openQuestions();
    }

    /**
     * @param array<string, mixed> $answer
     * @param array<string, mixed> $details
     */
    private static function proposal(ProposalKind $kind, string $subject, ?string $column, array $answer, float $certainty = 0.9, array $details = [], bool $creates = false): Proposal
    {
        return new Proposal($kind, $subject, $column, ['%value%' => $subject], $answer, [], $certainty, 'A reason', 12, $creates, $details);
    }
}
