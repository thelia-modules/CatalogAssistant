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
 * Chooses the questions of a series: the proposals that create something in the shop come first (they never pass
 * without a question while there is room), then the ones that concern the most lines. At most
 * AnalysisBounds::MAXIMUM_QUESTIONS are asked, the others are applied with their best answer.
 */
final readonly class SeriesArranger
{
    /**
     * @param list<Proposal> $proposals
     *
     * @return array{questions: list<Proposal>, overflow: list<Proposal>}
     */
    public function arrange(array $proposals, int $limit = AnalysisBounds::MAXIMUM_QUESTIONS): array
    {
        $indexed = [];

        foreach (array_values($proposals) as $position => $proposal) {
            $indexed[] = [$position, $proposal];
        }

        usort($indexed, static fn (array $left, array $right): int => $right[1]->createsSomething() <=> $left[1]->createsSomething() ?: $right[1]->rows <=> $left[1]->rows ?: $left[1]->certainty <=> $right[1]->certainty ?: $left[0] <=> $right[0]);

        $ranked = array_map(static fn (array $entry): Proposal => $entry[1], $indexed);

        return ['questions' => \array_slice($ranked, 0, $limit), 'overflow' => \array_slice($ranked, $limit)];
    }
}
