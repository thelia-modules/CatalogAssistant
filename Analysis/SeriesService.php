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
        $series = $this->openSeries($question->seriesId);

        if (!$question->isOpen()) {
            throw new \LogicException('This question is already answered.');
        }

        $this->transactional(function () use ($series, $question, $answer): void {
            $this->store($series, $this->applier->apply($this->modelOf($series), $question->proposal, $answer));
            $this->series->markAnswered($question->id, $answer);
        });
    }

    /**
     * Answers with the proposed answer every open question whose certainty reaches the threshold of the model.
     *
     * @return int the number of questions answered
     */
    public function acceptAllAboveThreshold(int $seriesId): int
    {
        $series = $this->openSeries($seriesId);
        $threshold = $this->modelOf($series)->certaintyThreshold;
        $accepted = 0;

        foreach ($series->openQuestions() as $question) {
            if ($question->isAcceptableInBlock($threshold)) {
                $this->answer($question->id, $question->proposal->answer);
                ++$accepted;
            }
        }

        return $accepted;
    }

    /**
     * Closes the series. With $acceptUnanswered, a question still open takes its proposed answer, and a proposal under the
     * threshold of the model puts the sheets it touches in review at the next imports.
     *
     * @return SupplierModelDefinition the model, saved
     *
     * @throws OpenQuestionsRemain
     * @throws InvalidSupplierModel the model proposed for an unknown supplier cannot be imported as it stands, or its name is taken
     */
    public function finish(int $seriesId, bool $acceptUnanswered = false): SupplierModelDefinition
    {
        $series = $this->openSeries($seriesId);
        $open = $series->openQuestions();

        if ([] !== $open && !$acceptUnanswered) {
            throw new OpenQuestionsRemain(\count($open));
        }

        return $this->transactional(function () use ($series, $open): SupplierModelDefinition {
            $model = $this->modelOf($series);
            $marks = $series->pendingMarks;

            foreach ($open as $question) {
                $model = $this->applier->apply($model, $question->proposal, $question->proposal->answer);
                $this->series->markAnswered($question->id, $question->proposal->answer);

                if ($question->proposal->certainty < $model->certaintyThreshold) {
                    [$model, $mark] = $this->planner->plan($model, $question->proposal);

                    if (null !== $mark) {
                        $marks[] = $mark;
                    }
                }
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
