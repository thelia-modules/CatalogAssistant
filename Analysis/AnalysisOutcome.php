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

use CatalogAssistant\Recognition\RecognitionCandidate;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * What became of a deposit. A series is created when there are questions. Cost and requests are those of this call; appliedWithoutQuestion counts the proposals taken without a question: the ones beyond the questions of the series, taken with their best answer, and the values the AI was sure of. unmatchedValues counts the values the analysis stopped before matching: the files that hold them are not imported.
 */
#[Exclude]
final readonly class AnalysisOutcome
{
    /**
     * @param list<RecognitionCandidate>                                                              $candidates the two models to choose from when ambiguous
     * @param list<array{kind: string, name: string, column: ?string, attribute: ?string, rows: int}> $creations  what is created in the shop without a question (see Creations)
     */
    public function __construct(
        public OutcomeStatus $status,
        public ?SupplierModelDefinition $model = null,
        public ?int $seriesId = null,
        public array $candidates = [],
        public string $cost = '0',
        public int $requests = 0,
        public int $appliedWithoutQuestion = 0,
        public int $deferredReferences = 0,
        public int $deferredValues = 0,
        public array $creations = [],
        public int $unmatchedValues = 0,
    ) {
    }
}
