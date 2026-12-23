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

use CatalogAssistant\Profile\ProfileGenerator;
use CatalogAssistant\Profile\PurchasePrice;
use CatalogAssistant\Supplier\InvalidSupplierModel;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Supplier\SupplierModelRepository;
use Propel\Runtime\Propel;
use Thelia\Model\Map\ProductTableMap;

/**
 * The life of a series of questions. An answer is written in the model at once: for a model the module already
 * knows, the model is saved; for a model proposed from an unknown deposit, it is kept with the series and saved only
 * when the series is finished, so that a model that was never confirmed is never used to recognise a deposit.
 */
final readonly class SeriesService
{
    public function __construct(
        private SeriesRepository $series,
        private SupplierModelRepository $models,
        private AnswerApplier $applier,
        private MarkPlanner $planner,
        private ReviewMarkRepository $marks,
        private ProfileGenerator $profiles,
        private PurchasePrice $prices = new PurchasePrice(),
    ) {
    }

    /**
     * @param array<string, mixed> $answer the shape depends on the kind of the question, see AnswerApplier
     *
     * @throws InvalidAnswer
     * @throws \LogicException the question, or its series, is not open
     */
    public function answer(int $questionId, array $answer): void
    {
        $question = $this->series->findQuestion($questionId) ?? throw new \InvalidArgumentException('This question does not exist.');
        $asked = $this->openSeries($question->seriesId);

        $this->transactional(function () use ($asked, $questionId, $answer): void {
            // What an analysis or another answer wrote meanwhile is read under the lock, never written over
            $this->lock($asked);
            $series = $this->openSeries($asked->id);
            $question = $this->series->findQuestion($questionId) ?? throw new \InvalidArgumentException('This question does not exist.');

            if (!$question->isOpen()) {
                throw new \LogicException('This question is already answered.');
            }

            if (!\in_array($question->id, array_column($series->questions, 'id'), true)) {
                throw new \LogicException('This question is no longer asked.');
            }

            $this->store($series, $this->applier->apply($this->modelOf($series), $question->proposal, $answer));
            $this->series->markAnswered($question->id, $answer);
            $this->askAgainTheColumnsWithoutPrice($series, $question, $answer);
        });
    }

    /**
     * The values an analysis left without a match, asked to the merchant instead: nothing is asked to the AI, and the
     * import of the supplier no longer depends on it.
     *
     * @return int|null the series that asks them, null when no value was left
     */
    public function answerMyself(int $supplierModelId, string $locale): ?int
    {
        return $this->transactional(function () use ($supplierModelId, $locale): ?int {
            $this->series->lockModel($supplierModelId);
            $model = $this->models->find($supplierModelId) ?? throw new \InvalidArgumentException('This supplier model does not exist.');

            if ([] === $model->unmatched) {
                return null;
            }

            $asked = [];

            foreach ($this->series->openQuestionsOfModel($supplierModelId) as $question) {
                $asked[NewValueResolver::keyOf($question->proposal->kind, $question->proposal->column, $question->proposal->subject)] = true;
            }

            $questions = [];

            foreach ($model->awaitedUnmatched() as $entry) {
                $kind = ProposalKind::from($entry['kind']);

                if (!isset($asked[NewValueResolver::keyOf($kind, $entry['column'], $entry['value'])])) {
                    $questions[] = NewValueResolver::unansweredProposalOf(new MatchItem($kind, $entry['value'], 0, $entry['column'], $entry['attribute'], ProposalKind::Reference === $kind ? $entry['value'] : null));
                }
            }

            $seriesId = $this->series->openIdOfModel($supplierModelId);

            if (null === $seriesId && [] !== $questions) {
                $seriesId = $this->series->create($model->name, $locale, $supplierModelId, null, $questions);
            } elseif (null !== $seriesId) {
                $this->series->append($seriesId, $questions);
            }

            // A value whose column is read another way today is kept: it waits again if the column is read back
            $this->models->save($model->keepingUnmatched(static fn (array $entry): bool => !$model->awaits($entry['kind'], $entry['column'] ?? null, $entry['value'], $entry['attribute'] ?? null)
                && !$model->knows($entry['kind'], $entry['value'], $entry['attribute'] ?? null)));

            return $seriesId;
        });
    }

    /**
     * A coefficient the analysis proposed covers a column that looks like a purchase price. Refused, it leaves that column
     * with no answer about its price: its question is marked again, and asked again when it was answered.
     *
     * @param array<string, mixed> $answer
     */
    private function askAgainTheColumnsWithoutPrice(Series $series, Question $refused, array $answer): void
    {
        $rule = $refused->proposal->details['rule'] ?? null;

        if (ProposalKind::Rule !== $refused->proposal->kind || true === ($answer['accept'] ?? null) || !\is_array($rule) || PurchasePrice::COEFFICIENT !== ($rule['type'] ?? null)) {
            return;
        }

        $priced = $rule['target'] ?? $rule['column'] ?? null;

        foreach ($series->questions as $question) {
            $proposal = $question->proposal;

            if (ProposalKind::Column === $proposal->kind && $proposal->isPurchasePrice() && !$proposal->mustBeAnswered() && $priced === $proposal->column) {
                $this->series->reopen($question->id, $proposal->withoutCoefficient());
            }
        }
    }

    /**
     * Gives another answer to a question already answered, in a series still open. It is written the way an answer is, over
     * the old one: the entry of the model that the old answer set is set again (the target of a column, a category, a value),
     * and the answer shown for the question is the new one. A rule, a grouping and a line left out are refused whatever the
     * answer was: accepted, they add to the profile and a new answer would not take them back.
     *
     * @param array<string, mixed> $answer the shape depends on the kind of the question, see AnswerApplier
     *
     * @throws InvalidAnswer
     * @throws RevisionRefused
     */
    public function revise(int $questionId, array $answer): void
    {
        $question = $this->series->findQuestion($questionId) ?? throw new \InvalidArgumentException('This question does not exist.');
        $asked = $this->series->find($question->seriesId) ?? throw new \InvalidArgumentException('This series does not exist.');

        $this->transactional(function () use ($asked, $questionId, $answer): void {
            // What an analysis or another answer wrote meanwhile is read under the lock, never written over
            $this->lock($asked);
            $series = $this->series->find($asked->id) ?? throw new \InvalidArgumentException('This series does not exist.');
            $question = $this->series->findQuestion($questionId) ?? throw new \InvalidArgumentException('This question does not exist.');

            if (!$series->isOpen()) {
                throw RevisionRefused::seriesFinished();
            }

            if ($question->isOpen()) {
                throw RevisionRefused::notAnswered();
            }

            if (!$question->proposal->kind->isRevisable()) {
                throw RevisionRefused::leavesATrace();
            }

            $before = $this->modelOf($series);
            $after = $this->applier->apply($before, $question->proposal, $answer);

            if (ProposalKind::Column === $question->proposal->kind && null !== $question->proposal->column) {
                $header = $question->proposal->column;
                $this->assertValuesStillApply($before, $after, $header);
                $after = $this->withColumnInPlace($after, $before, $series, $question, $header);
            }

            $this->store($series, $after);
            $this->series->markAnswered($question->id, $answer);
        });
    }

    /**
     * The values answered for a column (a family, the value of an attribute) are a "map" rule on it: they only make sense
     * for what the column holds, so a column that carries such a rule cannot be ignored or turned into another field.
     *
     * @throws RevisionRefused
     */
    private function assertValuesStillApply(SupplierModelDefinition $before, SupplierModelDefinition $after, string $header): void
    {
        $mapped = false;

        foreach ($before->profile['rules'] ?? [] as $rule) {
            if ('map' === ($rule['type'] ?? null) && $header === ($rule['column'] ?? null) && !isset($rule['target'])) {
                $mapped = true;
            }
        }

        if ($mapped && $this->meaningOf($before, $header) !== $this->meaningOf($after, $header)) {
            throw RevisionRefused::valuesDependOnIt();
        }
    }

    /**
     * @return array{field: string, name: string|null}|null null for a column that is not read
     */
    private function meaningOf(SupplierModelDefinition $model, string $header): ?array
    {
        $target = $model->profile['columns'][$header] ?? null;

        return null === $target ? null : ['field' => (string) ($target['field'] ?? ''), 'name' => $target['name'] ?? null];
    }

    /**
     * A column read again after it was ignored goes back where its first answer had put it, so that giving that answer back
     * leaves the model as it was. An answer appends its column at the end of the columns of the model, so the columns the
     * series asked about answered are the last ones: the column goes among them, in the order of the questions, and at the
     * end when none is there.
     */
    private function withColumnInPlace(SupplierModelDefinition $after, SupplierModelDefinition $before, Series $series, Question $question, string $header): SupplierModelDefinition
    {
        $columns = $after->profile['columns'];

        if (isset($before->profile['columns'][$header]) || !isset($columns[$header])) {
            return $after;
        }

        // The order the series lists its questions in, which is the one they are answered in: not their stored position
        $positions = [];

        foreach ($series->questions as $rank => $other) {
            if (ProposalKind::Column === $other->proposal->kind && null !== $other->proposal->column) {
                $positions[$other->proposal->column] ??= $rank;
            }
        }

        $own = (int) array_search($question->id, array_column($series->questions, 'id'), true);

        $others = $columns;
        unset($others[$header]);
        $names = array_keys($others);
        $tail = \count($names);

        while ($tail > 0 && isset($positions[$names[$tail - 1]])) {
            --$tail;
        }

        $answered = array_flip(\array_slice($names, $tail));
        $placed = [];
        $inserted = false;

        foreach ($others as $name => $target) {
            if (!$inserted && isset($answered[$name]) && $positions[$name] > $own) {
                $placed[$header] = $columns[$header];
                $inserted = true;
            }

            $placed[$name] = $target;
        }

        if (!$inserted) {
            $placed[$header] = $columns[$header];
        }

        return $after->withChanges(['profile' => [...$after->profile, 'columns' => $placed]]);
    }

    /**
     * Answers with the proposed answer every open question whose certainty reaches the threshold of the model, all of them
     * or none: the series is read once under the lock and the model written once. A question that an earlier answer of the
     * block leaves with nothing to ask (its column read another way) is left as it is.
     *
     * @return int the number of questions answered
     *
     * @throws InvalidAnswer
     */
    public function acceptAllAboveThreshold(int $seriesId): int
    {
        $asked = $this->openSeries($seriesId);

        return $this->transactional(function () use ($asked): int {
            $this->lock($asked);
            $series = $this->openSeries($asked->id);
            $model = $this->modelOf($series);
            $threshold = $model->certaintyThreshold;
            $accepted = [];

            foreach ($series->openQuestions() as $question) {
                if (!$question->isAcceptableInBlock($threshold) || $question->proposal->isOvertakenBy($model)) {
                    continue;
                }

                $model = $this->applier->apply($model, $question->proposal, $question->proposal->answer);
                $accepted[] = $question;
            }

            if ([] === $accepted) {
                return 0;
            }

            foreach ($accepted as $question) {
                $this->series->markAnswered($question->id, $question->proposal->answer);
            }

            // A purchase price is listed before the rules: its column is already answered when its coefficient is refused
            foreach ($accepted as $question) {
                $this->askAgainTheColumnsWithoutPrice($series, $question, $question->proposal->answer);
            }

            $this->store($series, $model);

            return \count($accepted);
        });
    }

    /**
     * Closes the series. With $acceptUnanswered, a question still open takes its proposed answer, and a proposal under the
     * threshold of the model, or that creates something in the shop, puts the sheets it touches in review at the next
     * imports. A column that looks like a purchase
     * price is the exception: the series stays open until the merchant has answered its question, and until the final
     * model gives the column a coefficient or the answer that it is a selling price.
     *
     * @return SupplierModelDefinition the model, saved
     *
     * @throws OpenQuestionsRemain
     * @throws PurchasePriceUnanswered
     * @throws ValuesUnanswered
     * @throws InvalidSupplierModel    the model proposed for an unknown supplier cannot be imported as it stands, or its name is taken
     */
    public function finish(int $seriesId, bool $acceptUnanswered = false): SupplierModelDefinition
    {
        $series = $this->openSeries($seriesId);
        $open = $series->openQuestions();

        $this->assertMayFinish($open, $acceptUnanswered);

        return $this->transactional(function () use ($seriesId, $series, $acceptUnanswered): SupplierModelDefinition {
            // An analysis may have added questions since the series was read: they are read again under the lock
            $this->lock($series);
            $series = $this->openSeries($seriesId);
            $open = $series->openQuestions();
            $this->assertMayFinish($open, $acceptUnanswered);
            $model = $this->modelOf($series);
            $marks = $series->pendingMarks;

            foreach ($open as $question) {
                $model = $this->applier->apply($model, $question->proposal, $question->proposal->answer);
                $this->series->markAnswered($question->id, $question->proposal->answer);

                if ($question->proposal->needsReview($model->certaintyThreshold)) {
                    [$model, $mark] = $this->planner->plan($model, $question->proposal);

                    if (null !== $mark) {
                        $marks[] = $mark;
                    }
                }
            }

            $unanswered = $this->unansweredPrices($series, $model);

            if ($unanswered > 0) {
                throw new PurchasePriceUnanswered($unanswered);
            }

            if (null === $series->supplierModelId) {
                $this->profiles->generate($model);

                if (null !== $this->models->findByName($model->name)) {
                    throw new InvalidSupplierModel('A supplier model with this name already exists.');
                }
            }

            $saved = $this->models->save($model);

            foreach ($marks as $mark) {
                $this->marks->add((int) $saved->id, $mark['column'], $mark['value'], $mark['reason']);
            }

            $this->series->close($series->id, $saved->id);

            return $saved;
        });
    }

    /**
     * The columns of the final model that look like a purchase price, are read as a price, and have neither a coefficient
     * nor the answer that the price is the selling price.
     */
    private function unansweredPrices(Series $series, SupplierModelDefinition $model): int
    {
        $unanswered = 0;

        foreach ($series->questions as $question) {
            $proposal = $question->proposal;

            if (ProposalKind::Column !== $proposal->kind || !$proposal->isPurchasePrice() || null === $proposal->column) {
                continue;
            }

            $given = $question->isOpen() ? $proposal->answer : ($question->given ?? []);

            if (!$this->prices->isPriceField($model->profile['columns'][$proposal->column]['field'] ?? null)) {
                continue;
            }

            if (!$this->prices->isPriced($proposal->column, $model->profile['rules'] ?? []) && PurchasePrice::AS_IT_STANDS !== ($given['price'] ?? null)) {
                ++$unanswered;
            }
        }

        return $unanswered;
    }

    /**
     * @param list<Question> $open
     *
     * @throws OpenQuestionsRemain
     * @throws PurchasePriceUnanswered
     * @throws ValuesUnanswered
     */
    private function assertMayFinish(array $open, bool $acceptUnanswered): void
    {
        $unansweredValues = array_filter($open, static fn (Question $question): bool => $question->proposal->isUnanswered());

        if ([] !== $unansweredValues) {
            throw new ValuesUnanswered(\count($unansweredValues));
        }

        $priced = array_filter($open, static fn (Question $question): bool => $question->proposal->mustBeAnswered());

        if ([] !== $priced) {
            throw new PurchasePriceUnanswered(\count($priced));
        }

        if ([] !== $open && !$acceptUnanswered) {
            throw new OpenQuestionsRemain(\count($open));
        }
    }

    private function lock(Series $series): void
    {
        null === $series->supplierModelId ? $this->series->lockSeries($series->id) : $this->series->lockModel($series->supplierModelId);
    }

    private function openSeries(int $seriesId): Series
    {
        $series = $this->series->find($seriesId) ?? throw new \InvalidArgumentException('This series does not exist.');

        if (!$series->isOpen()) {
            throw new \LogicException('This series is closed.');
        }

        return $series;
    }

    private function modelOf(Series $series): SupplierModelDefinition
    {
        if (null !== $series->supplierModelId) {
            return $this->models->find($series->supplierModelId) ?? throw new \LogicException('The supplier model of this series no longer exists.');
        }

        return SupplierModelDefinition::fromArray($series->proposedModel ?? throw new \LogicException('This series holds no model.'));
    }

    private function store(Series $series, SupplierModelDefinition $model): void
    {
        if (null !== $series->supplierModelId) {
            $this->models->save($model);

            return;
        }

        $this->series->updateProposedModel($series->id, $model);
    }

    /**
     * @template T
     *
     * @param \Closure(): T $work
     *
     * @return T
     */
    private function transactional(\Closure $work): mixed
    {
        $connection = Propel::getConnection(ProductTableMap::DATABASE_NAME);
        $connection->beginTransaction();

        try {
            $result = $work();
            $connection->commit();

            return $result;
        } catch (\Throwable $failure) {
            $connection->rollBack();

            throw $failure;
        }
    }
}
