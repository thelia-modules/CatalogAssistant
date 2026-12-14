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

use CatalogAssistant\Supplier\InvalidSupplierModel;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CsvImporter\Import\ImportMode;
use CsvImporter\Mapping\ImportMapping;
use CsvImporter\Mapping\MappingValidator;
use CsvImporter\Rule\RuleSetFactory;

/**
 * The CsvImporter profile a supplier model produces: version 2, reading the work file (a text file,
 * so without a sheet). The profile is refused here when CsvImporter would refuse it, and when it names
 * a column the work file does not have.
 */
final readonly class ProfileGenerator
{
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

        $envelope = [
            'version' => ImportMapping::VERSION,
            'sheet' => null,
            'columns' => $profile['columns'],
            'rules' => $rules,
            'grouping' => $profile['grouping'] ?? null,
            'defaultCombination' => $profile['defaultCombination'] ?? null,
        ];

        $json = json_encode($envelope, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_PRESERVE_ZERO_FRACTION);

        try {
            $mapping = ImportMapping::fromJson($json);
            $ruleSet = $this->rules->fromArray($rules);
            $produced = $ruleSet->producedColumns();
        } catch (\InvalidArgumentException $invalid) {
            throw new InvalidSupplierModel($invalid->getMessage(), 0, $invalid);
        }

        foreach ($this->validator->validate($mapping, ImportMode::CreateOrUpdate) as $issue) {
            throw new InvalidSupplierModel(strtr($issue->key, array_map('strval', $issue->parameters)));
        }

        if (null !== $workColumns) {
            $this->assertColumnsExist($mapping, $rules, $produced, $workColumns);
        }

        if (null !== $sample) {
            $problems = $ruleSet->trySample($sample, $model->decimalSeparator);

            if ([] !== $problems) {
                throw new InvalidSupplierModel(\sprintf('The rules fail on the first lines of the work file: %s', implode(' ', \array_slice($problems, 0, 3))));
            }
        }

        return $json;
    }

    /**
     * @param list<array<string, mixed>> $rules
     * @param list<string>               $produced
     * @param list<string>               $workColumns
     */
    private function assertColumnsExist(ImportMapping $mapping, array $rules, array $produced, array $workColumns): void
    {
        $available = array_flip([...$workColumns, ...$produced]);
        $named = $mapping->headers();

        foreach ($rules as $rule) {
            $named[] = (string) ($rule['column'] ?? '');
        }

        if (null !== $mapping->grouping) {
            $named = [...$named, ...$mapping->grouping->keyColumns];

            if (null !== $mapping->grouping->parentColumn) {
                $named[] = $mapping->grouping->parentColumn;
            }
        }

        foreach ($named as $column) {
            if (!isset($available[$column])) {
                throw new InvalidSupplierModel(\sprintf('The profile names the column "%s", which the work file does not hold', $column));
            }
        }
    }
}
