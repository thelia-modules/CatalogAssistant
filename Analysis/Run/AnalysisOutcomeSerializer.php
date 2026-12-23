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

namespace CatalogAssistant\Analysis\Run;

use CatalogAssistant\Analysis\AnalysisOutcome;

/**
 * The form of an analysis outcome that the run keeps and the screen reads.
 */
final readonly class AnalysisOutcomeSerializer
{
    /** Creations kept with a run: the total is kept beyond them */
    private const CREATIONS_KEPT = 1000;

    /**
     * @return array{status: string, modelId: int|null, seriesId: int|null, candidates: list<array{modelId: int|null, modelName: string, score: float}>, cost: string, requests: int, appliedWithoutQuestion: int, deferredReferences: int, deferredValues: int, creations?: list<array{kind: string, name: string, column: ?string, attribute: ?string, rows: int}>, creationsTotal?: int, unmatchedValues?: int}
     */
    public function serialize(AnalysisOutcome $outcome): array
    {
        $creations = [] === $outcome->creations ? [] : ['creations' => \array_slice($outcome->creations, 0, self::CREATIONS_KEPT), 'creationsTotal' => \count($outcome->creations)];

        $unmatched = 0 === $outcome->unmatchedValues ? [] : ['unmatchedValues' => $outcome->unmatchedValues];

        return $creations + $unmatched + [
            'status' => $outcome->status->value,
            'modelId' => $outcome->model?->id,
            'seriesId' => $outcome->seriesId,
            'candidates' => array_map(
                static fn ($candidate): array => ['modelId' => $candidate->modelId, 'modelName' => $candidate->modelName, 'score' => $candidate->score],
                $outcome->candidates,
            ),
            'cost' => $outcome->cost,
            'requests' => $outcome->requests,
            'appliedWithoutQuestion' => $outcome->appliedWithoutQuestion,
            'deferredReferences' => $outcome->deferredReferences,
            'deferredValues' => $outcome->deferredValues,
        ];
    }
}
