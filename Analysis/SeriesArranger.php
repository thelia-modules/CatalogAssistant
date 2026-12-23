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

namespace CatalogAssistant\Analysis;

/**
 * Chooses the questions of a series and the order they are listed in: the columns, the rules, the grouping and the lines to
 * leave out, a purchase price first; then the values the AI gave no usable answer for, the categories and values that
 * create something in the shop, the ones the AI is not sure of, and the others. Inside each, the doubtful ones first, then
 * the ones that concern the most lines. A series is read in this order too, whenever its questions were added.
 *
 * A category or a value that creates something, or that the AI is not sure of, is always asked, whatever their number (see
 * Proposal::isAlwaysAsked), and so is a proposal the merchant must answer (see Proposal::mustBeAnswered). The other
 * proposals share AnalysisBounds::MAXIMUM_QUESTIONS places: the columns and the rules take them first, then the categories
 * and values of the shop the AI is sure of. Those left without a place are applied with their answer.
 */
final readonly class SeriesArranger
{
    /**
     * @param list<Proposal> $proposals
     *
     * @return array{questions: list<Proposal>, overflow: list<Proposal>}
     */
    public function arrange(array $proposals, float $certaintyThreshold, int $limit = AnalysisBounds::MAXIMUM_QUESTIONS): array
    {
        $ranked = array_values($proposals);
        usort($ranked, fn (Proposal $left, Proposal $right): int => $this->compare($left, $right, $certaintyThreshold));
        $asked = [];
        $places = $limit;

        foreach ($ranked as $rank => $proposal) {
            if ($proposal->isAlwaysAsked($certaintyThreshold)) {
                $asked[$rank] = true;
            } elseif ($places > 0) {
                $asked[$rank] = true;
                --$places;
            } elseif ($proposal->mustBeAnswered()) {
                $asked[$rank] = true;
            }
        }

        return [
            'questions' => array_values(array_intersect_key($ranked, $asked)),
            'overflow' => array_values(array_diff_key($ranked, $asked)),
        ];
    }

    /**
     * Which of two questions is listed first; 0 leaves them in the order they were added in.
     */
    public function compare(Proposal $left, Proposal $right, float $certaintyThreshold): int
    {
        return $this->group($left, $certaintyThreshold) <=> $this->group($right, $certaintyThreshold)
            ?: $right->isDoubtful($certaintyThreshold) <=> $left->isDoubtful($certaintyThreshold)
            ?: $right->rows <=> $left->rows
            ?: $left->certainty <=> $right->certainty;
    }

    private function group(Proposal $proposal, float $certaintyThreshold): int
    {
        return match (true) {
            !$proposal->kind->choosesInTheShop() => $proposal->isPurchasePrice() ? 0 : 1,
            $proposal->isUnanswered() => 2,
            $proposal->createsSomething() => 3,
            $proposal->isDoubtful($certaintyThreshold) => 4,
            default => 5,
        };
    }
}
