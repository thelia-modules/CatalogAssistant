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
 * added to it (what the series already asks is not asked again, except the values the AI gave no usable answer for: the merchant
 * started the analysis, they are matched again); one made while a series of its headers is open gets that series back, and only
 * those values of it are matched again. No lock is held while the AI answers: what it answered is written on the model and the
 * series as they are then, read again under a lock.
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
                return $this->askAgain($open, SupplierModelDefinition::fromArray($proposed), $locale, $reasonLocale);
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
        // Read without a lock, only to know what not to ask
        $waiting = $this->series->openQuestionsOfModel($modelId);
        $asked = array_map(self::keyOfQuestion(...), $waiting);
        $again = $this->unansweredItems($waiting);
        $shop = new ShopIndex($this->referential->snapshot($locale), $model->categoryExclusions);

        $resolution = $this->resolver->resolve($model, $files, $shop, $locale, $asked, $reasonLocale, $again);

        [$updated, $seriesId, $applied, $overflow] = Atomically::run(function () use ($modelId, $resolution, $again, $locale): array {
            $this->series->lockModel($modelId);
            $model = $this->models->find($modelId) ?? throw new \InvalidArgumentException('This supplier model does not exist.');
            $open = $this->series->openIdOfModel($modelId);
            $current = [];

            foreach ($this->series->openQuestionsOfModel($modelId) as $question) {
                $current[self::keyOfQuestion($question)] = $question;
            }

            [$applied, $new] = $this->sortAgainstQuestions($model, $resolution, $current, $again);
            $taken = null === $open ? [] : array_filter($this->series->find($open)?->openQuestions() ?? [], static fn (Question $question): bool => !$question->proposal->isUnanswered());
            $arranged = $this->arranger->arrange($new, max(0, AnalysisBounds::MAXIMUM_QUESTIONS - \count($taken)));

            [$updated, $marks] = $this->withMarks($this->applier->applyAll($this->applier->applyAll($model, $applied), $arranged['overflow']), $arranged['overflow'], $model->certaintyThreshold);
            // A value that has its question waits there, not among the values left without a match
            $asked = $current + array_flip(array_map(static fn (Proposal $proposal): string => NewValueResolver::keyOf($proposal->kind, $proposal->column, $proposal->subject), $arranged['questions']));
            $updated = $updated->withUnmatched($resolution->left)->keepingUnmatched(static fn (array $entry): bool => !isset($asked[NewValueResolver::keyOf(ProposalKind::from($entry['kind']), $entry['column'], $entry['value'])]));

            if ($updated->toArray() !== $model->toArray()) {
                $updated = $this->models->save($updated);
            }

            foreach ($marks as $mark) {
                $this->marks->add($modelId, $mark['column'], $mark['value'], $mark['reason']);
            }

            if (null !== $open) {
                [] === $arranged['questions'] || $this->series->append($open, $arranged['questions']);
            } elseif ([] !== $arranged['questions']) {
                $open = $this->series->create($model->name, $locale, $modelId, null, $arranged['questions']);
            }

            return [$updated, $open, $applied, $arranged['overflow']];
        });

        return new AnalysisOutcome(OutcomeStatus::Recognized, $updated, $seriesId, [], $resolution->cost, $resolution->requests, \count($overflow) + \count($applied), $resolution->deferredReferences, $resolution->deferredValues, Creations::of($overflow), \count($resolution->left));
    }

    /**
     * The open series of a supplier the module does not know yet: only the values the AI gave no usable answer for are matched again.
     *
     * @throws AiCallFailed
     */
    private function askAgain(int $seriesId, SupplierModelDefinition $model, string $locale, ?string $reasonLocale): AnalysisOutcome
    {
        $asked = $this->series->find($seriesId);
        $again = $this->unansweredItems($asked?->openQuestions() ?? []);
        $openColumns = $asked?->openColumns() ?? [];

        if ([] === $again) {
            return new AnalysisOutcome(OutcomeStatus::Analysed, $model, $seriesId, unmatchedValues: \count($model->awaitedUnmatched($openColumns)));
        }

        $shop = new ShopIndex($this->referential->snapshot($locale), $model->categoryExclusions);
        $resolution = $this->resolver->resolve($model, [], $shop, $locale, [], $reasonLocale, $again);

        [$updated, $applied] = Atomically::run(function () use ($seriesId, $model, $resolution, $again): array {
            $this->series->lockSeries($seriesId);
            $series = $this->series->find($seriesId);

            // Finished while the AI answered: the merchant has answered everything himself
            if (null === $series || !$series->isOpen() || null === $series->proposedModel) {
                return [$model, []];
            }

            $stored = SupplierModelDefinition::fromArray($series->proposedModel);
            $current = [];

            foreach ($series->openQuestions() as $question) {
                $current[self::keyOfQuestion($question)] = $question;
            }

            [$applied] = $this->sortAgainstQuestions($stored, $resolution, $current, $again);
            $updated = $this->applier->applyAll($stored, $applied);

            if ($updated->toArray() !== $stored->toArray()) {
                $this->series->updateProposedModel($seriesId, $updated);
            }

            return [$updated, $applied];
        });

        return new AnalysisOutcome(OutcomeStatus::Analysed, $updated, $seriesId, [], $resolution->cost, $resolution->requests, \count($applied), unmatchedValues: \count($updated->awaitedUnmatched($openColumns)));
    }

    /**
     * What the AI answered, set against the questions as they are when it is written. A value asked again changes its own
     * question, and only while that one still has no answer: what the merchant answered meanwhile stands. A value another
     * analysis asked or settled meanwhile is left alone.
     *
     * @param array<string, Question> $current the open questions, by the key of their value
     * @param list<MatchItem>         $again
     *
     * @return array{0: list<Proposal>, 1: list<Proposal>} the matches to write in the dictionaries, and the new questions
     */
    private function sortAgainstQuestions(SupplierModelDefinition $model, ValueResolution $resolution, array $current, array $again): array
    {
        $askedAgain = array_flip(array_map(static fn (MatchItem $item): string => NewValueResolver::keyOf($item->kind, $item->column, $item->value), $again));
        $applied = [];
        $new = [];

        foreach ([[$resolution->applied, true], [$resolution->proposals, false]] as [$proposals, $sure]) {
            foreach ($proposals as $proposal) {
                $key = NewValueResolver::keyOf($proposal->kind, $proposal->column, $proposal->subject);
                $question = $current[$key] ?? null;

                if (isset($askedAgain[$key])) {
                    if (null === $question || !$question->proposal->isUnanswered() || $proposal->isUnanswered()) {
                        continue;
                    }

                    if ($sure) {
                        $applied[] = $proposal;
                        $this->series->markAnswered($question->id, $proposal->answer);
                    } else {
                        $this->series->reopen($question->id, $proposal);
                    }
                } elseif (null === $question && !$model->knows($proposal->kind->value, $proposal->subject, $proposal->details['attribute'] ?? null)) {
                    $sure ? $applied[] = $proposal : $new[] = $proposal;
                }
            }
        }

        return [$applied, $new];
    }

    /**
     * @param list<Question> $questions
     *
     * @return list<MatchItem> the values among them the AI gave no usable answer for
     */
    private function unansweredItems(array $questions): array
    {
        return array_values(array_map(
            static fn (Question $question): MatchItem => NewValueResolver::itemOf($question->proposal),
            array_filter($questions, static fn (Question $question): bool => $question->proposal->isUnanswered()),
        ));
    }

    private static function keyOfQuestion(Question $question): string
    {
        return NewValueResolver::keyOf($question->proposal->kind, $question->proposal->column, $question->proposal->subject);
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
        $base = $base->withUnmatched($resolution->left);

        $seriesId = $this->series->create($modelName, $locale, null, $base, $arranged['questions'], $marks);

        return new AnalysisOutcome(OutcomeStatus::Analysed, $base, $seriesId, [], bcadd($analysis->cost, $resolution->cost, 6), $analysis->attempts + $resolution->requests, \count($arranged['overflow']) + \count($resolution->applied), $resolution->deferredReferences, $resolution->deferredValues, Creations::of($arranged['overflow']), \count($resolution->left));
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
