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

use CatalogAssistant\Ai\AiCallFailed;
use CatalogAssistant\Recognition\DepositFile;
use CatalogAssistant\Recognition\RecognitionStatus;
use CatalogAssistant\Recognition\SupplierRecognizer;
use CatalogAssistant\Referential\ShopReferential;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Supplier\SupplierModelRepository;

/**
 * The entry point of the analysis. A deposit of a known supplier costs no request unless its files bring values the model
 * does not know; a deposit of an unknown supplier is analysed once, and its model is proposed with a series of
 * questions. Nothing is written before every AI call of the run has answered: a refused call leaves no trace. What is
 * written (the model, its marks, the series) is written together. A deposit made while a series of its model is still open gets that series back, with the questions of its own new values
 * added to it (what the series already asks is not asked again); one made while a series of its headers is open gets that series back.
 */
final readonly class DepositAnalyzer
{
    public function __construct(
        private FileSampler $sampler,
        private SupplierModelRepository $models,
        private SupplierRecognizer $recognizer,
        private ShopReferential $referential,
        private FileAnalyzer $analyzer,
        private NewValueResolver $resolver,
        private SeriesArranger $arranger,
        private AnswerApplier $applier,
        private MarkPlanner $planner,
        private ReviewMarkRepository $marks,
        private SeriesRepository $series,
    ) {
    }

    /**
     * @param list<DepositInput> $files
     * @param list<string>       $exclusions names of shop categories never proposed, for an unknown supplier (a known one keeps its own)
     *
     * @throws AiCallFailed
     * @throws \CsvImporter\Reader\UnreadableFileException
     */
    public function analyse(string $modelName, array $files, string $locale, array $exclusions = [], ?string $reasonLocale = null): AnalysisOutcome
    {
        $descriptions = array_map(function (DepositInput $input): DepositFile {
            $read = $this->sampler->readHeaders($input);

            return new DepositFile($input->name, $read['headers'], $read['twoLines']);
        }, $files);
        $recognition = $this->recognizer->recognize($this->models->all(), $descriptions);

        if (RecognitionStatus::Ambiguous === $recognition->status) {
            return new AnalysisOutcome(OutcomeStatus::Ambiguous, null, null, $recognition->candidates);
        }

        $best = $recognition->best();

        if (null !== $best && null !== $best->modelId) {
            return $this->resolveNewValues($best->modelId, $files, $locale, $reasonLocale);
        }

        $open = $this->series->openIdOfProposedFiles($descriptions);

        if (null !== $open) {
            $proposed = $this->series->find($open)?->proposedModel;

            if (null !== $proposed) {
                return new AnalysisOutcome(OutcomeStatus::Analysed, SupplierModelDefinition::fromArray($proposed), $open);
            }
        }

        return $this->analyseUnknown($modelName, $files, $locale, $exclusions, $reasonLocale);
    }

    /**
     * The new values of the files of a deposit of a known supplier (the merchant chose it when the recognition was ambiguous).
     *
     * @param list<DepositInput> $files
     *
     * @throws AiCallFailed
     */
    public function resolveNewValues(int $modelId, array $files, string $locale, ?string $reasonLocale = null): AnalysisOutcome
    {
        $model = $this->models->find($modelId) ?? throw new \InvalidArgumentException('This supplier model does not exist.');
        $open = $this->series->openIdOfModel($modelId);
        $openQuestions = null === $open ? [] : ($this->series->find($open)?->openQuestions() ?? []);
        $asked = array_map(static fn (Question $question): string => NewValueResolver::keyOf($question->proposal->kind, $question->proposal->column, $question->proposal->subject), $openQuestions);

        $shop = new ShopIndex($this->referential->snapshot($locale), $model->categoryExclusions);

        $resolution = $this->resolver->resolve($model, $files, $shop, $locale, $asked, $reasonLocale);
        $arranged = $this->arranger->arrange($resolution->proposals, max(0, AnalysisBounds::MAXIMUM_QUESTIONS - \count($openQuestions)));

        [$updated, $marks] = $this->withMarks($this->applier->applyAll($resolution->model, $arranged['overflow']), $arranged['overflow'], $model->certaintyThreshold);

        [$updated, $seriesId] = Atomically::run(function () use ($updated, $model, $marks, $modelId, $arranged, $locale, $open): array {
            if ($updated->toArray() !== $model->toArray()) {
                $updated = $this->models->save($updated);
            }

            foreach ($marks as $mark) {
                $this->marks->add($modelId, $mark['column'], $mark['value'], $mark['reason']);
            }

            if (null !== $open) {
                [] === $arranged['questions'] || $this->series->append($open, $arranged['questions']);

                return [$updated, $open];
            }

            return [$updated, [] === $arranged['questions'] ? null : $this->series->create($model->name, $locale, $modelId, null, $arranged['questions'])];
        });

        return new AnalysisOutcome(OutcomeStatus::Recognized, $updated, $seriesId, [], $resolution->cost, $resolution->requests, \count($arranged['overflow']) + \count($resolution->applied), $resolution->deferredReferences, $resolution->deferredValues, Creations::of($arranged['overflow']));
    }

    /**
     * @param list<DepositInput> $files
     * @param list<string>       $exclusions
     *
     * @throws AiCallFailed
     */
    private function analyseUnknown(string $modelName, array $files, string $locale, array $exclusions, ?string $reasonLocale = null): AnalysisOutcome
    {
        $snapshot = $this->referential->snapshot($locale);
        $analysis = $this->analyzer->analyse($modelName, $files, $snapshot, $locale, 0.8, $exclusions, $reasonLocale);
        $shop = new ShopIndex($snapshot, $exclusions);

        $resolution = $this->resolver->resolve($analysis->candidate, $files, $shop, $locale, [], $reasonLocale);
        $arranged = $this->arranger->arrange([...$analysis->proposals, ...$resolution->proposals]);

        [$base, $marks] = $this->withMarks($this->applier->applyAll($this->applier->applyAll($analysis->skeleton, $resolution->applied), $arranged['overflow']), $arranged['overflow'], $analysis->skeleton->certaintyThreshold);

        $seriesId = $this->series->create($modelName, $locale, null, $base, $arranged['questions'], $marks);

        return new AnalysisOutcome(OutcomeStatus::Analysed, $base, $seriesId, [], bcadd($analysis->cost, $resolution->cost, 6), $analysis->attempts + $resolution->requests, \count($arranged['overflow']) + \count($resolution->applied), $resolution->deferredReferences, $resolution->deferredValues, Creations::of($arranged['overflow']));
    }

    /**
     * A proposal that goes in without a question is marked "to review" when the AI was not sure of it, and whatever its certainty
     * when it creates something in the shop (a category, a value of an attribute).
     *
     * @param list<Proposal> $overflow
     *
     * @return array{0: SupplierModelDefinition, 1: list<array{column: string, value: ?string, reason: string}>} the model, with the copies of columns the marks need, and the marks
     */
    private function withMarks(SupplierModelDefinition $model, array $overflow, float $threshold): array
    {
        $marks = [];

        foreach ($overflow as $proposal) {
            if ($proposal->certainty < $threshold || $proposal->createsSomething()) {
                [$model, $mark] = $this->planner->plan($model, $proposal);
                null === $mark || $marks[] = $mark;
            }
        }

        return [$model, $marks];
    }
}
