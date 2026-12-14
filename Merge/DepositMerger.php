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

use CatalogAssistant\Supplier\FileLayout;
use CatalogAssistant\Supplier\InvalidSupplierModel;
use CsvImporter\Reader\SourceRow;

/**
 * Reads each file of a deposit as a stream and writes its cells in the work table: the file in
 * wide layout cell by cell, the file in long layout pivoted so that each retained name is a column.
 * Rows are filtered before they are written. Nothing but one slice of cells is held in memory.
 */
final readonly class DepositMerger
{
    public function __construct(
        private WorkTable $table,
        private WorkSourceOpener $opener,
    ) {
    }

    /**
     * @param list<DepositSource> $sources
     */
    public function merge(string $batch, string $joinKey, array $sources, ?string $decimalSeparator = null): MergeReport
    {
        $report = new MergeReport();
        $report->addColumn($joinKey);

        foreach ($sources as $source) {
            $this->mergeFile($batch, $joinKey, $source, $report, $decimalSeparator);
        }

        return $report;
    }

    private function mergeFile(string $batch, string $joinKey, DepositSource $source, MergeReport $report, ?string $decimalSeparator): void
    {
        $definition = $source->definition;
        $reader = $this->opener->open($source->path, $definition->sheet, $decimalSeparator);
        $headers = $reader->headers();
        $this->assertHeaders($joinKey, $source, $headers);
        $long = FileLayout::Long === $definition->layout;

        if (!$long) {
            foreach ($headers as $header) {
                $report->addColumn($header === $definition->key ? $joinKey : $header);
            }
        }

        $keep = null === $definition->keep ? null : array_flip($definition->keep);
        $slice = [];

        foreach ($reader->rows() as $row) {
            ++$report->rowsRead;

            if (null !== $row->problem) {
                ++$report->rowsUnreadable;
                $report->addProblem(\sprintf('%s line %d: %s', basename($source->path), $row->lineNumber, $this->describe($row)));

                continue;
            }

            $key = $row->cells[$definition->key] ?? '';

            if ('' === $key) {
                ++$report->rowsWithoutKey;

                continue;
            }

            if (null !== $source->filter && !($source->filter)($row->cells)) {
                ++$report->rowsFiltered;

                continue;
            }

            ++$report->rowsKept;

            if ($long) {
                $name = $row->cells[(string) $definition->nameColumn] ?? '';
                $value = $row->cells[(string) $definition->valueColumn] ?? '';

                if ('' === $name || $name === $joinKey || (null !== $keep && !isset($keep[$name]))) {
                    ++$report->namesDropped;

                    continue;
                }

                if ('' === $value) {
                    continue;
                }

                $report->addColumn($name);
                $slice[] = [$key, $name, $value];
            } else {
                $slice[] = [$key, $joinKey, $key];

                foreach ($row->cells as $header => $value) {
                    if ((string) $header !== $definition->key && '' !== $value) {
                        $slice[] = [$key, (string) $header, $value];
                    }
                }
            }

            if (\count($slice) >= WorkTable::INSERT_CHUNK) {
                $report->cellsWritten += \count($slice);
                $this->table->insert($batch, $slice, $long);
                $slice = [];
            }
        }

        $report->cellsWritten += \count($slice);
        $this->table->insert($batch, $slice, $long);
    }

    /**
     * @param list<string> $headers
     */
    private function assertHeaders(string $joinKey, DepositSource $source, array $headers): void
    {
        $definition = $source->definition;
        $needed = [$definition->key];

        if (FileLayout::Long === $definition->layout) {
            array_push($needed, (string) $definition->nameColumn, (string) $definition->valueColumn);
        }

        foreach ($needed as $column) {
            if (!\in_array($column, $headers, true)) {
                throw new InvalidSupplierModel(\sprintf('The file "%s" has no column "%s"', basename($source->path), $column));
            }
        }

        if (FileLayout::Wide === $definition->layout && $joinKey !== $definition->key && \in_array($joinKey, $headers, true)) {
            throw new InvalidSupplierModel(\sprintf('The file "%s" has a column "%s", which is the name of the join key', basename($source->path), $joinKey));
        }
    }

    private function describe(SourceRow $row): string
    {
        return strtr((string) $row->problem, array_map('strval', $row->problemParameters));
    }
}
