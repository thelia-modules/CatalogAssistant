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
use CatalogAssistant\Analysis\RevisionRefused;
use CatalogAssistant\Analysis\SeriesRepository;
use CatalogAssistant\Analysis\SeriesService;
use CatalogAssistant\Model\AnalysisQuestionQuery;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Supplier\SupplierModelRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use Thelia\Model\CategoryI18nQuery;
use Thelia\Test\IntegrationTestCase;

/**
 * An answer given again, in a series still open: it replaces the old one in the model and in the question, and what
 * cannot be taken back is refused.
 */
final class SeriesRevisionTest extends IntegrationTestCase
{
    use AnalysisFixtures;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createShop();
    }

    public function testAColumnAnsweredPriceThenIgnoredThenPriceLeavesTheModelAsItWasAfterTheFirstAnswer(): void
    {
        $model = $this->saveAcme();
        $series = $this->knownSeries($model, [$this->column('PVC', 'price')]);
        $question = $this->questionId($series);

        $this->service()->answer($question, ['field' => 'price', 'name' => null, 'locale' => null]);
        $first = $this->modelJson($model);

        self::assertSame(['field' => 'price'], (new SupplierModelRepository())->find((int) $model->id)->profile['columns']['PVC']);

        $this->service()->revise($question, ['field' => 'ignore']);

        self::assertArrayNotHasKey('PVC', (new SupplierModelRepository())->find((int) $model->id)->profile['columns'], 'the column is no longer mapped to the price');
        self::assertSame(['field' => 'ignore'], $this->given($question), 'the question shows the new answer');
        self::assertSame('answered', AnalysisQuestionQuery::create()->findPk($question)->getStatus());
        self::assertNotSame($first, $this->modelJson($model));

        $this->service()->revise($question, ['field' => 'price', 'name' => null, 'locale' => null]);

        self::assertSame($first, $this->modelJson($model), 'the model is the one of the first answer, byte for byte');
        self::assertSame(['field' => 'price', 'name' => null, 'locale' => null], $this->given($question));
    }

    public function testAColumnGivenBackItsFirstAnswerGoesBackToItsPlaceWhateverWasAnsweredInBetween(): void
    {
        $model = $this->saveAcme();
        $series = $this->knownSeries($model, [$this->column('PVC', 'price'), $this->column('PVD', 'price')]);
        $questions = AnalysisQuestionQuery::create()->filterBySeriesId($series)->orderByPosition()->find()->getColumnValues('Id');
        $answer = ['field' => 'price', 'name' => null, 'locale' => null];

        $this->service()->answer($questions[0], $answer);
        $this->service()->answer($questions[1], $answer);
        $bothAnswered = $this->modelJson($model);
        $columns = array_keys((new SupplierModelRepository())->find((int) $model->id)->profile['columns']);
        self::assertSame(['PVC', 'PVD'], \array_slice($columns, -2));

        $this->service()->revise($questions[0], ['field' => 'ignore']);
        self::assertSame('PVD', array_key_last((new SupplierModelRepository())->find((int) $model->id)->profile['columns']));

        $this->service()->revise($questions[0], $answer);

        self::assertSame($bothAnswered, $this->modelJson($model), 'the first column is back before the second one, byte for byte');
    }

    public function testASeriesIsReadInTheOrderOfItsQuestionsWhenEachWasAddedLater(): void
    {
        $model = $this->saveAcme();
        $series = $this->knownSeries($model, [new Proposal(ProposalKind::Family, 'SURE', 'Famille', [], ['category' => 'Casques zz'], [], 0.9, 'A reason', 90)]);
        (new SeriesRepository())->append($series, [
            self::proposal(ProposalKind::Family, 'DOUBT', 'Famille', ['category' => 'Casques zz']),
            $this->family('NEW', 'Famille', 'Casques zz > Trial zz'),
            new Proposal(ProposalKind::Family, 'LOST', 'Famille', [], ['category' => ''], [], 0.0, Proposal::UNANSWERED_REASON, 1, false, [Proposal::UNANSWERED => true]),
        ]);

        self::assertSame(['LOST', 'NEW', 'DOUBT', 'SURE'], array_map(static fn (Question $question): string => $question->proposal->subject, (new SeriesRepository())->find($series)->questions));
    }

    public function testAColumnGivenBackGoesToItsPlaceInTheOrderTheSeriesListsNotTheStoredOne(): void
    {
        $model = $this->saveAcme();
        // Stored with the column of the fewest lines first, listed with it second
        $series = $this->knownSeries($model, [$this->column('PVC', 'price'), new Proposal(ProposalKind::Column, 'PVD', 'PVD', [], ['field' => 'price', 'name' => null, 'locale' => null], [], 0.55, 'A reason', 40)]);
        [$first, $second] = array_map(static fn (Question $question): int => $question->id, (new SeriesRepository())->find($series)->questions);
        $answer = ['field' => 'price', 'name' => null, 'locale' => null];

        $this->service()->answer($first, $answer);
        $this->service()->answer($second, $answer);
        $bothAnswered = $this->modelJson($model);

        $this->service()->revise($first, ['field' => 'ignore']);
        $this->service()->revise($first, $answer);

        self::assertSame($bothAnswered, $this->modelJson($model));
    }

    public function testAReferenceIsNoLongerAskedOnceAColumnIsReadAsTheCategory(): void
    {
        $models = new SupplierModelRepository();
        $model = $this->saveAcmeWithoutCategoryColumn();
        $series = $this->knownSeries($model, [self::proposal(ProposalKind::Reference, 'HJ-1', 'REF', ['category' => 'Casques zz'])]);

        self::assertCount(1, (new SeriesRepository())->find($series)->openQuestions());
        self::assertCount(1, (new SeriesRepository())->questionsBlockingImport((int) $model->id));

        $profile = $model->profile;
        $profile['columns']['Famille'] = ['field' => 'category'];
        $models->save($model->withChanges(['profile' => $profile]));

        self::assertSame([], (new SeriesRepository())->find($series)->openQuestions());
        self::assertSame([], (new SeriesRepository())->questionsBlockingImport((int) $model->id));
    }

    public function testTheCategoriesProposedForAnIgnoredColumnAreNoLongerAskedAndComeBackWithIt(): void
    {
        $series = $this->unknownSeries([
            $this->column('Famille', 'category'),
            $this->family('JET HELMETS', 'Famille', 'Casques zz > Jet zz'),
            $this->family('TRIAL HELMETS', 'Famille', 'Casques zz > Trial zz'),
        ]);
        $column = AnalysisQuestionQuery::create()->filterBySeriesId($series)->orderByPosition()->findOne()->getId();
        $asked = static fn (): array => array_map(static fn (Question $question): string => $question->proposal->subject, (new SeriesRepository())->find($series)->openQuestions());

        self::assertCount(3, $asked(), 'the column has no answer yet');

        $this->service()->answer($column, ['field' => 'ignore']);
        self::assertSame([], $asked());

        $this->service()->revise($column, ['field' => 'category', 'name' => null, 'locale' => null]);
        self::assertCount(2, $asked());
    }

    public function testAColumnThatCarriesTheValuesAnsweredForItCannotChangeWhatItHolds(): void
    {
        $series = $this->unknownSeries([$this->column('Famille', 'category'), $this->family('JET HELMETS', 'Famille', 'Casques zz > Jet zz')]);
        $questions = AnalysisQuestionQuery::create()->filterBySeriesId($series)->orderByPosition()->find()->getColumnValues('Id');

        $this->service()->answer($questions[0], ['field' => 'category', 'name' => null, 'locale' => null]);
        $this->service()->answer($questions[1], ['category' => 'Casques zz > Jet zz']);
        $before = json_encode($this->proposed($series), \JSON_THROW_ON_ERROR);

        foreach ([['field' => 'ignore'], ['field' => 'title', 'name' => null, 'locale' => 'en_US']] as $answer) {
            try {
                $this->service()->revise($questions[0], $answer);
                self::fail('the revision was accepted');
            } catch (RevisionRefused $refused) {
                self::assertSame('This column cannot change what it holds: values were already settled for it by other answers.', $refused->getMessage());
            }
        }

        self::assertSame($before, json_encode($this->proposed($series), \JSON_THROW_ON_ERROR), 'nothing was removed, nothing was written');
        self::assertSame(['field' => 'category', 'name' => null, 'locale' => null], $this->given($questions[0]));

        $this->service()->revise($questions[0], ['field' => 'category', 'name' => null, 'locale' => null]);

        self::assertSame($before, json_encode($this->proposed($series), \JSON_THROW_ON_ERROR), 'the same meaning is accepted');
    }

    public function testAFamilyAnsweredBeforeItsColumnIsCorrectedWritesNoCategoryInTheOtherField(): void
    {
        $series = $this->unknownSeries([$this->family('JET HELMETS', 'Type zz', 'Casques zz > Jet zz'), $this->column('Type zz', 'category')]);
        [$family, $column] = AnalysisQuestionQuery::create()->filterBySeriesId($series)->orderByPosition()->find()->getColumnValues('Id');
        $feature = ['field' => 'feature', 'name' => 'Type zz', 'locale' => null];

        $this->service()->answer($family, ['category' => 'Casques zz > Jet zz']);
        self::assertSame('Casques zz > Jet zz', $this->mapRule($series, 'Type zz')['JET HELMETS']);

        $this->service()->answer($column, $feature);
        self::assertFalse($this->hasMap($series, 'Type zz'), 'the category is not written in the feature');

        $this->service()->revise($family, ['category' => 'Casques zz > Intégral zz']);
        self::assertFalse($this->hasMap($series, 'Type zz'), 'nor by another answer about the family');

        $this->service()->revise($column, ['field' => 'category', 'name' => null, 'locale' => null]);
        self::assertSame('Casques zz > Intégral zz', $this->mapRule($series, 'Type zz')['JET HELMETS'], 'the answer is back with the category');
    }

    public function testTheValuesOfAnAttributeFollowItsColumnWhateverTheCaseOfItsName(): void
    {
        $value = self::proposal(ProposalKind::AttributeValue, 'NOIR', 'Teinte', ['value' => 'Noir zz'], ['attribute' => 'Couleur zz']);
        $series = $this->unknownSeries([$value, $this->column('Teinte', 'attribute')]);
        [$noir, $column] = AnalysisQuestionQuery::create()->filterBySeriesId($series)->orderByPosition()->find()->getColumnValues('Id');
        $attribute = ['field' => 'attribute', 'name' => ' couleur ZZ', 'locale' => null];

        $this->service()->answer($noir, ['value' => 'Noir zz']);
        $this->service()->answer($column, $attribute);
        self::assertSame('Noir zz', $this->mapRule($series, 'Teinte')['NOIR'], 'the column is still read as this attribute');

        $rules = $this->proposed($series)['profile']['rules'];
        self::assertCount(1, array_filter($rules, static fn (array $rule): bool => 'map' === $rule['type'] && 'Teinte' === $rule['column']));
    }

    public function testAProposedCategoryIsNoLongerAskedOnceItsColumnIsCorrected(): void
    {
        $series = $this->unknownSeries([$this->column('Type zz', 'category'), $this->family('JET HELMETS', 'Type zz', 'Casques zz > Jet zz')]);
        [$column, $family] = AnalysisQuestionQuery::create()->filterBySeriesId($series)->orderByPosition()->find()->getColumnValues('Id');

        $this->service()->answer($column, ['field' => 'feature', 'name' => 'Type zz', 'locale' => null]);

        self::assertSame([], (new SeriesRepository())->find($series)->openQuestions());

        $this->service()->revise($column, ['field' => 'category', 'name' => null, 'locale' => null]);

        self::assertSame([$family], array_map(static fn (Question $question): int => $question->id, (new SeriesRepository())->find($series)->openQuestions()), 'asked again with the category');
    }

    private function hasMap(int $series, string $column): bool
    {
        foreach ($this->proposed($series)['profile']['rules'] ?? [] as $rule) {
            if ('map' === $rule['type'] && $column === $rule['column']) {
                return true;
            }
        }

        return false;
    }

    public function testAFamilyAnsweredThenAnsweredAgainKeepsOnlyTheSecondAndCreatesNoCategory(): void
    {
        $series = $this->unknownSeries([$this->family('JET HELMETS', 'Famille', 'Casques zz > Jet zz')]);
        $question = $this->questionId($series);
        $models = new SupplierModelRepository();

        $this->service()->answer($question, ['category' => 'Casques zz > Jet zz']);
        $this->service()->revise($question, ['category' => 'Casques zz > Intégral zz']);

        $families = $this->proposed($series)['dictionaries']['families'];

        self::assertSame('Casques zz > Intégral zz', $families['JET HELMETS']);
        self::assertSame(['CASQUES JET'], array_keys($families, 'Casques zz > Jet zz', true), 'the first answer is gone from the dictionary: only the family the supplier already had keeps that category');
        self::assertCount(3, $families, 'one entry for the family, whatever the number of answers');
        self::assertSame(['JET HELMETS' => 'Casques zz > Intégral zz'], array_intersect_key($this->mapRule($series, 'Famille'), ['JET HELMETS' => true]), 'the rule that maps the column follows the dictionary');
        self::assertSame(['category' => 'Casques zz > Intégral zz'], $this->given($question));
        self::assertNull($models->findByName('Revision zz'), 'a model proposed for an unknown supplier is kept with the series until it is finished');
        self::assertSame(0, CategoryI18nQuery::create()->filterByTitle('Intégral zz')->count(), 'no category is created before the import');

        $saved = $this->service()->finish($series);

        self::assertSame('Casques zz > Intégral zz', $saved->dictionaries['families']['JET HELMETS'], 'the saved model holds the second answer');
        self::assertSame(0, CategoryI18nQuery::create()->filterByTitle('Intégral zz')->count());
    }

    /**
     * @param array<string, mixed> $first
     * @param array<string, mixed> $second
     */
    #[DataProvider('revisableAnswers')]
    public function testEveryOtherKindOfDictionaryOrColumnAnswerCanBeGivenAgainWithoutATrace(Proposal $proposal, array $first, array $second): void
    {
        // A reference is only asked for a supplier whose files have no category column
        $model = ProposalKind::Reference === $proposal->kind ? $this->saveAcmeWithoutCategoryColumn() : $this->saveAcme();
        $series = $this->knownSeries($model, [$proposal]);
        $question = $this->questionId($series);

        $this->service()->answer($question, $first);
        $afterFirst = $this->modelJson($model);

        $this->service()->revise($question, $second);
        self::assertNotSame($afterFirst, $this->modelJson($model), 'the second answer is written');
        self::assertSame($second, $this->given($question));

        $this->service()->revise($question, $first);
        self::assertSame($afterFirst, $this->modelJson($model), 'back to the first answer, the model is identical');

        $this->service()->revise($question, $first);
        self::assertSame($afterFirst, $this->modelJson($model), 'the same answer twice changes nothing');
    }

    /**
     * @return iterable<string, array{Proposal, array<string, mixed>, array<string, mixed>}>
     */
    public static function revisableAnswers(): iterable
    {
        yield 'default category' => [
            self::proposal(ProposalKind::DefaultCategory, 'default', null, ['category' => 'Casques zz']),
            ['category' => 'Casques zz'],
            ['category' => 'Gants zz'],
        ];
        yield 'default category left empty' => [
            self::proposal(ProposalKind::DefaultCategory, 'default', null, ['category' => 'Casques zz']),
            ['category' => 'Casques zz'],
            ['category' => null],
        ];
        yield 'reference' => [
            self::proposal(ProposalKind::Reference, 'HJ-1', null, ['category' => 'Casques zz > Jet zz']),
            ['category' => 'Casques zz > Jet zz'],
            ['category' => 'Gants zz > Été zz'],
        ];
        yield 'value of an attribute' => [
            self::proposal(ProposalKind::AttributeValue, 'XXXL', 'Taille', ['value' => '2XL zz'], ['attribute' => 'Taille zz']),
            ['value' => '2XL zz'],
            ['value' => 'L'],
        ];
        yield 'column to a feature' => [
            self::proposal(ProposalKind::Column, 'Matière', 'Matière', ['field' => 'feature', 'name' => 'Matière', 'locale' => 'fr_FR']),
            ['field' => 'feature', 'name' => 'Matière', 'locale' => 'fr_FR'],
            ['field' => 'title', 'name' => null, 'locale' => 'fr_FR'],
        ];
    }

    #[DataProvider('answersThatLeaveATrace')]
    public function testARuleAGroupingAndALineLeftOutAreNotGivenAgainWhateverTheAnswerWas(Proposal $proposal, bool $accepted): void
    {
        $model = $this->saveAcme();
        $series = $this->knownSeries($model, [$proposal]);
        $question = $this->questionId($series);

        $this->service()->answer($question, ['accept' => $accepted]);
        $before = $this->modelJson($model);

        try {
            $this->service()->revise($question, ['accept' => !$accepted]);
            self::fail('the revision was accepted');
        } catch (RevisionRefused $refused) {
            self::assertSame('This answer cannot be changed: a rule, a grouping or a line left out is already in the model.', $refused->getMessage());
        }

        self::assertSame($before, $this->modelJson($model), 'nothing was written');
        self::assertSame(['accept' => $accepted], $this->given($question), 'the question shows the answer that stands');
    }

    /**
     * @return iterable<string, array{Proposal, bool}>
     */
    public static function answersThatLeaveATrace(): iterable
    {
        $rule = ['type' => 'filter', 'column' => 'REF', 'notIn' => ['TOTAL'], 'reason' => 'Not an article'];

        foreach ([true, false] as $accepted) {
            $name = $accepted ? ' accepted' : ' refused';

            yield 'rule'.$name => [self::proposal(ProposalKind::Rule, '0', 'REF', ['accept' => true], ['rule' => $rule]), $accepted];
            yield 'grouping'.$name => [self::proposal(ProposalKind::Grouping, 'grouping', null, ['accept' => true], ['grouping' => ['parentColumn' => 'REF'], 'rule' => $rule]), $accepted];
            yield 'line left out'.$name => [self::proposal(ProposalKind::SkippedLine, 'TOTAL', 'REF', ['accept' => true], ['rule' => $rule]), $accepted];
        }
    }

    public function testAQuestionNotAnsweredYetIsNotRevised(): void
    {
        $model = $this->saveAcme();
        $series = $this->knownSeries($model, [$this->column('PVC', 'price')]);
        $question = $this->questionId($series);
        $before = $this->modelJson($model);

        try {
            $this->service()->revise($question, ['field' => 'price']);
            self::fail('the revision was accepted');
        } catch (RevisionRefused $refused) {
            self::assertSame('This question is not answered yet: answer it first.', $refused->getMessage());
        }

        self::assertSame($before, $this->modelJson($model));
        self::assertSame('open', AnalysisQuestionQuery::create()->findPk($question)->getStatus(), 'the question is still open');
        self::assertNull(AnalysisQuestionQuery::create()->findPk($question)->getGivenAnswer());
    }

    public function testNothingIsRevisedOnceTheSeriesIsFinished(): void
    {
        $model = $this->saveAcme();
        $series = $this->knownSeries($model, [$this->column('PVC', 'price')]);
        $question = $this->questionId($series);

        $this->service()->answer($question, ['field' => 'price', 'name' => null, 'locale' => null]);
        $this->service()->finish($series);
        $before = $this->modelJson($model);

        try {
            $this->service()->revise($question, ['field' => 'ignore']);
            self::fail('the revision was accepted');
        } catch (RevisionRefused $refused) {
            self::assertSame('The series is finished: the answers can no longer be changed.', $refused->getMessage());
        }

        self::assertSame($before, $this->modelJson($model));
        self::assertSame(['field' => 'price', 'name' => null, 'locale' => null], $this->given($question));
    }

    public function testAnAnswerThatCannotBeUsedChangesNothing(): void
    {
        $model = $this->saveAcme();
        $series = $this->knownSeries($model, [$this->family('JET HELMETS', 'Famille', 'Casques zz > Jet zz')]);
        $question = $this->questionId($series);

        $this->service()->answer($question, ['category' => 'Casques zz > Jet zz']);
        $before = $this->modelJson($model);

        foreach ([['category' => 'Promotions zz'], ['category' => ''], ['category' => null]] as $answer) {
            try {
                $this->service()->revise($question, $answer);
                self::fail('the revision was accepted');
            } catch (InvalidAnswer) {
                // expected
            }
        }

        self::assertSame($before, $this->modelJson($model));
        self::assertSame(['category' => 'Casques zz > Jet zz'], $this->given($question));
    }

    public function testAQuestionThatDoesNotExistIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->service()->revise(999999, ['field' => 'ignore']);
    }

    private function saveAcmeWithoutCategoryColumn(): SupplierModelDefinition
    {
        $data = self::acmeShopData('Reference zz');
        unset($data['profile']['columns']['Famille']);
        $data['profile']['rules'] = [];

        return (new SupplierModelRepository())->save(SupplierModelDefinition::fromArray($data));
    }

    private function service(): SeriesService
    {
        return $this->seriesService();
    }

    /**
     * @param list<Proposal> $questions
     */
    private function knownSeries(SupplierModelDefinition $model, array $questions): int
    {
        return (new SeriesRepository())->create('Revision zz', 'en_US', $model->id, null, $questions);
    }

    /**
     * A series for a supplier the module does not know: its model is proposed and kept with the series.
     *
     * @param list<Proposal> $questions
     */
    private function unknownSeries(array $questions): int
    {
        $data = self::acmeShopData('Revision zz');
        $data['profile']['columns']['Famille'] = ['field' => 'category'];

        return (new SeriesRepository())->create('Revision zz', 'en_US', null, SupplierModelDefinition::fromArray($data), $questions);
    }

    private function questionId(int $series): int
    {
        return (int) AnalysisQuestionQuery::create()->filterBySeriesId($series)->orderByPosition()->findOne()->getId();
    }

    /**
     * @return array<string, mixed>
     */
    private function given(int $question): array
    {
        return json_decode((string) AnalysisQuestionQuery::create()->findPk($question)->getGivenAnswer(), true, 16, \JSON_THROW_ON_ERROR);
    }

    private function modelJson(SupplierModelDefinition $model): string
    {
        return json_encode((new SupplierModelRepository())->find((int) $model->id)->toArray(), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE);
    }

    /**
     * @return array<string, mixed>
     */
    private function proposed(int $series): array
    {
        return (new SeriesRepository())->find($series)->proposedModel ?? [];
    }

    /**
     * @return array<string, string>
     */
    private function mapRule(int $series, string $column): array
    {
        foreach ($this->proposed($series)['profile']['rules'] as $rule) {
            if ('map' === $rule['type'] && $column === $rule['column']) {
                return $rule['values'];
            }
        }

        return [];
    }

    private function column(string $header, string $field): Proposal
    {
        return self::proposal(ProposalKind::Column, $header, $header, ['field' => $field, 'name' => null, 'locale' => null]);
    }

    private function family(string $subject, string $column, string $category): Proposal
    {
        return self::proposal(ProposalKind::Family, $subject, $column, ['category' => $category], [], true);
    }

    /**
     * @param array<string, mixed> $answer
     * @param array<string, mixed> $details
     */
    private static function proposal(ProposalKind $kind, string $subject, ?string $column, array $answer, array $details = [], bool $creates = false): Proposal
    {
        return new Proposal($kind, $subject, $column, ['%value%' => $subject], $answer, [], 0.55, 'A reason', 12, $creates, $details);
    }
}
