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

namespace CatalogAssistant\FeatureReference;

use CatalogAssistant\Supplier\FileDefinition;
use CatalogAssistant\Supplier\FileLayout;
use CatalogAssistant\Supplier\SupplierModelDefinition;

/**
 * Makes the import profile of a model write the features the way the reference decided.
 *
 * CsvImporter finds a feature by its title in the default language and a value by its title under that feature, and reads
 * several values of a cell split on the vertical bar. So, for each kept feature present in the deposit, the column of the supplier
 * is mapped to the feature under its name in the default language, and one "map" rule turns each cell of the supplier into the
 * values written in the default language: a single value by the dictionary, a cell that joins values by the cells counted in the
 * files. A cell that joins values in a way the files never showed is not in the table and is imported as the supplier wrote it.
 * A feature that is dropped has no column any more, and the pivot of a file in long layout keeps the kept names only.
 *
 * @phpstan-import-type Entry from FeatureProposal
 */
final readonly class FeatureProfileBinder
{
    /**
     * @param array<string, Entry>        $features     the dictionary of features as it will be stored
     * @param list<string>                $observed     the supplier names the deposit holds
     * @param array<string, list<string>> $combinations the cells that join several values, by supplier name
     *
     * @return array{profile: array<string, mixed>, files: list<array<string, mixed>>}
     */
    public function bind(SupplierModelDefinition $model, array $features, array $observed, array $combinations, string $defaultLocale): array
    {
        $profile = $model->profile;
        $columns = \is_array($profile['columns'] ?? null) ? $profile['columns'] : [];

        foreach ($columns as $header => $target) {
            if (\is_array($target) && 'feature' === ($target['field'] ?? null) && isset($features[(string) $header])) {
                unset($columns[$header]);
            }
        }

        $observedSet = array_flip($observed);
        $previous = [];
        $rules = [];

        foreach (\is_array($profile['rules'] ?? null) ? $profile['rules'] : [] as $rule) {
            if (\is_array($rule) && 'map' === ($rule['type'] ?? null) && !isset($rule['target']) && isset($features[(string) ($rule['column'] ?? '')])) {
                $previous[(string) $rule['column']] = array_map(strval(...), array_keys(\is_array($rule['values'] ?? null) ? $rule['values'] : []));

                continue;
            }

            $rules[] = $rule;
        }

        $kept = [];

        foreach ($features as $name => $entry) {
            $name = (string) $name;

            if (!$entry['keep'] || !isset($entry['names'][$defaultLocale])) {
                continue;
            }

            $kept[] = $name;

            if (!isset($observedSet[$name])) {
                continue;
            }

            $columns[$name] = ['field' => 'feature', 'name' => $entry['names'][$defaultLocale]];
            $map = $this->map($entry, $defaultLocale, [...($combinations[$name] ?? []), ...($previous[$name] ?? [])]);

            if ([] !== $map) {
                $rules[] = ['type' => 'map', 'column' => $name, 'values' => $map];
            }
        }

        $profile['columns'] = $columns;
        $profile['rules'] = $rules;

        return ['profile' => $profile, 'files' => $this->files($model, $kept, $columns, $rules, $profile)];
    }

    /**
     * @param Entry        $entry
     * @param list<string> $cells the cells that join values: counted in the deposit, or already in the table
     *
     * @return array<string, string>
     */
    private function map(array $entry, string $defaultLocale, array $cells): array
    {
        $map = [];

        foreach ($entry['values'] as $source => $texts) {
            $source = (string) $source;

            if (isset($texts[$defaultLocale]) && $texts[$defaultLocale] !== $source) {
                $map[$source] = $texts[$defaultLocale];
            }
        }

        foreach (array_values(array_unique($cells)) as $cell) {
            $parts = ValueSplitter::parts($cell, $entry['separator']);

            if (\count($parts) < 2) {
                continue;
            }

            $joined = implode(ValueSplitter::SEPARATOR, array_map(static fn (string $part): string => $entry['values'][$part][$defaultLocale] ?? $part, $parts));

            if ($joined !== $cell) {
                $map[$cell] = $joined;
            }
        }

        return \array_slice($map, 0, Limits::MAP_ENTRIES_PER_COLUMN, true);
    }

    /**
     * @param list<string>         $kept
     * @param array<string, mixed> $columns
     * @param list<mixed>          $rules
     * @param array<string, mixed> $profile
     *
     * @return list<array<string, mixed>>
     */
    private function files(SupplierModelDefinition $model, array $kept, array $columns, array $rules, array $profile): array
    {
        $named = array_map(strval(...), array_keys($columns));

        foreach ($rules as $rule) {
            if (\is_array($rule) && isset($rule['column'])) {
                $named[] = (string) $rule['column'];
            }
        }

        $grouping = \is_array($profile['grouping'] ?? null) ? $profile['grouping'] : [];

        foreach (\is_array($grouping['keyColumns'] ?? null) ? $grouping['keyColumns'] : [] as $column) {
            $named[] = (string) $column;
        }

        if (isset($grouping['parentColumn'])) {
            $named[] = (string) $grouping['parentColumn'];
        }

        $keep = array_values(array_unique([...$kept, ...$named]));

        return array_map(static function (FileDefinition $file) use ($keep): array {
            $data = $file->toArray();

            if (FileLayout::Long === $file->layout) {
                $data['keep'] = $keep;
            }

            return $data;
        }, $model->files);
    }
}
