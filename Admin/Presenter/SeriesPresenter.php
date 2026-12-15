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

namespace CatalogAssistant\Admin\Presenter;

use CatalogAssistant\Analysis\FileSampler;
use CatalogAssistant\Analysis\ProposalKind;
use CatalogAssistant\Analysis\Question;
use CatalogAssistant\Analysis\Series;
use CatalogAssistant\Analysis\SeriesRepository;
use CatalogAssistant\Deposit\Deposit;
use CatalogAssistant\Deposit\SeriesDeposits;
use CatalogAssistant\Supplier\InvalidSupplierModel;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CsvImporter\Mapping\CatalogField;
use CsvImporter\Reader\UnreadableFileException;

/**
 * What the page of a series shows: the table column of the file, field of the catalog, three values of the file, then the
 * questions. Reading it calls no AI and writes nothing.
 */
final readonly class SeriesPresenter
{
    /**
     * A workbook bigger than this is not opened to show examples: opening one reads all of its sheet.
     */
    public const SAMPLE_LIMIT_BYTES = 50 * 1024 * 1024;

    /**
     * The examples come from the first lines of each file: a page of a big file reads no more than these.
     */
    public const SAMPLE_ROWS = 200;

    private const EXAMPLES = 3;

    public function __construct(
        private SeriesRepository $series,
        private SupplierModelRepository $models,
        private SeriesDeposits $deposits,
        private FileSampler $sampler,
    ) {
    }

    /**
     * @return array<string, mixed>|null null when there is no such series
     */
    public function show(int $seriesId): ?array
    {
        $series = $this->series->find($seriesId);

        if (!$series instanceof Series) {
            return null;
        }

        $model = $this->modelOf($series);
        $deposit = $this->deposits->depositOf($seriesId);
        $threshold = $model?->certaintyThreshold ?? 0.8;
        $open = array_map(fn (Question $question): array => $this->question($question, $threshold), $series->openQuestions());
        $answered = array_map(fn (Question $question): array => $this->question($question, $threshold), array_values(array_filter($series->questions, static fn (Question $question): bool => !$question->isOpen())));

        return [
            'series' => $series,
            'model' => $model,
            'model_id' => $series->supplierModelId,
            'deposit' => $deposit,
            'columns' => $this->columns($model, $deposit, $series->openQuestions()),
            'open_questions' => $open,
            'answered_questions' => $answered,
            'blockwise' => \count(array_filter($open, static fn (array $question): bool => $question['above_threshold'])),
            'threshold_percent' => (int) round($threshold * 100),
            'fields' => array_map(static fn (CatalogField $field): string => $field->value, CatalogField::cases()),
        ];
    }

    private function modelOf(Series $series): ?SupplierModelDefinition
    {
        if (null !== $series->supplierModelId) {
            return $this->models->find($series->supplierModelId);
        }

        try {
            return null === $series->proposedModel ? null : SupplierModelDefinition::fromArray($series->proposedModel);
        } catch (InvalidSupplierModel) {
            return null;
        }
    }

    /**
     * @param list<Question> $openQuestions
     *
     * @return list<array{header: string, field: ?string, name: ?string, locale: ?string, proposed: bool, examples: list<string>}>
     */
    private function columns(?SupplierModelDefinition $model, ?Deposit $deposit, array $openQuestions): array
    {
        $proposals = [];

        foreach ($openQuestions as $question) {
            if (ProposalKind::Column === $question->proposal->kind && null !== $question->proposal->column) {
                $proposals[$question->proposal->column] = $question->proposal->answer;
            }
        }

        $headers = [];
        $examples = [];

        foreach (null === $deposit ? [] : $deposit->inputs() as $input) {
            if (!is_file($input->path) || (str_ends_with(strtolower($input->path), '.xlsx') && filesize($input->path) > self::SAMPLE_LIMIT_BYTES)) {
                continue;
            }

            try {
                $sample = $this->sampler->sample($input, null, $model?->decimalSeparator, self::SAMPLE_ROWS);
            } catch (UnreadableFileException) {
                continue;
            }

            foreach ($sample->headers as $header) {
                $headers[$header] = $header;
            }

            foreach ($sample->rows as $row) {
                foreach ($row['cells'] as $header => $value) {
                    $value = trim($value);
                    $known = $examples[(string) $header] ?? [];

                    if ('' !== $value && \count($known) < self::EXAMPLES && !\in_array($value, $known, true)) {
                        $examples[(string) $header][] = $value;
                    }
                }
            }
        }

        $profile = $model?->profile['columns'] ?? [];

        foreach ([...array_keys($profile), ...array_keys($proposals)] as $header) {
            $headers[(string) $header] ??= (string) $header;
        }

        $rows = [];

        foreach (array_values($headers) as $header) {
            $proposed = isset($proposals[$header]) && 'ignore' !== ($proposals[$header]['field'] ?? null);
            $target = $proposed ? $proposals[$header] : ($profile[$header] ?? null);

            $rows[] = [
                'header' => $header,
                'field' => \is_array($target) ? (string) ($target['field'] ?? '') : null,
                'name' => \is_array($target) && isset($target['name']) ? (string) $target['name'] : null,
                'locale' => \is_array($target) && isset($target['locale']) ? (string) $target['locale'] : null,
                'proposed' => $proposed,
                'examples' => $examples[$header] ?? [],
            ];
        }

        return $rows;
    }

    /**
     * @return array<string, mixed>
     */
    private function question(Question $question, float $threshold): array
    {
        $proposal = $question->proposal;

        return [
            'id' => $question->id,
            'position' => $question->position,
            'kind' => $proposal->kind->value,
            'form' => match ($proposal->kind) {
                ProposalKind::Column => 'column',
                ProposalKind::Rule, ProposalKind::Grouping, ProposalKind::SkippedLine => 'accept',
                ProposalKind::DefaultCategory, ProposalKind::Family, ProposalKind::Reference => 'category',
                ProposalKind::AttributeValue => 'value',
            },
            'label' => $proposal->label(),
            'parameters' => $proposal->parameters,
            'certainty_percent' => (int) round($proposal->certainty * 100),
            'above_threshold' => $question->isAcceptableInBlock($threshold),
            'rows' => $proposal->rows,
            'reason' => $proposal->reason,
            'creates' => $proposal->createsSomething(),
            'answer' => $proposal->answer,
            'choices' => $proposal->choices,
            'given' => $question->given,
        ];
    }
}
