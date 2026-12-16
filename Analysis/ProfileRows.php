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

use CatalogAssistant\Merge\WorkSourceOpener;
use CatalogAssistant\Supplier\FileLayout;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CsvImporter\Mapping\Grouping;
use CsvImporter\Rule\RuleSetFactory;

/**
 * Reads the main file of a deposit the way the import will see it: the key column named like the join key, the
 * rules of the profile applied, the lines a rule leaves out gone. Only the columns of the main file are there:
 * the other files of the deposit are not merged for this.
 */
final readonly class ProfileRows
{
    public function __construct(
        private WorkSourceOpener $opener,
        private RuleSetFactory $rules,
    ) {
    }

    /**
     * @param list<DepositInput> $inputs
     *
     * @return \Generator<int, array<string, string>>
     */
    public function rows(SupplierModelDefinition $model, array $inputs): \Generator
    {
        $definition = $model->files[0];

        if (FileLayout::Wide !== $definition->layout) {
            return;
        }

        $ruleSet = $this->rules->fromArray(array_values($model->profile['rules'] ?? []));

        foreach (DepositFiles::matching($definition, $inputs) as $input) {
            foreach ($this->opener->open($input->path, $definition->sheet, $model->decimalSeparator, $definition->headerLines)->rows() as $row) {
                if (null !== $row->problem) {
                    continue;
                }

                $cells = [];

                foreach ($row->cells as $header => $value) {
                    $cells[(string) $header === $definition->key ? $model->joinKey : (string) $header] = (string) $value;
                }

                if ('' === ($cells[$model->joinKey] ?? '')) {
                    continue;
                }

                $outcome = $ruleSet->apply($cells, $model->decimalSeparator);

                if (null !== $outcome->cells) {
                    yield $outcome->cells;
                }
            }
        }
    }

    /**
     * The reference of the product a line belongs to: the parent reference of the grouping (the column, or the one computed from
     * the key columns), the key of the line when there is no grouping or the line gets no parent.
     *
     * @param array<string, string> $cells the line after the rules of the profile
     */
    public static function productReferenceOf(SupplierModelDefinition $model, array $cells): string
    {
        $grouping = self::groupingOf($model);
        $key = $cells[$model->joinKey] ?? '';

        return trim(null === $grouping ? $key : ($grouping->parentReferenceOf($cells) ?? $key));
    }

    public static function groupingOf(SupplierModelDefinition $model): ?Grouping
    {
        $grouping = $model->profile['grouping'] ?? null;

        if (!\is_array($grouping)) {
            return null;
        }

        return new Grouping(
            isset($grouping['parentColumn']) ? (string) $grouping['parentColumn'] : null,
            array_map('strval', $grouping['keyColumns'] ?? []),
            (string) ($grouping['prefix'] ?? ''),
        );
    }
}
