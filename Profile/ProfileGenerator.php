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

namespace CatalogAssistant\Profile;

use CatalogAssistant\Merge\WorkFileBuilder;
use CatalogAssistant\Supplier\InvalidSupplierModel;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CsvImporter\Import\ImportMode;
use CsvImporter\Mapping\CatalogField;
use CsvImporter\Mapping\ImportMapping;
use CsvImporter\Mapping\MappingValidator;
use CsvImporter\Rule\RuleSetFactory;

/**
 * The CsvImporter profile a supplier model produces: version 2, reading the work file (a text file,
 * so without a sheet). The profile is refused here when CsvImporter would refuse it, and when it names
 * a column the work file does not have.
 *
 * The category of the products is written here from the model: its default category fills the cells of the
 * category column that are empty, and the dictionary of references gives a category to the products of a file
 * that has no category column (a column is produced for it).
 *
 * A refusal carries two texts: the message names the columns as the file writes them, for the merchant; its previous
 * exception (ProfileProblem) names their position only, for what goes back to the AI.
 */
final readonly class ProfileGenerator
{
    public const PRODUCED_CATEGORY_COLUMN = 'Assistant category';

    private const GENERIC_PROBLEM = 'The profile is refused by the importer';

    public function __construct(
        private MappingValidator $validator,
        private RuleSetFactory $rules,
    ) {
    }

    /**
     * @param list<string>|null                $workColumns the columns of the work file, when it is built
     * @param list<array<string, string>>|null $sample      the first lines of the work file, by column: the rules are tried on them
     *
     * @throws InvalidSupplierModel
     */
    public function generate(SupplierModelDefinition $model, ?array $workColumns = null, ?array $sample = null): string
    {
        $profile = $model->profile;
        $rules = $profile['rules'] ?? [];

        if (!\is_array($rules) || !array_is_list($rules)) {
            throw new InvalidSupplierModel('The rules of a profile are a list');
        }

        $grouping = $profile['grouping'] ?? null;
        $labelGrouping = $grouping;
        $columns = $profile['columns'];

        if ($this->readsParentReference($grouping, $columns, $rules, $workColumns, $sample)) {
            $columns = array_filter($columns, static fn (array $target): bool => CatalogField::ProductReference->value !== ($target['field'] ?? null));
            $columns[WorkFileBuilder::PARENT_REFERENCE_COLUMN] = ['field' => CatalogField::ProductReference->value];
            $grouping = null;
        }

        [$columns, $rules] = $this->withCategory($model, $columns, $rules, $grouping, $workColumns);

        $envelope = [
            'version' => ImportMapping::VERSION,
            'sheet' => null,
            'columns' => $columns,
            'rules' => $rules,
            'grouping' => $grouping,
            'defaultCombination' => $profile['defaultCombination'] ?? null,
        ];

        $json = json_encode($envelope, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_PRESERVE_ZERO_FRACTION);
        $labels = $this->labels($columns, $rules, \is_array($labelGrouping) ? $labelGrouping : null);

        try {
            $mapping = ImportMapping::fromJson($json);
            $ruleSet = $this->rules->fromArray($rules);
            $produced = $ruleSet->producedColumns();
        } catch (\InvalidArgumentException $invalid) {
            throw $this->refusal($invalid->getMessage(), $labels, $invalid);
        }

        foreach ($this->validator->validate($mapping, ImportMode::CreateOrUpdate) as $issue) {
            throw $this->refusal(strtr($issue->key, array_map('strval', $issue->parameters)), $labels);
        }

        if (null !== $workColumns) {
            $this->assertColumnsExist($labels, $produced, $workColumns);
        }

        if (null !== $sample) {
            $problems = $ruleSet->trySample($sample, $model->decimalSeparator);

            if ([] !== $problems) {
                throw new InvalidSupplierModel(\sprintf('The rules fail on the first lines of the work file: %s', implode(' ', \array_slice($problems, 0, 3))), 0, new ProfileProblem(\sprintf('The rules fail on %d lines of the first lines of the work file', \count($problems))));
            }
        }

        return $json;
    }

    /**
     * Whether the profile can give a category to a product from its reference (the dictionary of references): a column holds the
     * reference of the product once the profile is generated.
     */
    public function canReadReferences(SupplierModelDefinition $model): bool
    {
        $profile = $model->profile;
        $rules = $profile['rules'] ?? [];
        $grouping = $profile['grouping'] ?? null;
        $columns = $profile['columns'];

        if (\is_array($rules) && array_is_list($rules) && $this->readsParentReference($grouping, $columns, $rules, null, null)) {
            $columns[WorkFileBuilder::PARENT_REFERENCE_COLUMN] = ['field' => CatalogField::ProductReference->value];
            $grouping = null;
        }

        return null !== $this->parentColumnOf($model, $grouping, $columns);
    }

    /**
     * The category column of the profile, or a column the profile gets for it, with the rules that fill it.
     *
     * @param array<string, array<string, mixed>> $columns
     * @param list<array<string, mixed>>          $rules
     * @param list<string>|null                   $workColumns
     *
     * @return array{0: array<string, array<string, mixed>>, 1: list<array<string, mixed>>}
     */
    private function withCategory(SupplierModelDefinition $model, array $columns, array $rules, mixed $grouping, ?array $workColumns): array
    {
        $default = $model->defaultCategory;
        $header = null;

        foreach ($columns as $name => $target) {
            if (CatalogField::Category->value === ($target['field'] ?? null)) {
                $header = (string) $name;

                break;
            }
        }

        if (null !== $header) {
            if (null !== $default) {
                $rules[] = ['type' => 'map', 'column' => $header, 'values' => ['' => $default]];
            }

            return [$columns, $rules];
        }

        $references = $model->dictionaries['references'];
        $parent = [] === $references ? null : $this->parentColumnOf($model, $grouping, $columns);

        if (null === $default && null === $parent) {
            return [$columns, $rules];
        }

        $header = $this->freeHeader($columns, $rules, $workColumns);
        $columns[$header] = ['field' => CatalogField::Category->value];

        if (null !== $default) {
            $rules[] = ['type' => 'fixed', 'column' => $header, 'value' => $default];
        }

        if (null !== $parent) {
            $rules[] = ['type' => 'map', 'column' => $parent, 'target' => $header, 'values' => $references];
        }

        return [$columns, $rules];
    }

    /**
     * Whether the work file holds the reference of the parent product, written by the merge from the key columns of the
     * grouping: then the profile reads that column as the reference of the product, and the importer does not compute it.
     * Not so when a rule rewrites a key column (the importer computes the reference after the rules, the merge before them),
     * nor when the work file, known by its columns or its first lines, does not have the column.
     *
     * @param array<string, array<string, mixed>> $columns
     * @param list<array<string, mixed>>          $rules
     * @param list<string>|null                   $workColumns
     * @param list<array<string, string>>|null    $sample
     */
    private function readsParentReference(mixed $grouping, array $columns, array $rules, ?array $workColumns, ?array $sample): bool
    {
        if (!\is_array($grouping) || !empty($grouping['parentColumn']) || !\is_array($grouping['keyColumns'] ?? null) || [] === $grouping['keyColumns']) {
            return false;
        }

        $held = $workColumns ?? (isset($sample[0]) ? array_keys($sample[0]) : null);

        if (null !== $held && !\in_array(WorkFileBuilder::PARENT_REFERENCE_COLUMN, array_map('strval', $held), true)) {
            return false;
        }

        $keys = array_map('strval', $grouping['keyColumns']);

        foreach ($rules as $rule) {
            if ('filter' === ($rule['type'] ?? null)) {
                continue;
            }

            foreach (['column', 'target'] as $key) {
                if (isset($rule[$key]) && \in_array($rule[$key], $keys, true)) {
                    return false;
                }
            }
        }

        return !isset($columns[WorkFileBuilder::PARENT_REFERENCE_COLUMN]);
    }

    /**
     * The column that holds the reference of the product: the column the profile reads as such (the parent reference written
     * by the merge), the parent column of the grouping, the key of the file without grouping. Key columns kept in the grouping
     * give no such column: the reference is then computed by the importer, no rule can read it.
     *
     * @param array<string, array<string, mixed>> $columns
     */
    private function parentColumnOf(SupplierModelDefinition $model, mixed $grouping, array $columns): ?string
    {
        if (isset($columns[WorkFileBuilder::PARENT_REFERENCE_COLUMN])) {
            return WorkFileBuilder::PARENT_REFERENCE_COLUMN;
        }

        if (!\is_array($grouping)) {
            return $model->joinKey;
        }

        return isset($grouping['parentColumn']) && '' !== $grouping['parentColumn'] ? (string) $grouping['parentColumn'] : null;
    }

    /**
     * @param array<string, array<string, mixed>> $columns
     * @param list<array<string, mixed>>          $rules
     * @param list<string>|null                   $workColumns
     */
    private function freeHeader(array $columns, array $rules, ?array $workColumns): string
    {
        $taken = array_flip([...array_map('strval', array_keys($columns)), ...($workColumns ?? [])]);

        foreach ($rules as $rule) {
            foreach (['column', 'target'] as $key) {
                if (isset($rule[$key]) && \is_string($rule[$key])) {
                    $taken[$rule[$key]] = true;
                }
            }
        }

        $header = self::PRODUCED_CATEGORY_COLUMN;

        while (isset($taken[$header])) {
            $header .= ' 2';
        }

        return $header;
    }

    /**
     * Where each column the profile names is, written by position: the text of a header never goes in a position.
     *
     * @param array<string, array<string, mixed>> $columns
     * @param list<array<string, mixed>>          $rules
     * @param array<string, mixed>|null           $grouping
     *
     * @return array<string, string> column => position
     */
    private function labels(array $columns, array $rules, ?array $grouping): array
    {
        $labels = [];
        $position = 0;

        foreach (array_keys($columns) as $header) {
            $labels[(string) $header] ??= \sprintf('columns[%d]', $position++);
        }

        foreach ($rules as $index => $rule) {
            foreach (['column', 'target'] as $key) {
                if (isset($rule[$key]) && \is_string($rule[$key])) {
                    $labels[$rule[$key]] ??= \sprintf('rules[%d].%s', $index, $key);
                }
            }
        }

        if (null !== $grouping) {
            if (isset($grouping['parentColumn']) && \is_string($grouping['parentColumn'])) {
                $labels[$grouping['parentColumn']] ??= 'grouping.parentColumn';
            }

            foreach ((array) ($grouping['keyColumns'] ?? []) as $index => $column) {
                if (\is_string($column)) {
                    $labels[$column] ??= \sprintf('grouping.keyColumns[%d]', $index);
                }
            }
        }

        return $labels;
    }

    /**
     * @param array<string, string> $labels
     */
    private function refusal(string $message, array $labels, ?\Throwable $previous = null): InvalidSupplierModel
    {
        $problem = $message;
        $names = array_map('strval', array_keys($labels));
        usort($names, static fn (string $left, string $right): int => mb_strlen($right) <=> mb_strlen($left));

        foreach ($names as $name) {
            $problem = str_replace('"'.$name.'"', $labels[$name], $problem);
        }

        foreach ($names as $name) {
            if (mb_strlen($name) > 3 && str_contains($problem, $name)) {
                $problem = self::GENERIC_PROBLEM;

                break;
            }
        }

        return new InvalidSupplierModel($message, 0, new ProfileProblem($problem, 0, $previous));
    }

    /**
     * @param array<string, string> $labels      column => position
     * @param list<string>          $produced
     * @param list<string>          $workColumns
     */
    private function assertColumnsExist(array $labels, array $produced, array $workColumns): void
    {
        $available = array_flip([...$workColumns, ...$produced]);

        foreach ($labels as $column => $label) {
            if (!isset($available[(string) $column])) {
                throw new InvalidSupplierModel(\sprintf('The profile names the column "%s", which the work file does not hold', $column), 0, new ProfileProblem(\sprintf('The profile names the column %s, which the work file does not hold', $label)));
            }
        }
    }
}
