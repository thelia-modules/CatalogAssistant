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

namespace CatalogAssistant\Tests\Unit\Analysis;

use CatalogAssistant\Analysis\Proposal;
use CatalogAssistant\Analysis\ProposalKind;
use CatalogAssistant\Analysis\SeriesArranger;
use PHPUnit\Framework\TestCase;

final class SeriesArrangerTest extends TestCase
{
    private function proposal(int $number, int $rows, float $certainty = 0.9): Proposal
    {
        return new Proposal(ProposalKind::Family, 'FAMILY '.$number, 'Famille', [], ['category' => 'Casques'], [], $certainty, 'Reason', $rows);
    }

    public function testAtMostTwentyQuestionsAreAskedTheOnesThatConcernTheMostLines(): void
    {
        $proposals = array_map(fn (int $number): Proposal => $this->proposal($number, $number), range(1, 25));

        $arranged = (new SeriesArranger())->arrange($proposals, 0.8);

        self::assertCount(20, $arranged['questions']);
        self::assertCount(5, $arranged['overflow']);
        self::assertSame(range(25, 6), array_map(static fn (Proposal $proposal): int => $proposal->rows, $arranged['questions']));
        self::assertSame(range(5, 1), array_map(static fn (Proposal $proposal): int => $proposal->rows, $arranged['overflow']));
    }

    public function testTwoProposalsOfTheSameWeightKeepTheLessCertainFirstThenTheirOrder(): void
    {
        $arranged = (new SeriesArranger())->arrange([$this->proposal(1, 5), $this->proposal(2, 5, 0.4), $this->proposal(3, 5, 0.4)], 0.8);

        self::assertSame(['FAMILY 2', 'FAMILY 3', 'FAMILY 1'], array_map(static fn (Proposal $proposal): string => $proposal->subject, $arranged['questions']));
    }

    public function testASeriesUnderTheLimitHasNoOverflow(): void
    {
        $arranged = (new SeriesArranger())->arrange([$this->proposal(1, 3)], 0.8);

        self::assertCount(1, $arranged['questions']);
        self::assertSame([], $arranged['overflow']);
    }

    public function testWhatCreatesSomethingTakesNoneOfThePlacesAndIsListedBeforeTheOtherValues(): void
    {
        $proposals = array_map(fn (int $number): Proposal => $this->proposal($number, 100 - $number), range(1, 25));
        $category = new Proposal(ProposalKind::Family, 'NEW FAMILY', 'Famille', [], ['category' => 'Casques > Trial'], [], 0.9, 'Reason', 1, true);
        $value = new Proposal(ProposalKind::AttributeValue, '3XL', 'Taille', [], ['value' => '3XL'], [], 0.95, 'Reason', 1, false, ['attribute' => 'Taille', 'isNew' => true]);

        $arranged = (new SeriesArranger())->arrange([...$proposals, $category, $value], 0.8);
        $asked = array_map(static fn (Proposal $proposal): string => $proposal->subject, $arranged['questions']);

        self::assertCount(22, $arranged['questions']);
        self::assertSame(['NEW FAMILY', '3XL'], \array_slice($asked, 0, 2));
        self::assertSame(['FAMILY 1', 'FAMILY 20'], [$asked[2], $asked[21]]);
        self::assertSame(['FAMILY 21', 'FAMILY 25'], [$arranged['overflow'][0]->subject, $arranged['overflow'][4]->subject]);
    }

    public function testTheQuestionsAreListedColumnsFirstThenByWhatIsAtStake(): void
    {
        $sure = $this->proposal(1, 900, 0.9);
        $doubtful = $this->proposal(2, 800, 0.3);
        $creating = new Proposal(ProposalKind::Family, 'NEW', 'Famille', [], ['category' => 'Casques > Trial'], [], 0.9, 'Reason', 700, true);
        $unanswered = new Proposal(ProposalKind::Family, 'LOST', 'Famille', [], ['category' => ''], [], 0.0, Proposal::UNANSWERED_REASON, 600, false, [Proposal::UNANSWERED => true]);
        $rule = new Proposal(ProposalKind::Rule, '0', 'Prix', [], ['accept' => true], [], 0.9, 'Reason', 2);
        $grouping = new Proposal(ProposalKind::Grouping, 'grouping', null, [], ['accept' => true], [], 0.9, 'Reason', 4);
        $skipped = new Proposal(ProposalKind::SkippedLine, 'TOTAL', 'REF', [], ['accept' => true], [], 0.9, 'Reason', 3);
        $column = $this->column(1);
        $price = new Proposal(ProposalKind::Column, 'Prix achat', 'Prix achat', [], ['field' => 'price'], [], 0.9, 'Reason', 1, false, [Proposal::PURCHASE_PRICE => true]);

        $arranged = (new SeriesArranger())->arrange([$sure, $doubtful, $creating, $unanswered, $rule, $grouping, $skipped, $column, $price], 0.8);

        self::assertSame([$price, $column, $grouping, $skipped, $rule, $unanswered, $creating, $doubtful, $sure], $arranged['questions']);
    }

