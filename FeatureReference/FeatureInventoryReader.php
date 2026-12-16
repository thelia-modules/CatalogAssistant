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

use CatalogAssistant\Merge\WorkSourceOpener;
use CatalogAssistant\Merge\WorkTable;
use CatalogAssistant\Model\Map\WorkRowTableMap;
use CatalogAssistant\Recognition\SupplierRecognizer;
use CatalogAssistant\Supplier\FileDefinition;
use CatalogAssistant\Supplier\FileLayout;
use CatalogAssistant\Supplier\InvalidSupplierModel;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use Propel\Runtime\Propel;

/**
 * Lists the features of the files of a deposit, with the number of articles that carry each, their distinct values
 * and the cells that join several values. A file in long layout is joined in the work table the way the merge
 * does it, so that the cells counted are the cells of the work file; a file in wide layout is read as a stream.
 * Nothing but the distinct cells of a feature is kept in memory, up to a bound.
 */
final readonly class FeatureInventoryReader
{
    public function __construct(
        private WorkSourceOpener $opener,
        private WorkTable $table,
    ) {
    }

    /**
     * @param list<string>          $paths the files of the deposit
     * @param array<string, string> $names the name a file is known by, by path: the name patterns of the model are matched against it, and a file not listed is matched by its own path
     *
     * @throws InvalidSupplierModel
     */
    public function read(SupplierModelDefinition $model, array $paths, array $names = []): FeatureInventory
    {
        $columns = \is_array($model->profile['columns'] ?? null) ? $model->profile['columns'] : [];
        $notFeatures = [];
        $featureColumns = [];

        foreach ($columns as $header => $target) {
            if (!\is_array($target)) {
                continue;
            }

            if ('feature' === ($target['field'] ?? null)) {
                $featureColumns[(string) $header] = true;
            } else {
                $notFeatures[(string) $header] = true;
            }
        }

        $known = $model->dictionaries['features'];
        $candidate = static fn (string $name): bool => !isset($notFeatures[$name]) && $name !== $model->joinKey;

        $cells = [];
        $articles = [];
        $truncated = [];
        $batch = null;

        try {
            foreach ($model->files as $definition) {
                foreach ($this->pathsOf($definition, $paths, $names) as $path) {
                    $source = $this->opener->open($path, $definition->sheet, $model->decimalSeparator, $definition->headerLines);
                    $headers = $source->headers();
                    $this->assertHeaders($definition, $headers, $names[$path] ?? basename($path));

                    if (FileLayout::Long === $definition->layout) {
                        $batch ??= $this->table->newBatch();
                        $this->collectLong($batch, $source->rows(), $definition, $candidate);

                        continue;
                    }

                    $wanted = array_values(array_filter($headers, static fn (string $header): bool => $header !== $definition->key && $candidate($header) && (isset($featureColumns[$header]) || isset($known[$header]))));
                    $this->collectWide($source->rows(), $wanted, $cells, $articles, $truncated);
                }
            }

            if (null !== $batch) {
                $this->readLong($batch, $cells, $articles, $truncated);
            }
        } finally {
            if (null !== $batch) {
                $this->table->purge($batch);
            }
        }

        $features = [];

        foreach ($cells as $name => $counted) {
            $separator = $known[(string) $name]['separator'] ?? null;
            $values = [];
            $combinations = [];

            foreach ($counted as $cell => $count) {
                $parts = ValueSplitter::parts((string) $cell, $separator);

                foreach ($parts as $part) {
                    $values[$part] = ($values[$part] ?? 0) + $count;
                }

                if (\count($parts) > 1) {
                    $combinations[] = (string) $cell;
                }
            }

            uksort($values, static fn (string|int $left, string|int $right): int => [$values[$right], (string) $left] <=> [$values[$left], (string) $right]);
            $features[(string) $name] = new SourceFeature((string) $name, $articles[$name] ?? 0, $values, $combinations, $truncated[$name] ?? false);
        }

        return new FeatureInventory($features);
    }

    /**
     * @param list<string>          $paths
     * @param array<string, string> $names
     *
     * @return list<string>
     */
    private function pathsOf(FileDefinition $definition, array $paths, array $names): array
    {
        return array_values(array_filter($paths, static fn (string $path): bool => null === $definition->pattern || SupplierRecognizer::matches($definition->pattern, $names[$path] ?? $path)));
    }

    /**
     * @param list<string> $headers
     */
    private function assertHeaders(FileDefinition $definition, array $headers, string $label): void
    {
        $needed = [$definition->key];

        if (FileLayout::Long === $definition->layout) {
            array_push($needed, (string) $definition->nameColumn, (string) $definition->valueColumn);
        }

        foreach ($needed as $column) {
            if (!\in_array($column, $headers, true)) {
                throw new InvalidSupplierModel(\sprintf('The file "%s" has no column "%s"', $label, $column));
            }
        }
    }

    /**
     * @param iterable<\CsvImporter\Reader\SourceRow> $rows
     * @param \Closure(string): bool                  $candidate
     */
    private function collectLong(string $batch, iterable $rows, FileDefinition $definition, \Closure $candidate): void
    {
        $slice = [];

        foreach ($rows as $row) {
            if (null !== $row->problem) {
                continue;
            }

            $key = $row->cells[$definition->key] ?? '';
            $name = $row->cells[(string) $definition->nameColumn] ?? '';
            $value = $row->cells[(string) $definition->valueColumn] ?? '';

            if ('' === $key || '' === $name || '' === $value || \strlen($key) > 255 || \strlen($name) > 255 || !$candidate($name)) {
                continue;
            }

            $slice[] = [$key, $name, $value];

            if (\count($slice) >= WorkTable::INSERT_CHUNK) {
                $this->table->insert($batch, $slice, true);
                $slice = [];
            }
        }

        if ([] !== $slice) {
            $this->table->insert($batch, $slice, true);
        }
    }

    /**
     * @param array<string, array<string, int>> $cells
     * @param array<string, int>                $articles
     * @param array<string, bool>               $truncated
     */
    private function readLong(string $batch, array &$cells, array &$articles, array &$truncated): void
    {
        $statement = Propel::getWriteConnection(WorkRowTableMap::DATABASE_NAME)->prepare(
            'SELECT `column_name`, `value`, COUNT(*) AS `articles` FROM `catalog_assistant_work_row` WHERE `batch` = ? GROUP BY `column_name`, `value` ORDER BY `column_name`, `articles` DESC, `value`',
        );
        $statement->execute([$batch]);

        while (false !== ($row = $statement->fetch(\PDO::FETCH_NUM))) {
            $this->count((string) $row[0], (string) $row[1], (int) $row[2], $cells, $articles, $truncated);
        }
    }

    /**
     * @param iterable<\CsvImporter\Reader\SourceRow> $rows
     * @param list<string>                            $wanted
     * @param array<string, array<string, int>>       $cells
     * @param array<string, int>                      $articles
     * @param array<string, bool>                     $truncated
     */
    private function collectWide(iterable $rows, array $wanted, array &$cells, array &$articles, array &$truncated): void
    {
        if ([] === $wanted) {
            return;
        }

        foreach ($rows as $row) {
            if (null !== $row->problem) {
                continue;
            }

            foreach ($wanted as $header) {
                $cell = trim($row->cells[$header] ?? '');

                if ('' !== $cell) {
                    $this->count($header, $cell, 1, $cells, $articles, $truncated);
                }
            }
        }
    }

    /**
     * @param array<string, array<string, int>> $cells
     * @param array<string, int>                $articles
     * @param array<string, bool>               $truncated
     */
    private function count(string $name, string $cell, int $count, array &$cells, array &$articles, array &$truncated): void
    {
        $articles[$name] = ($articles[$name] ?? 0) + $count;
        $cells[$name] ??= [];

        if (isset($cells[$name][$cell])) {
            $cells[$name][$cell] += $count;
        } elseif (\count($cells[$name]) < Limits::TRACKED_CELLS_PER_FEATURE) {
            $cells[$name][$cell] = $count;
        } else {
            $truncated[$name] = true;
        }
    }
}
