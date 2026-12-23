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
    private function proposal(int $number, int $rows, float $certainty = 0.5): Proposal
    {
        return new Proposal(ProposalKind::Family, 'FAMILY '.$number, 'Famille', [], ['category' => 'Casques'], [], $certainty, 'Reason', $rows);
    }

    public function testAtMostTwentyQuestionsAreAskedTheOnesThatConcernTheMostLines(): void
    {
        $proposals = array_map(fn (int $number): Proposal => $this->proposal($number, $number), range(1, 25));

        $arranged = (new SeriesArranger())->arrange($proposals);

        self::assertCount(20, $arranged['questions']);
        self::assertCount(5, $arranged['overflow']);
        self::assertSame(range(25, 6), array_map(static fn (Proposal $proposal): int => $proposal->rows, $arranged['questions']));
        self::assertSame(range(5, 1), array_map(static fn (Proposal $proposal): int => $proposal->rows, $arranged['overflow']));
    }

    public function testTwoProposalsOfTheSameWeightKeepTheLessCertainFirstThenTheirOrder(): void
    {
        $arranged = (new SeriesArranger())->arrange([$this->proposal(1, 5, 0.9), $this->proposal(2, 5, 0.4), $this->proposal(3, 5, 0.4)]);

        self::assertSame(['FAMILY 2', 'FAMILY 3', 'FAMILY 1'], array_map(static fn (Proposal $proposal): string => $proposal->subject, $arranged['questions']));
    }

    public function testASeriesUnderTheLimitHasNoOverflow(): void
    {
        $arranged = (new SeriesArranger())->arrange([$this->proposal(1, 3)]);

        self::assertCount(1, $arranged['questions']);
        self::assertSame([], $arranged['overflow']);
    }

    public function testAProposalThatCreatesSomethingIsAskedBeforeTheOthersWhateverItsWeight(): void
    {
        $proposals = array_map(fn (int $number): Proposal => $this->proposal($number, 100 - $number), range(1, 25));
        $category = new Proposal(ProposalKind::Family, 'NEW FAMILY', 'Famille', [], ['category' => 'Casques > Trial'], [], 0.9, 'Reason', 1, true);
        $value = new Proposal(ProposalKind::AttributeValue, '3XL', 'Taille', [], ['value' => '3XL'], [], 0.95, 'Reason', 1, false, ['attribute' => 'Taille', 'isNew' => true]);

        $arranged = (new SeriesArranger())->arrange([...$proposals, $category, $value]);
        $asked = array_map(static fn (Proposal $proposal): string => $proposal->subject, $arranged['questions']);

        self::assertCount(20, $arranged['questions']);
        self::assertSame(['NEW FAMILY', '3XL'], \array_slice($asked, 0, 2));
        self::assertSame(['FAMILY 1', 'FAMILY 18'], [$asked[2], $asked[19]]);
        self::assertSame(['FAMILY 19', 'FAMILY 25'], [$arranged['overflow'][0]->subject, $arranged['overflow'][6]->subject]);
    }

    public function testWhatCreatesNothingKeepsTheOrderByLines(): void
    {
        $value = new Proposal(ProposalKind::AttributeValue, 'XXL', 'Taille', [], ['value' => '2XL'], [], 0.5, 'Reason', 1, false, ['attribute' => 'Taille', 'isNew' => false]);

        $arranged = (new SeriesArranger())->arrange([$value, $this->proposal(1, 9)]);

        self::assertSame(['FAMILY 1', 'XXL'], array_map(static fn (Proposal $proposal): string => $proposal->subject, $arranged['questions']));
    }

    public function testAValueWithoutAnAnswerTakesNoneOfThePlaces(): void
    {
        $unanswered = array_map(static fn (int $number): Proposal => new Proposal(ProposalKind::Family, 'LOST '.$number, 'Famille', [], ['category' => ''], [], 0.0, Proposal::UNANSWERED_REASON, 90, false, [Proposal::UNANSWERED => true]), range(1, 5));
        $doubtful = array_map(fn (int $number): Proposal => $this->proposal($number, 1, 0.4), range(1, 22));

        $arranged = (new SeriesArranger())->arrange([...$unanswered, ...$doubtful]);

        self::assertCount(25, $arranged['questions']);
        self::assertCount(2, $arranged['overflow']);
    }
}
