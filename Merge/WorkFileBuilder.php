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

namespace CatalogAssistant\Merge;

use CatalogAssistant\Analysis\ProfileRows;
use CatalogAssistant\Recognition\SupplierRecognizer;
use CatalogAssistant\Supplier\InvalidSupplierModel;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CsvImporter\Mapping\CatalogField;

/**
 * From the files of a deposit to the work file: the one table the profile of the supplier model reads.
 */
final readonly class WorkFileBuilder
{
    /**
     * Reserved: when the profile gathers the rows into products by key columns, the work file holds this column, the
     * reference of the parent product computed by the grouping of the profile (the one the importer would compute),
     * so that the rules of the profile can read it. A file of the deposit cannot have a column of this name.
     */
    public const PARENT_REFERENCE_COLUMN = 'Assistant parent reference';

    public function __construct(
        private DepositMerger $merger,
        private WorkTable $table,
        private WorkFileStore $store,
    ) {
    }

    /**
     * @param list<string>                                         $paths   the files of the deposit
     * @param array<string, \Closure(array<string, string>): bool> $filters by role of file: false leaves the row out
     * @param array<string, string>                                $names   the name a file is known by, by path: the name patterns of the model are matched against it, and a file not listed is matched by its own name
     * @param \Closure(): void|null                                $beat    called between the steps of the work, so that a long one can tell it is alive
     */
    public function build(SupplierModelDefinition $model, array $paths, array $filters = [], array $names = [], ?\Closure $beat = null): BuiltDeposit
    {
        $sources = [];
        $read = [];

        foreach ($model->files as $definition) {
            $matching = array_values(array_filter($paths, static fn (string $path): bool => null === $definition->pattern || SupplierRecognizer::matches($definition->pattern, $names[$path] ?? $path)));

            if ([] === $matching) {
                throw new InvalidSupplierModel(\sprintf('No file of the deposit matches "%s"', (string) $definition->pattern));
            }

            foreach ($matching as $path) {
                $read[$path] = true;
                $sources[] = new DepositSource($path, $definition, $filters[$definition->role] ?? null, $names[$path] ?? null);
            }
        }

        $batch = $this->table->newBatch();

        try {
            $report = $this->merger->merge($batch, $model->joinKey, $sources, $model->decimalSeparator, $beat);

            foreach ($paths as $path) {
                if (!isset($read[$path])) {
                    $report->addUnmatchedFile($names[$path] ?? basename($path));
                }
            }

            $computed = $this->computedColumns($model);

            if ([] !== $computed) {
                if (\in_array(self::PARENT_REFERENCE_COLUMN, $report->columns, true)) {
                    throw new InvalidSupplierModel(\sprintf('A file of the deposit has a column "%s", which is reserved', self::PARENT_REFERENCE_COLUMN));
                }

                $report->addColumn(self::PARENT_REFERENCE_COLUMN);
            }

            $path = $this->store->pathFor($batch);
            $exported = $this->table->export($batch, $path, $report->columns, $model->joinKey, $computed, $beat);
        } finally {
            $this->table->purge($batch);
        }

        return new BuiltDeposit($path, $report, $exported['articles'], $exported['withoutRequiredColumn']);
    }

    /**
     * @return array<string, \Closure(array<string, string>): string>
     */
    private function computedColumns(SupplierModelDefinition $model): array
    {
        $grouping = ProfileRows::groupingOf($model);

        if (null === $grouping || null !== $grouping->parentColumn || [] === $grouping->keyColumns) {
            return [];
        }

        $fallbackColumn = null;

        foreach ($model->profile['columns'] ?? [] as $header => $target) {
            if (CatalogField::ProductReference->value === ($target['field'] ?? null)) {
                $fallbackColumn = (string) $header;

                break;
            }
        }

        return [self::PARENT_REFERENCE_COLUMN => static fn (array $cells): string => $grouping->parentReferenceOf($cells) ?? (null === $fallbackColumn ? '' : trim($cells[$fallbackColumn] ?? ''))];
    }
}
