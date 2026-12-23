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
use CatalogAssistant\Merge\WorkSourceOpener;
use CatalogAssistant\Profile\ProfileGenerator;
use CatalogAssistant\Supplier\FileLayout;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CsvImporter\Mapping\CatalogField;
use CsvImporter\Rule\RuleSetFactory;

/**
 * Finds what a file brings that the model does not know yet (a family, a value of an attribute, a product when the file
 * has no family column), has the AI match it, and sorts the answers: a match the AI is sure about and that
 * needs nothing new in the shop goes straight into the dictionaries, the rest is a question. A file that brings
 * nothing new costs no request.
 */
final readonly class NewValueResolver
{
    public const MAXIMUM_NEW_REFERENCES = 2000;

    public function __construct(
        private WorkSourceOpener $opener,
        private RuleSetFactory $rules,
        private ValueMatcher $matcher,
        private AnswerApplier $applier,
        private ProfileRows $profileRows,
        private ProfileGenerator $profile,
        private int $maximumValuesPerColumn = AnalysisBounds::NEW_VALUES_PER_COLUMN,
    ) {
    }

    /**
     * @param list<DepositInput> $inputs
     * @param list<string>       $asked  keys (see keyOf) of the values a question of an open series already holds: they are not matched again
     * @param list<MatchItem>    $again  the values asked before without a usable answer, matched again because the merchant started an analysis
     *
     * @throws AiCallFailed
     */
    public function resolve(SupplierModelDefinition $model, array $inputs, ShopIndex $shop, string $locale, array $asked = [], ?string $reasonLocale = null, array $again = []): ValueResolution
    {
        [$items, $deferred, $deferredValues] = [] === $inputs ? [[], 0, 0] : $this->newItems($model, $inputs, $shop);
        $taken = array_flip([...$asked, ...array_map(self::keyOfItem(...), $again)]);
        $items = [...array_values(array_filter($items, static fn (MatchItem $item): bool => !isset($taken[self::keyOfItem($item)]))), ...$again];

        if ([] === $items) {
            return new ValueResolution($model, [], '0', 0, $deferred, [], $deferredValues);
        }

        $outcome = $this->matcher->match($items, $shop, $locale, $model, $reasonLocale);
        $proposals = [];
        $applied = [];

        foreach ($outcome->results as $result) {
            $proposal = $this->proposalOf($result, $model);

            if (!$result->creates && null !== $result->target && $result->certainty >= $model->certaintyThreshold) {
                $model = $this->applier->apply($model, $proposal, $proposal->answer);
                $applied[] = $proposal;

                continue;
            }

            $proposals[] = $proposal;
        }

        foreach ($outcome->unanswered as $item) {
            $proposals[] = self::unansweredProposalOf($item);
        }

        // A value asked again keeps its question, whatever becomes of this run
        $asking = array_flip(array_map(self::keyOfItem(...), $again));
        $left = [];

        foreach ($outcome->deferred as $item) {
            if (isset($asking[self::keyOfItem($item)])) {
                continue;
            }

            ProposalKind::Reference === $item->kind ? ++$deferred : ++$deferredValues;
            $left[] = ['kind' => $item->kind->value, 'column' => $item->column, 'value' => $item->value, 'attribute' => $item->attribute];
        }

        return new ValueResolution($model, $proposals, $outcome->cost, $outcome->requests, $deferred, $applied, $deferredValues, $left);
    }

    /**
     * The values of these files that an analysis left without a match and that nothing knows yet. No AI call.
     *
     * @param list<DepositInput> $inputs
     */
    public function countUnmatched(SupplierModelDefinition $model, array $inputs, ShopIndex $shop): int
    {
        $unmatched = [];

        foreach ($model->unmatched as $entry) {
            $unmatched[$entry['kind']."\x1F".($entry['column'] ?? '')."\x1F".mb_strtolower(trim($entry['value']))] = true;
        }

        [$items] = $this->newItems($model, $inputs, $shop, \PHP_INT_MAX);

        return \count(array_filter($items, static fn (MatchItem $item): bool => isset($unmatched[self::keyOfItem($item)])));
    }

    /**
     * The value of a question the AI gave no usable answer for, to be matched again.
     */
    public static function itemOf(Proposal $proposal): MatchItem
    {
        return new MatchItem($proposal->kind, $proposal->subject, $proposal->rows, $proposal->column, $proposal->details['attribute'] ?? null, $proposal->parameters['%title%'] ?? null);
    }

    /**
     * @param list<DepositInput> $inputs
     * @param int|null           $bound  new values kept of a column and new products, the bounds of an analysis when null
     *
     * @return array{0: list<MatchItem>, 1: int, 2: int} the items, the products and the distinct values left beyond a bound
     */
    private function newItems(SupplierModelDefinition $model, array $inputs, ShopIndex $shop, ?int $bound = null): array
    {
        [$items, $deferredValues] = $this->valueItems($model, $inputs, $shop, $bound ?? $this->maximumValuesPerColumn);
        $deferred = 0;

        if (null === $this->columnOf($model, CatalogField::Category) && $this->profile->canReadReferences($model)) {
            [$references, $deferred] = $this->referenceItems($model, $inputs, $bound ?? self::MAXIMUM_NEW_REFERENCES);
            array_push($items, ...$references);
        }

        return [$items, $deferred, $deferredValues];
    }

    public static function keyOf(ProposalKind $kind, ?string $column, string $value): string
    {
        return $kind->value."\x1F".$column."\x1F".mb_strtolower(trim($value));
    }

    private static function keyOfItem(MatchItem $item): string
    {
        return self::keyOf($item->kind, $item->column, $item->value);
    }

    private function proposalOf(MatchResult $result, SupplierModelDefinition $model): Proposal
    {
        $item = $result->item;

        if (ProposalKind::AttributeValue === $item->kind) {
            $target = $result->target ?? $item->value;

            return new Proposal(
                ProposalKind::AttributeValue,
                $item->value,
                $item->column,
                ['%value%' => $item->value, '%attribute%' => (string) $item->attribute, '%target%' => $target],
                ['value' => $target],
                array_values(array_unique([...$result->alternatives, $item->value])),
                $result->certainty,
                $result->reason,
                $item->rows,
                false,
                ['attribute' => (string) $item->attribute, 'isNew' => null === $result->target],
            );
        }

        return new Proposal(
            $item->kind,
            $item->value,
            $item->column,
            ['%value%' => $item->value, '%category%' => (string) $result->target],
            ['category' => (string) $result->target],
            $result->alternatives,
            $result->certainty,
            $result->reason,
            $item->rows,
            $result->creates,
            [] === $result->associated ? [] : ['associated' => $result->associated],
        );
    }

    /**
     * The question of a value the AI gave no usable answer for: it proposes nothing, the merchant says.
     */
    public static function unansweredProposalOf(MatchItem $item): Proposal
    {
        $isAttribute = ProposalKind::AttributeValue === $item->kind;
        $parameters = ['%value%' => $item->value];

        if ($isAttribute) {
            $parameters['%attribute%'] = (string) $item->attribute;
        }

        if (ProposalKind::Reference === $item->kind) {
            $parameters['%title%'] = mb_strimwidth((string) $item->title, 0, AnalysisBounds::MATCHING_TITLE_CHARACTERS, '...', 'UTF-8');
        }

        return new Proposal(
            $item->kind,
            $item->value,
            $item->column,
            $parameters,
            $isAttribute ? ['value' => ''] : ['category' => ''],
            $isAttribute ? [$item->value] : [],
            0.0,
            Proposal::UNANSWERED_REASON,
            $item->rows,
            false,
            [Proposal::UNANSWERED => true] + ($isAttribute ? ['attribute' => (string) $item->attribute] : []),
        );
    }

    /**
     * The new families and the new values of the attributes the file holds.
     *
     * @param list<DepositInput> $inputs
     *
     * @return array{0: list<MatchItem>, 1: int} the items, and the number of distinct values left for a next run
     */
    private function valueItems(SupplierModelDefinition $model, array $inputs, ShopIndex $shop, int $bound): array
    {
        $families = $this->columnOf($model, CatalogField::Category);
        $attributes = $this->attributeColumns($model, $shop);

        if (null === $families && [] === $attributes) {
            return [[], 0];
        }

        $wanted = array_filter([$families, ...array_keys($attributes)]);
        [$counts, $deferred] = $this->count($model, $inputs, $wanted, $bound);
        $items = [];

        if (null !== $families) {
            $known = array_flip(array_map(static fn (string $value): string => mb_strtolower(trim($value)), array_keys($model->dictionaries['families'])));

            foreach ($counts[$families] ?? [] as $value => $rows) {
                $value = (string) $value;

                if (!isset($known[mb_strtolower($value)]) && null === $shop->category($value)) {
                    $items[] = new MatchItem(ProposalKind::Family, $value, $rows, $families);
                }
            }
        }

        foreach ($attributes as $column => $attribute) {
            $shopValues = array_flip(array_map(static fn (string $value): string => mb_strtolower(trim($value)), $attribute['values']));
            $dictionary = array_flip(array_map(static fn (mixed $value): string => mb_strtolower(trim((string) $value)), array_keys($model->dictionaries['attributeValues'][$attribute['name']] ?? [])));

            foreach ($counts[$column] ?? [] as $value => $rows) {
                $key = mb_strtolower((string) $value);

                if (!isset($shopValues[$key]) && !isset($dictionary[$key])) {
                    $items[] = new MatchItem(ProposalKind::AttributeValue, (string) $value, $rows, $column, $attribute['name']);
                }
            }
        }

        $rank = static fn (MatchItem $item): int => ProposalKind::AttributeValue === $item->kind ? 1 : 0;
        usort($items, static fn (MatchItem $left, MatchItem $right): int => $rank($left) <=> $rank($right) ?: $right->rows <=> $left->rows ?: strcmp($left->value, $right->value));

        return [$items, $deferred];
    }

    /**
     * The products of a file without a family column, by reference, whose category no dictionary knows.
     *
     * @param list<DepositInput> $inputs
     *
     * @return array{0: list<MatchItem>, 1: int} the items, and the number of products left for a next run
     */
    private function referenceItems(SupplierModelDefinition $model, array $inputs, int $bound): array
    {
        $grouping = ProfileRows::groupingOf($model);
        $titleColumn = $this->columnOf($model, CatalogField::Title);
        $known = array_flip(array_map(static fn (mixed $reference): string => mb_strtolower(trim((string) $reference)), array_keys($model->dictionaries['references'])));
        $parentColumn = null === $grouping ? $model->joinKey : $grouping->parentColumn;

        $products = [];
        $deferred = 0;

        foreach ($this->profileRows->rows($model, $inputs) as $cells) {
            $reference = ProfileRows::productReferenceOf($model, $cells);

            if ('' === $reference || isset($known[mb_strtolower($reference)])) {
                continue;
            }

            if (isset($products[$reference])) {
                ++$products[$reference]['rows'];

                continue;
            }

            if (\count($products) >= $bound) {
                ++$deferred;

                continue;
            }

            $products[$reference] = ['title' => null === $titleColumn ? $reference : trim($cells[$titleColumn] ?? ''), 'rows' => 1];
        }

        $items = [];

        foreach ($products as $reference => $product) {
            $items[] = new MatchItem(ProposalKind::Reference, (string) $reference, $product['rows'], $parentColumn, null, '' === $product['title'] ? (string) $reference : $product['title']);
        }

        return [$items, $deferred];
    }

    /**
     * Values of the columns asked, with the number of lines that hold them, read in the files in wide layout. The
     * lines a filter rule of the profile leaves out are not counted.
     *
     * @param list<string>       $columns work columns
     * @param list<DepositInput> $inputs
     *
     * @return array{0: array<string, array<string, int>>, 1: int} the counts, and the number of distinct values beyond the bound of a column, which are not counted
     */
    private function count(SupplierModelDefinition $model, array $inputs, array $columns, int $bound): array
    {
        $filters = $this->rules->fromArray(array_values(array_filter($model->profile['rules'] ?? [], static fn (array $rule): bool => 'filter' === ($rule['type'] ?? null))));
        $counts = [];
        $beyond = [];

        foreach ($model->files as $definition) {
            if (FileLayout::Wide !== $definition->layout) {
                continue;
            }

            foreach (DepositFiles::matching($definition, $inputs) as $input) {
                $source = $this->opener->open($input->path, $definition->sheet, $model->decimalSeparator, $definition->headerLines);
                $headers = $source->headers();
                $present = [];

                foreach ($columns as $column) {
                    $header = $column === $model->joinKey ? $definition->key : $column;

                    if (\in_array($header, $headers, true)) {
                        $present[$column] = $header;
                    }
                }

                if ([] === $present) {
                    continue;
                }

                foreach ($source->rows() as $row) {
                    if (null !== $row->problem) {
                        continue;
                    }

                    $cells = [];

                    foreach ($row->cells as $header => $value) {
                        $cells[(string) $header === $definition->key ? $model->joinKey : (string) $header] = (string) $value;
                    }

                    if (null === $filters->apply($cells, $model->decimalSeparator)->cells) {
                        continue;
                    }

                    foreach ($present as $column => $header) {
                        $value = trim((string) ($row->cells[$header] ?? ''));

                        if ('' === $value) {
                            continue;
                        }

                        if (isset($counts[$column][$value]) || \count($counts[$column] ?? []) < $bound) {
                            $counts[$column][$value] = ($counts[$column][$value] ?? 0) + 1;
                        } else {
                            $beyond[$column][$value] = true;
                        }
                    }
                }
            }
        }

        return [$counts, array_sum(array_map('count', $beyond))];
    }

    /**
     * @return array<string, array{name: string, values: list<string>}> by work column; only the attributes the shop already holds, whose values are a closed list
     */
    private function attributeColumns(SupplierModelDefinition $model, ShopIndex $shop): array
    {
        $columns = [];

        foreach ($model->profile['columns'] as $header => $target) {
            if (CatalogField::Attribute->value !== ($target['field'] ?? null)) {
                continue;
            }

            $attribute = $shop->attribute((string) ($target['name'] ?? $header));

            if (null !== $attribute) {
                $columns[(string) $header] = ['name' => $attribute['title'], 'values' => $attribute['values']];
            }
        }

        return $columns;
    }

    private function columnOf(SupplierModelDefinition $model, CatalogField $field): ?string
    {
        foreach ($model->profile['columns'] as $header => $target) {
            if ($field->value === ($target['field'] ?? null)) {
                return (string) $header;
            }
        }

        return null;
    }
}