    public function testWhatCreatesNothingKeepsTheOrderByLines(): void
    {
        $value = new Proposal(ProposalKind::AttributeValue, 'XXL', 'Taille', [], ['value' => '2XL'], [], 0.9, 'Reason', 1, false, ['attribute' => 'Taille', 'isNew' => false]);

        $arranged = (new SeriesArranger())->arrange([$value, $this->proposal(1, 9)], 0.8);

        self::assertSame(['FAMILY 1', 'XXL'], array_map(static fn (Proposal $proposal): string => $proposal->subject, $arranged['questions']));
    }

    public function testAValueWithoutAnAnswerTakesNoneOfThePlaces(): void
    {
        $unanswered = array_map(static fn (int $number): Proposal => new Proposal(ProposalKind::Family, 'LOST '.$number, 'Famille', [], ['category' => ''], [], 0.0, Proposal::UNANSWERED_REASON, 90, false, [Proposal::UNANSWERED => true]), range(1, 5));
        $columns = array_map(fn (int $number): Proposal => $this->column($number), range(1, 22));

        $arranged = (new SeriesArranger())->arrange([...$unanswered, ...$columns], 0.8);

        self::assertCount(25, $arranged['questions']);
        self::assertCount(2, $arranged['overflow']);
    }

    public function testACategoryTheAiIsNotSureOfIsAskedBeyondTheTwentyPlaces(): void
    {
        $columns = array_map(fn (int $number): Proposal => $this->column($number), range(1, 20));
        $doubtful = array_map(fn (int $number): Proposal => $this->proposal($number, 1, 0.3), range(1, 12));
        $sure = array_map(fn (int $number): Proposal => $this->proposal($number, 500, 0.9), range(13, 18));

        $arranged = (new SeriesArranger())->arrange([...$sure, ...$doubtful, ...$columns], 0.8);

        self::assertSame([...$columns, ...$doubtful], $arranged['questions']);
        self::assertSame($sure, $arranged['overflow'], 'the sure ones are applied: the columns took every place');
    }

    public function testColumnsKeepTheirPlacesWhateverTheNumberOfDoubtfulValues(): void
    {
        $columns = array_map(fn (int $number): Proposal => $this->column($number), range(1, 25));
        $values = array_map(static fn (int $number): Proposal => new Proposal(ProposalKind::AttributeValue, 'V'.$number, 'Taille', [], ['value' => 'M'], [], 0.79, 'Reason', 1, false, ['attribute' => 'Taille', 'isNew' => false]), range(1, 30));

        $arranged = (new SeriesArranger())->arrange([...$columns, ...$values], 0.8);

        self::assertCount(50, $arranged['questions']);
        self::assertSame(\array_slice($columns, 20), $arranged['overflow']);
    }

    public function testTheDoubtfulAndTheCreatingOnesTakeNoPlaceFromTheSureOnes(): void
    {
        $doubtful = array_map(fn (int $number): Proposal => $this->proposal($number, 1, 0.3), range(1, 30));
        $sure = array_map(fn (int $number): Proposal => $this->proposal($number, 5, 0.8), range(31, 52));

        $arranged = (new SeriesArranger())->arrange([...$sure, ...$doubtful], 0.8);

        self::assertCount(50, $arranged['questions']);
        self::assertSame(\array_slice($sure, 20), $arranged['overflow'], 'a certainty at the threshold is sure');
    }

    public function testADoubtfulReferenceOrDefaultCategoryIsAskedEvenWithoutAnyPlaceButNotADoubtfulColumn(): void
    {
        $reference = new Proposal(ProposalKind::Reference, 'HJ-1', null, [], ['category' => 'Casques'], [], 0.3, 'Reason', 1);
        $default = new Proposal(ProposalKind::DefaultCategory, 'default', null, [], ['category' => 'Casques'], [], 0.3, 'Reason', 90);
        $column = $this->column(1);

        $arranged = (new SeriesArranger())->arrange([$reference, $column, $default], 0.8, 0);

        self::assertSame([$default, $reference], $arranged['questions']);
        self::assertSame([$column], $arranged['overflow']);
    }

    private function column(int $number): Proposal
    {
        return new Proposal(ProposalKind::Column, 'Column '.$number, 'Column '.$number, [], ['field' => 'ignore'], [], 0.6, 'Reason', 30);
    }
}
