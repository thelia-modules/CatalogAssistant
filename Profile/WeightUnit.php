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

use CatalogAssistant\Supplier\SupplierModelDefinition;
use CsvImporter\Mapping\CatalogField;

/**
 * The catalogue keeps the weight in kilograms, and a supplier often writes it in grams. A header that carries its unit
 * ("Weight (g)", "Weight lb") tells it: the unit read there needs a rule, or the weight is written as it stands.
 */
final readonly class WeightUnit
{
    /** Shown on the question of a column that is proposed as the weight and whose header gives its unit */
    public const NOTE = 'If this is the weight, it is converted from %unit% to kg, the unit of the weight in the catalog';

    /** Every spelling that is read as a unit, and the unit it stands for */
    private const SPELLINGS = [
        'mg' => 'mg',
        'g' => 'g',
        'gr' => 'g',
        'grs' => 'g',
        'gramme' => 'g',
        'grammes' => 'g',
        'gram' => 'g',
        'grams' => 'g',
        'kg' => 'kg',
        'kgs' => 'kg',
        'kilo' => 'kg',
        'kilos' => 'kg',
        'lb' => 'lb',
        'lbs' => 'lb',
        'oz' => 'oz',
    ];

    /** Kilograms in one pound, and in one ounce: the importer has no rule of unit for them, a coefficient does the same */
    private const KILOGRAMS = ['lb' => '0.45359237', 'oz' => '0.028349523125'];

    /**
     * The unit a header names (mg, g, kg, lb or oz), between brackets ("(g)", "(en g)", "(gr.)"), as its last word, or
     * per piece ("g/pce"); null when it names none.
     */
    public function of(string $header): ?string
    {
        $spellings = implode('|', array_map(static fn (string $spelling): string => preg_quote($spelling, '/'), array_keys(self::SPELLINGS)));

        $patterns = [
            '/[(\[]\s*(?:(?:en|in)\s+)?('.$spellings.')\.?\s*[)\]]/iu',
            '/(?<![\p{L}\p{N}])('.$spellings.')\.?\s*$/iu',
            '/(?<![\p{L}\p{N}])('.$spellings.')\.?\s*\/\s*\p{L}+\.?\s*$/iu',
        ];

        foreach ($patterns as $pattern) {
            if (1 === preg_match($pattern, trim($header), $found)) {
                return self::SPELLINGS[mb_strtolower($found[1])];
            }
        }

        return null;
    }

    /**
     * The rule that writes a weight in kilograms, null when the weight already is (or the unit is unknown).
     *
     * @return array<string, mixed>|null
     */
    public function ruleFor(string $column, string $unit): ?array
    {
        if (isset(self::KILOGRAMS[$unit])) {
            return ['type' => 'coefficient', 'column' => $column, 'factor' => self::KILOGRAMS[$unit], 'decimals' => 6];
        }

        return \in_array($unit, ['mg', 'g'], true) ? ['type' => 'unit', 'column' => $column, 'from' => $unit, 'to' => 'kg'] : null;
    }

    /**
     * @param list<array<string, mixed>> $rules
     */
    public function isConverted(string $column, array $rules): bool
    {
        foreach ($rules as $rule) {
            if (\in_array($rule['type'] ?? null, ['unit', 'coefficient'], true) && ($column === ($rule['column'] ?? null) || $column === ($rule['target'] ?? null))) {
                return true;
            }
        }

        return false;
    }

    /**
     * The columns of a model that are the weight, whose header gives another unit than the kilogram and that no rule converts.
     *
     * @return list<array{column: string, unit: string}>
     */
    public function unconverted(SupplierModelDefinition $model): array
    {
        $rules = $model->profile['rules'] ?? [];
        $found = [];

        foreach ($model->profile['columns'] as $header => $target) {
            $unit = CatalogField::Weight->value === ($target['field'] ?? null) ? $this->of((string) $header) : null;

            if (null !== $unit && 'kg' !== $unit && !$this->isConverted((string) $header, \is_array($rules) ? $rules : [])) {
                $found[] = ['column' => (string) $header, 'unit' => $unit];
            }
        }

        return $found;
    }
}
