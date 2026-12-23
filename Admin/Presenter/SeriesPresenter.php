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

use CatalogAssistant\Admin\FieldLabel;
use CatalogAssistant\Analysis\FileSampler;
use CatalogAssistant\Analysis\Proposal;
use CatalogAssistant\Analysis\ProposalKind;
use CatalogAssistant\Analysis\Question;
use CatalogAssistant\Analysis\Run\AnalysisLauncher;
use CatalogAssistant\Analysis\Series;
use CatalogAssistant\Analysis\SeriesRepository;
use CatalogAssistant\Analysis\ShopIndex;
use CatalogAssistant\Deposit\Deposit;
use CatalogAssistant\Deposit\SeriesDeposits;
use CatalogAssistant\Profile\PurchasePrice;
use CatalogAssistant\Profile\WeightUnit;
use CatalogAssistant\Recognition\SupplierRecognizer;
use CatalogAssistant\Referential\ShopReferential;
use CatalogAssistant\Supplier\InvalidSupplierModel;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CsvImporter\Mapping\CatalogField;
use CsvImporter\Reader\UnreadableFileException;
use Symfony\Contracts\Translation\TranslatorInterface;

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

    private const DOMAIN = 'catalogassistant.bo.default-twig';
    private const EXAMPLES = 3;

    private const OTHER_BUTTONS = 4;

    /**
     * The questions announced after the one asked: a series may hold thousands.
     */
    private const UPCOMING_SHOWN = 20;

    public function __construct(
        private SeriesRepository $series,
        private SupplierModelRepository $models,
        private SeriesDeposits $deposits,
        private FileSampler $sampler,
        private AnalysisLauncher $analyses,
        private FieldLabel $fieldLabels,
        private TranslatorInterface $translator,
        private ProposalSentence $sentences,
        private CreationsPresenter $creations,
        private PurchasePrice $prices = new PurchasePrice(),
        private ShopReferential $referential = new ShopReferential(),
    ) {
    }

    /**
     * @param int|null $revising the question the merchant asked to answer again: reopened in the thread when it can be, ignored otherwise
     *
     * @return array<string, mixed>|null null when there is no such series
     */
    public function show(int $seriesId, ?int $revising = null): ?array
    {
        $series = $this->series->find($seriesId);

        if (!$series instanceof Series) {
            return null;
        }

        $model = $this->modelOf($series);
        $deposit = $this->deposits->depositOf($seriesId);
        $threshold = $model?->certaintyThreshold ?? 0.8;
        $numbers = [];

        foreach (array_values($series->questions) as $index => $question) {
            $numbers[$question->id] = $index + 1;
        }

        $total = \count($series->questions);
        $open = array_map(fn (Question $question): array => $this->question($question, $series, $threshold, $numbers[$question->id], $total, $revising), $series->openQuestions());
        $answered = array_map(fn (Question $question): array => $this->question($question, $series, $threshold, $numbers[$question->id], $total, $revising), array_values(array_filter($series->questions, static fn (Question $question): bool => !$question->isOpen())));

        return [
            'series' => $series,
            'model' => $model,
            'model_id' => $series->supplierModelId,
            'deposit' => $deposit,
            'columns' => $this->columns($model, $deposit, $series->openQuestions()),
            'creations' => $this->creations->ofSeries($seriesId),
            'open_questions' => $open,
            'answered_questions' => $answered,
            'current_question' => $open[0] ?? null,
            'upcoming_questions' => \array_slice($open, 1, self::UPCOMING_SHOWN),
            'upcoming_hidden' => max(0, \count($open) - 1 - self::UPCOMING_SHOWN),
            'suggestions' => $this->suggestions($series, $model),
            'progress' => [
                'total' => $total,
                'answered' => \count($answered),
                'percent' => 0 === $total ? 100 : (int) floor(\count($answered) / $total * 100),
                'creations_left' => \count(array_filter($open, static fn (array $question): bool => $question['creates'])),
                'creations' => \count(array_filter([...$open, ...$answered], static fn (array $question): bool => $question['creates'])),
                'files' => null === $deposit ? null : \count($deposit->files),
                'applied_without_question' => $this->appliedWithoutQuestion($series, $deposit),
            ],
            'blockwise' => \count(array_filter($open, static fn (array $question): bool => $question['above_threshold'])),
            'threshold_percent' => (int) round($threshold * 100),
            // The categories and values that ticking "take the proposed answers" accepts and puts in review
            'to_review' => \count(array_filter($series->openQuestions(), static fn (Question $question): bool => !$question->proposal->mustBeAnswered() && $question->proposal->kind->choosesInTheShop() && $question->proposal->needsReview($threshold))),
            'fields' => array_map(fn (CatalogField $field): array => ['value' => $field->value, 'label' => $this->fieldLabels->of($field->value)], CatalogField::cases()),
        ];
    }

    /**
     * What the free answers suggest: the categories of the shop, and the values of each attribute a question is about. One
     * list of each for the whole page, whatever the number of questions.
     *
     * @return array{categories: list<string>, values: array<string, list<string>>} the values by the identifier of their list
     */
    private function suggestions(Series $series, ?SupplierModelDefinition $model): array
    {
        $asked = array_filter($series->questions, fn (Question $question): bool => ($question->isOpen() || ($series->isOpen() && $question->proposal->kind->isRevisable())) && \in_array($this->form($question->proposal->kind), ['category', 'value'], true));
        $suggestions = ['categories' => [], 'values' => []];

        if ([] === $asked) {
            return $suggestions;
        }

        $shop = new ShopIndex($this->referential->snapshot($series->locale), $model->categoryExclusions ?? []);

        foreach ($asked as $question) {
            if (ProposalKind::AttributeValue === $question->proposal->kind) {
                $attribute = (string) ($question->proposal->details['attribute'] ?? '');
                $suggestions['values'][self::valueListId($attribute)] ??= $shop->attribute($attribute)['values'] ?? [];
            } elseif ([] === $suggestions['categories']) {
                foreach ($shop->snapshot->categories as $category) {
                    if (null !== $shop->category($category['path'])) {
                        $suggestions['categories'][] = $category['path'];
                    }
                }
            }
        }

        return $suggestions;
    }

    private static function valueListId(string $attribute): string
    {
        return 'catalog-assistant-series-values-'.hash('xxh32', $attribute);
    }

    /**
     * What the analysis applied without asking: known only while the last analysis of the deposit is the one that made the series.
     */
    private function appliedWithoutQuestion(Series $series, ?Deposit $deposit): ?int
    {
        if (null === $deposit) {
            return null;
        }

        $outcome = $this->analyses->latestOfDeposit($deposit->id)?->outcome;

        if (!\is_array($outcome) || ($outcome['seriesId'] ?? null) !== $series->id || !isset($outcome['appliedWithoutQuestion'])) {
            return null;
        }

        return (int) $outcome['appliedWithoutQuestion'];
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
     * The header lines the model reads the file of this name with, 1 when the supplier is not known yet.
     */
    private function headerLinesOf(?SupplierModelDefinition $model, string $fileName): int
    {
        foreach ($model->files ?? [] as $definition) {
            if (null === $definition->pattern || SupplierRecognizer::matches($definition->pattern, $fileName)) {
                return $definition->headerLines;
            }
        }

        return 1;
    }

    /**
     * @param list<Question> $openQuestions
     *
     * @return list<array{header: string, field: ?string, label: ?string, name: ?string, locale: ?string, proposed: bool, examples: list<string>}>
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
                $sample = $this->sampler->sample($input, null, $model?->decimalSeparator, self::SAMPLE_ROWS, $this->headerLinesOf($model, $input->name));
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
                'label' => \is_array($target) ? $this->fieldLabels->of((string) ($target['field'] ?? '')) : null,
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
    private function question(Question $question, Series $series, float $threshold, int $number, int $total, ?int $revising): array
    {
        $proposal = $question->proposal;
        $group = $proposal->details['groups'][0] ?? null;
        $revisable = $series->isOpen() && !$question->isOpen() && $proposal->kind->isRevisable();
        $revised = $revisable && $question->id === $revising;
        $sentence = $this->sentences->of($proposal);
        $parameters = ProposalKind::Column === $proposal->kind ? [...$sentence['parameters'], '%target%' => $this->fieldLabels->ofAnswer($proposal->answer)] : $sentence['parameters'];
        $weightUnit = $proposal->details['weightUnit'] ?? null;
        $weightNote = ProposalKind::Column === $proposal->kind && \is_string($weightUnit) ? $this->translator->trans(WeightUnit::NOTE, ['%unit%' => $weightUnit], self::DOMAIN) : null;
        $purchase = ProposalKind::Column === $proposal->kind && $proposal->mustBeAnswered();

        return [
            'id' => $question->id,
            'position' => $question->position,
            'number' => $number,
            'total' => $total,
            'kind' => $proposal->kind->value,
            'form' => $this->form($proposal->kind),
            'label' => $sentence['label'],
            'parameters' => $parameters,
            'certainty_percent' => (int) round($proposal->certainty * 100),
            'above_threshold' => $question->isAcceptableInBlock($threshold),
            'rows' => $proposal->rows,
            'reason' => $this->sentences->reason($proposal),
            'weight_note' => $weightNote,
            'unanswered' => $proposal->isUnanswered(),
            'purchase' => $purchase,
            'purchase_note' => $purchase ? $this->translator->trans(PurchasePrice::NOTE, [], self::DOMAIN) : null,
            'creates' => $proposal->createsSomething(),
            'answer' => $proposal->answer,
            'prefill' => $revised ? $question->given : $proposal->answer,
            'choices' => $proposal->choices,
            'given' => $question->given,
            'revisable' => $revisable,
            'revising' => $revised,
            'buttons' => $question->isOpen() || $revised ? $this->buttons($proposal) : [],
            'allows_other' => 'accept' !== $this->form($proposal->kind),
            'value_list' => ProposalKind::AttributeValue === $proposal->kind ? self::valueListId((string) ($proposal->details['attribute'] ?? '')) : null,
            'example' => \is_array($group) && isset($group['parent'], $group['members']) ? ['parent' => (string) $group['parent'], 'members' => array_map('strval', (array) $group['members'])] : null,
            'given_text' => $question->isOpen() || null === $question->given ? null : $this->givenText($proposal, $question->given),
        ];
    }

    private function form(ProposalKind $kind): string
    {
        return match ($kind) {
            ProposalKind::Column => 'column',
            ProposalKind::Rule, ProposalKind::Grouping, ProposalKind::SkippedLine => 'accept',
            ProposalKind::DefaultCategory, ProposalKind::Family, ProposalKind::Reference => 'category',
            ProposalKind::AttributeValue => 'value',
        };
    }

    /**
     * The answers offered as buttons, the proposed one first. A choice is told to the controller by its name, never by a value
     * the page makes up: "proposed", "ignore", "yes", "no" or "choice-<index of the other answers worth offering>".
     *
     * @return list<array{choice: string, key: string, parameters: array<string, string>, proposed: bool}>
     */
    private function buttons(Proposal $proposal): array
    {
        $buttons = [];

        switch ($this->form($proposal->kind)) {
            case 'column':
                $field = (string) ($proposal->answer['field'] ?? 'ignore');

                if ($proposal->mustBeAnswered()) {
                    $buttons[] = ['choice' => PurchasePrice::AS_IT_STANDS, 'key' => 'The selling price, as it stands', 'parameters' => [], 'proposed' => false];
                    $buttons[] = ['choice' => 'ignore', 'key' => 'Do not import the price', 'parameters' => [], 'proposed' => false];
                } elseif ('ignore' === $field) {
                    $buttons[] = ['choice' => 'proposed', 'key' => 'Leave this column out', 'parameters' => [], 'proposed' => true];
                } else {
                    $buttons[] = ['choice' => 'proposed', 'key' => 'It holds: %target%', 'parameters' => ['%target%' => $this->fieldLabels->ofAnswer($proposal->answer)], 'proposed' => true];
                    $buttons[] = ['choice' => 'ignore', 'key' => 'Leave this column out', 'parameters' => [], 'proposed' => false];
                }

                break;
            case 'accept':
                $yes = ['choice' => 'yes', 'key' => 'Yes, apply it', 'parameters' => [], 'proposed' => true === ($proposal->answer['accept'] ?? null)];
                $no = ['choice' => 'no', 'key' => 'No, leave it', 'parameters' => [], 'proposed' => !$yes['proposed']];
                $buttons = $yes['proposed'] ? [$yes, $no] : [$no, $yes];

                break;
            default:
                $proposed = (string) ($proposal->answer['category'] ?? $proposal->answer['value'] ?? '');
                // Nothing is proposed for a value the AI did not answer
                if (!$proposal->isUnanswered()) {
                    $buttons[] = '' === $proposed
                        ? ['choice' => 'proposed', 'key' => 'No category', 'parameters' => [], 'proposed' => true]
                        : ['choice' => 'proposed', 'key' => $proposal->createsSomething() ? 'Create "%value%"' : 'Use "%value%"', 'parameters' => ['%value%' => $proposed], 'proposed' => true];
                }

                foreach (\array_slice($proposal->choices, 0, self::OTHER_BUTTONS, true) as $index => $choice) {
                    if ($choice !== $proposed) {
                        $buttons[] = ['choice' => 'choice-'.$index, 'key' => 'Use "%value%"', 'parameters' => ['%value%' => $choice], 'proposed' => false];
                    }
                }
        }

        return $buttons;
    }

    /**
     * The answer of the merchant in words, and whether it is one the screen did not offer.
     *
     * @param array<string, mixed> $given
     *
     * @return array{key: string, parameters: array<string, string>, other: bool}
     */
    private function givenText(Proposal $proposal, array $given): array
    {
        $offered = static fn (string $name): bool => ($proposal->answer[$name] ?? null) === ($given[$name] ?? null) || \in_array($given[$name] ?? null, $proposal->choices, true);

        if (ProposalKind::Column === $proposal->kind && $proposal->mustBeAnswered() && $this->prices->isPriceField($given['field'] ?? null)) {
            return PurchasePrice::COEFFICIENT === ($given['price'] ?? null)
                ? ['key' => 'Selling price: the purchase price multiplied by %factor%', 'parameters' => ['%factor%' => str_replace(',', '.', trim((string) ($given['factor'] ?? '')))], 'other' => false]
                : ['key' => 'The selling price, as it stands', 'parameters' => [], 'other' => false];
        }

        return match ($this->form($proposal->kind)) {
            'column' => 'ignore' === ($given['field'] ?? null)
                ? ['key' => 'Column left out', 'parameters' => [], 'other' => false]
                : ['key' => 'It holds: %target%', 'parameters' => ['%target%' => $this->fieldLabels->ofAnswer($given)], 'other' => $proposal->answer !== $given],
            'accept' => true === ($given['accept'] ?? null)
                ? ['key' => 'Applied', 'parameters' => [], 'other' => false]
                : ['key' => 'Left as it is', 'parameters' => [], 'other' => false],
            'category' => null === ($given['category'] ?? null) || '' === $given['category']
                ? ['key' => 'No category', 'parameters' => [], 'other' => false]
                : ['key' => 'Category "%value%"', 'parameters' => ['%value%' => (string) $given['category']], 'other' => !$offered('category')],
            default => ['key' => 'Value "%value%"', 'parameters' => ['%value%' => (string) ($given['value'] ?? '')], 'other' => !$offered('value')],
        };
    }
}
