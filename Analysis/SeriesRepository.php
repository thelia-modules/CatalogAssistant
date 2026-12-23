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

use CatalogAssistant\Model\AnalysisQuestion;
use CatalogAssistant\Model\AnalysisQuestionQuery;
use CatalogAssistant\Model\AnalysisSeries;
use CatalogAssistant\Model\AnalysisSeriesQuery;
use CatalogAssistant\Model\Map\AnalysisQuestionTableMap;
use CatalogAssistant\Model\Map\AnalysisSeriesTableMap;
use CatalogAssistant\Model\Map\SupplierModelTableMap;
use CatalogAssistant\Recognition\DepositFile;
use CatalogAssistant\Recognition\HeaderNormalizer;
use CatalogAssistant\Recognition\SupplierRecognizer;
use CatalogAssistant\Supplier\InvalidSupplierModel;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Supplier\SupplierModelRepository;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Propel;
use Thelia\Config\DatabaseConfiguration;

final readonly class SeriesRepository
{
    /**
     * @param list<Proposal>                                              $questions    in the order they are asked
     * @param list<array{column: string, value: ?string, reason: string}> $pendingMarks
     */
    public function create(string $name, string $locale, ?int $supplierModelId, ?SupplierModelDefinition $proposedModel, array $questions, array $pendingMarks = []): int
    {
        return Atomically::run(function () use ($name, $locale, $supplierModelId, $proposedModel, $questions, $pendingMarks): int {
            $series = (new AnalysisSeries())
                ->setSupplierModelId($supplierModelId)
                ->setName($name)
                ->setLocale($locale)
                ->setStatus(Series::OPEN)
                ->setProposedModel(null === $proposedModel ? null : $this->encode($proposedModel->toArray()))
                ->setPendingMarks([] === $pendingMarks ? null : $this->encode($pendingMarks));
            $series->save();

            foreach (array_values($questions) as $position => $proposal) {
                (new AnalysisQuestion())
                    ->setSeriesId($series->getId())
                    ->setPosition($position + 1)
                    ->setKind($proposal->kind->value)
                    ->setRowsConcerned($proposal->rows)
                    ->setCertainty($proposal->certainty)
                    ->setStatus(Question::OPEN)
                    ->setProposal($this->encode($proposal->toArray()))
                    ->save();
            }

            return $series->getId();
        });
    }

    /**
     * Adds questions after the ones the series already holds.
     *
     * @param list<Proposal> $questions in the order they are asked
     */
    public function append(int $seriesId, array $questions): void
    {
        Atomically::run(function () use ($seriesId, $questions): void {
            $position = (int) (AnalysisQuestionQuery::create()->filterBySeriesId($seriesId)->withColumn('MAX(position)', 'last')->select('last')->findOne() ?? 0);

            foreach ($questions as $proposal) {
                (new AnalysisQuestion())
                    ->setSeriesId($seriesId)
                    ->setPosition(++$position)
                    ->setKind($proposal->kind->value)
                    ->setRowsConcerned($proposal->rows)
                    ->setCertainty($proposal->certainty)
                    ->setStatus(Question::OPEN)
                    ->setProposal($this->encode($proposal->toArray()))
                    ->save();
            }
        });
    }

    /**
     * Locks the row of a supplier model until the end of the transaction: the analysis, the answers and the end of a
     * series of this supplier write one after the other. To be called before anything else is read in the transaction.
     */
    public function lockModel(int $supplierModelId): void
    {
        $this->lock('catalog_assistant_supplier_model', $supplierModelId);
        SupplierModelTableMap::clearInstancePool();
        $this->forgetPooledSeries();
    }

    /**
     * The same for the series of a supplier the module does not know yet.
     */
    public function lockSeries(int $seriesId): void
    {
        $this->lock('catalog_assistant_analysis_series', $seriesId);
        $this->forgetPooledSeries();
    }

    public function __construct(
        private SupplierModelRepository $models = new SupplierModelRepository(),
        private SeriesArranger $arranger = new SeriesArranger(),
    ) {
    }

    /**
     * The questions waiting for an answer in the open series of a supplier model, the oldest series first.
     *
     * @return list<Question>
     */
    public function openQuestionsOfModel(int $supplierModelId): array
    {
        $questions = [];

        foreach (AnalysisSeriesQuery::create()->filterBySupplierModelId($supplierModelId)->filterByStatus(Series::OPEN)->orderById()->find() as $row) {
            array_push($questions, ...$this->openQuestionsOf($row));
        }

        return $questions;
    }

    /**
     * The open questions of a supplier that hold back its import: a column that looks like a purchase price and has no
     * answer, and a category or a value of an attribute, which is in no dictionary until it is answered.
     *
     * @return list<Question>
     */
    public function questionsBlockingImport(int $supplierModelId): array
    {
        return array_values(array_filter(
            $this->openQuestionsOfModel($supplierModelId),
            static fn (Question $question): bool => $question->proposal->mustBeAnswered() || $question->proposal->kind->choosesInTheShop(),
        ));
    }

    /**
     * The latest series of a model the module knows that still has a question to answer.
     */
    public function openIdOfModel(int $supplierModelId): ?int
    {
        foreach (AnalysisSeriesQuery::create()->filterBySupplierModelId($supplierModelId)->filterByStatus(Series::OPEN)->orderById(Criteria::DESC)->find() as $row) {
            if ([] !== $this->openQuestionsOf($row)) {
                return $row->getId();
            }
        }

        return null;
    }

    /**
     * The series still open for a model proposed from an unknown deposit, found by the headers of its main file, the latest one.
     *
     * @param list<DepositFile> $files the files of the deposit, with their headers
     */
    public function openIdOfProposedFiles(array $files): ?int
    {
        $normalizer = new HeaderNormalizer();
        $recognizer = new SupplierRecognizer($normalizer);
        $normalise = static function (array $headers) use ($normalizer): array {
            $set = $normalizer->normalizeAll(array_map('strval', $headers));
            sort($set);

            return $set;
        };
        $deposited = array_map(static fn (DepositFile $file): array => $normalise($file->headers), $files);

        foreach (AnalysisSeriesQuery::create()->filterBySupplierModelId(null, Criteria::ISNULL)->filterByStatus(Series::OPEN)->orderById(Criteria::DESC)->find() as $row) {
            $proposed = null === $row->getProposedModel() ? null : $this->decode($row->getProposedModel());
            $headers = $proposed['recognition']['headers'] ?? null;

            if (!\is_array($headers) || [] === $headers) {
                continue;
            }

            $model = SupplierModelDefinition::fromArray($proposed);

            // The columns every file of a group holds are too few to be found by equality: a file of anyone may hold them.
            if ($recognizer->standsForAGroup($model) ? $recognizer->holdsTheGroup($model, $files) : \in_array($normalise($headers), $deposited, true)) {
                return $row->getId();
            }
        }

        return null;
    }

    public function find(int $id): ?Series
    {
        $row = AnalysisSeriesQuery::create()->findPk($id);

        if (null === $row) {
            return null;
        }

        $questions = [];

        foreach (AnalysisQuestionQuery::create()->filterBySeriesId($id)->orderByPosition()->find() as $question) {
            $questions[] = $this->questionOf($question);
        }

        $questions = $this->stillAsked($row, $questions);
        // Read in the order of SeriesArranger, whenever each question was added. The sort keeps the stored order of equals.
        $threshold = $this->modelOf($row)?->certaintyThreshold ?? 0.8;
        usort($questions, fn (Question $left, Question $right): int => $this->arranger->compare($left->proposal, $right->proposal, $threshold));

        return new Series(
            $row->getId(),
            $row->getSupplierModelId(),
            $row->getName(),
            $row->getLocale(),
            $row->getStatus(),
            null === $row->getProposedModel() ? null : $this->decode($row->getProposedModel()),
            null === $row->getPendingMarks() ? [] : $this->decode($row->getPendingMarks()),
            $questions,
        );
    }

    public function findQuestion(int $id): ?Question
    {
        $row = AnalysisQuestionQuery::create()->findPk($id);

        return null === $row ? null : $this->questionOf($row);
    }

    /**
     * @param array<string, mixed> $given
     */
    public function markAnswered(int $questionId, array $given): void
    {
        AnalysisQuestionQuery::create()->findPk($questionId)?->setStatus(Question::ANSWERED)->setGivenAnswer($this->encode($given))->save();
    }

    /**
     * Puts a question back among the open ones, with the proposal it is now asked with.
     */
    public function reopen(int $questionId, Proposal $proposal): void
    {
        AnalysisQuestionQuery::create()->findPk($questionId)?->setStatus(Question::OPEN)->setGivenAnswer(null)->setProposal($this->encode($proposal->toArray()))->save();
    }

    public function updateProposedModel(int $seriesId, SupplierModelDefinition $model): void
    {
        AnalysisSeriesQuery::create()->findPk($seriesId)?->setProposedModel($this->encode($model->toArray()))->save();
    }

    public function close(int $seriesId, ?int $supplierModelId = null): void
    {
        $row = AnalysisSeriesQuery::create()->findPk($seriesId);

        if (null === $row) {
            return;
        }

        $row->setStatus(Series::CLOSED)->setProposedModel(null)->setPendingMarks(null);

        if (null !== $supplierModelId) {
            $row->setSupplierModelId($supplierModelId);
        }

        $row->save();
    }

    /**
     * @return list<Question>
     */
    private function openQuestionsOf(AnalysisSeries $series): array
    {
        $questions = [];

        foreach (AnalysisQuestionQuery::create()->filterBySeriesId($series->getId())->filterByStatus(Question::OPEN)->orderByPosition()->find() as $question) {
            $questions[] = $this->questionOf($question);
        }

        return $this->stillAsked($series, $questions);
    }

    /**
     * An open question about a value is no longer asked once its column was corrected into another field or ignored, one about a
     * reference once a column is read as the category. One the AI gave no usable answer for is not asked either once the value is known, or its column no longer read. It stays stored, and
     * comes back if the column is read that way again.
     *
     * @param list<Question> $questions
     *
     * @return list<Question>
     */
    private function stillAsked(AnalysisSeries $series, array $questions): array
    {
        $isOpenValue = static fn (Question $question): bool => $question->isOpen()
            && \in_array($question->proposal->kind, [ProposalKind::Family, ProposalKind::AttributeValue, ProposalKind::Reference], true);

        if ([] === array_filter($questions, $isOpenValue)) {
            return $questions;
        }

        $model = $this->modelOf($series);

        if (null === $model) {
            return $questions;
        }

        $openColumns = Series::openColumnsOf($questions);
        $ignoredColumns = array_values(array_diff(Series::answeredColumnsOf($questions), array_keys($model->profile['columns'])));

        return array_values(array_filter($questions, static function (Question $question) use ($isOpenValue, $model, $openColumns, $ignoredColumns): bool {
            $proposal = $question->proposal;

            if (!$isOpenValue($question)) {
                return true;
            }

            return $proposal->isUnanswered()
                ? $model->awaits($proposal->kind->value, $proposal->column, $proposal->subject, $proposal->details['attribute'] ?? null, $openColumns)
                : !$proposal->isOvertakenBy($model)
                    && (ProposalKind::Reference === $proposal->kind || !\in_array($proposal->column, $ignoredColumns, true));
        }));
    }

    private function modelOf(AnalysisSeries $series): ?SupplierModelDefinition
    {
        if (null !== $series->getSupplierModelId()) {
            return $this->models->find($series->getSupplierModelId());
        }

        try {
            return null === $series->getProposedModel() ? null : SupplierModelDefinition::fromArray($this->decode($series->getProposedModel()));
        } catch (InvalidSupplierModel) {
            return null;
        }
    }

    private function lock(string $table, int $id): void
    {
        $statement = Propel::getWriteConnection(DatabaseConfiguration::THELIA_CONNECTION_NAME)
            ->prepare('SELECT `id` FROM `'.$table.'` WHERE `id` = ? FOR UPDATE');
        $statement->execute([$id]);
        $statement->closeCursor();
    }

    private function forgetPooledSeries(): void
    {
        AnalysisSeriesTableMap::clearInstancePool();
        AnalysisQuestionTableMap::clearInstancePool();
    }

    private function questionOf(AnalysisQuestion $row): Question
    {
        return new Question(
            $row->getId(),
            $row->getSeriesId(),
            $row->getPosition(),
            Proposal::fromArray($this->decode($row->getProposal())),
            $row->getStatus(),
            null === $row->getGivenAnswer() ? null : $this->decode($row->getGivenAnswer()),
        );
    }

    /**
     * @param array<mixed> $value
     */
    private function encode(array $value): string
    {
        return json_encode($value, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_PRESERVE_ZERO_FRACTION | \JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * @return array<mixed>
     */
    private function decode(string $json): array
    {
        return json_decode($json, true, 64, \JSON_THROW_ON_ERROR);
    }
}
