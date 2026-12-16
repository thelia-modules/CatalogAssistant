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

use CatalogAssistant\Analysis\Proposal;
use CatalogAssistant\Analysis\ProposalKind;
use CatalogAssistant\Analysis\SeriesRepository;
use CatalogAssistant\Analysis\SeriesService;
use CatalogAssistant\Model\AnalysisQuestionQuery;
use CatalogAssistant\Supplier\SupplierModelRepository;
use Thelia\Test\IntegrationTestCase;

/**
 * The conversion of a weight to kilograms goes with the answer "weight" of the question of its column: it is there while
 * the column is the weight, gone as soon as the column is anything else, and never written by an answer in bulk for a column
 * that is not the weight.
 */
final class WeightConversionAnswerTest extends IntegrationTestCase
{
    use AnalysisFixtures;

    private const CONVERSION = ['type' => 'unit', 'column' => 'Poids (g)', 'from' => 'g', 'to' => 'kg'];
    private const WEIGHT = ['field' => 'weight', 'name' => null, 'locale' => null];

    protected function setUp(): void
    {
        parent::setUp();

        $this->createShop();
    }

    public function testTheConversionIsWrittenWhenTheColumnIsTheWeightAndRemovedWhenItIsNot(): void
    {
        [$question] = $this->series();

        $this->service()->answer($question, self::WEIGHT);
        self::assertSame([self::CONVERSION], $this->rules());

        $this->service()->revise($question, ['field' => 'feature', 'name' => 'Poids colis', 'locale' => null]);
        self::assertSame([], $this->rules(), 'a feature that holds grams is not divided');
        self::assertSame(['field' => 'feature', 'name' => 'Poids colis'], $this->columns()['Poids (g)']);

        $this->service()->revise($question, self::WEIGHT);
        self::assertSame([self::CONVERSION], $this->rules());

        $this->service()->revise($question, ['field' => 'ignore']);
        self::assertSame([], $this->rules());
    }

    public function testTheConversionIsNotWrittenTwice(): void
    {
        [$question] = $this->series();

        $this->service()->answer($question, self::WEIGHT);
        $this->service()->revise($question, self::WEIGHT);

        self::assertSame([self::CONVERSION], $this->rules());
    }

    public function testAnotherRuleOnTheColumnIsLeftAloneWhenTheColumnStopsBeingTheWeight(): void
    {
        $model = $this->saveAcme();
        $other = ['type' => 'regex', 'column' => 'Poids (g)', 'pattern' => '/ g$/', 'replacement' => ''];
        (new SupplierModelRepository())->save($model->withChanges(['profile' => [...$model->profile, 'rules' => [$other]]]));
        $question = $this->questionId((new SeriesRepository())->create('Weight zz', 'en_US', $model->id, null, [$this->flagged()]));

        $this->service()->answer($question, self::WEIGHT);
        self::assertSame([$other, self::CONVERSION], $this->rules());

        $this->service()->revise($question, ['field' => 'ignore']);
        self::assertSame([$other], $this->rules());
    }

    public function testAnAnswerInBulkNeverConvertsAColumnThatIsNotTheWeight(): void
    {
        [$question, $series] = $this->series();
        $this->service()->answer($question, ['field' => 'feature', 'name' => 'Poids colis', 'locale' => null]);

        $this->service()->acceptAllAboveThreshold($series);
        $this->service()->finish($series, true);

        self::assertSame([], $this->rules());
        self::assertSame(['field' => 'feature', 'name' => 'Poids colis'], $this->columns()['Poids (g)']);
    }

    public function testAnAnswerInBulkConvertsTheColumnThatStaysTheWeight(): void
    {
        [, $series] = $this->series();

        $this->service()->acceptAllAboveThreshold($series);
        $this->service()->finish($series, true);

        self::assertSame([self::CONVERSION], $this->rules());
    }

    /**
     * @return array{int, int} the question of the column, the series
     */
    private function series(): array
    {
        $model = $this->saveAcme();
        $series = (new SeriesRepository())->create('Weight zz', 'en_US', $model->id, null, [$this->flagged()]);

        return [$this->questionId($series), $series];
    }

    private function flagged(): Proposal
    {
        return new Proposal(ProposalKind::Column, 'Poids (g)', 'Poids (g)', ['%column%' => 'Poids (g)'], self::WEIGHT, [], 0.97, 'The header says so', 12, false, ['weightUnit' => 'g']);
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
     * @return list<array<string, mixed>> the rules of the weight column
     */
    private function rules(): array
    {
        return array_values(array_filter($this->profile()['rules'] ?? [], static fn (array $rule): bool => 'Poids (g)' === ($rule['column'] ?? null)));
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
