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
 *
 * A column that several files give belongs to the first file of the model that has it (the main file first, then
 * the others in the order of the model, the files of one definition in the order they are given). The cell of an
 * article is the one of the first file that has a value for it, whatever the file: a file in wide layout writes its cells
 * only where the cell is still empty, so an article the first file does not know takes the value of the next file, and
 * an article repeated in one file keeps its first line, and the lines left out are counted in the report, by file. A name of a file in long layout that is the name of such a
 * column is written in a column of its own, `<name> (feature)`. A cell left out because another value was kept, and a
 * value written under another column, are counted in the report, with the file that kept the cell and the file that lost.
 */
final readonly class DepositMerger
{
    public const FEATURE_SUFFIX = ' (feature)';

    /**
     * Prefix of the column name under which the work table remembers which file wrote a cell of a column that several
     * files give; a header cannot hold a NUL byte, so it never names a real column.
     */
    private const ORIGIN_PREFIX = "\0";

    private const ROWS_PER_BEAT = 1000;

    public function __construct(
        private WorkTable $table,
        private WorkSourceOpener $opener,
    ) {
    }

    /**
     * @param list<DepositSource>   $sources
     * @param \Closure(): void|null $beat    called for each file and every few rows
     */
    public function merge(string $batch, string $joinKey, array $sources, ?string $decimalSeparator = null, ?\Closure $beat = null): MergeReport
    {
        $report = new MergeReport();
        $report->addColumn($joinKey);

        $owners = [];

        if ([] !== $sources) {
            $owners[$joinKey] = $sources[0];
        }

        if ($this->hasLongFile($sources)) {
            $this->collectOwners($joinKey, $sources, $decimalSeparator, $owners, $beat);
        }

        $labels = array_map(static fn (DepositSource $source): string => $source->label(), $sources);

        foreach ($sources as $index => $source) {
            $this->mergeFile($batch, $joinKey, $source, $index, $labels, $report, $decimalSeparator, $owners, $beat);
        }

        return $report;
    }

    /**
     * @param list<DepositSource> $sources
     */
    private function hasLongFile(array $sources): bool
    {
        foreach ($sources as $source) {
            if (FileLayout::Long === $source->definition->layout) {
                return true;
            }
        }

        return false;
    }

    /**
     * The files in long layout need the columns of every file in wide layout, the ones that come after them included:
     * only the headers are read.
     *
     * @param list<DepositSource>          $sources
     * @param array<string, DepositSource> $owners  column => the first file that gives it
     */
    private function collectOwners(string $joinKey, array $sources, ?string $decimalSeparator, array &$owners, ?\Closure $beat): void
    {
        foreach ($sources as $source) {
            $definition = $source->definition;

            if (FileLayout::Long === $definition->layout) {
                continue;
            }

            null === $beat || $beat();

            foreach ($this->opener->open($source->path, $definition->sheet, $decimalSeparator, $definition->headerLines)->headers() as $header) {
                if ($header !== $definition->key) {
                    $owners[$header] ??= $source;
                }
            }
        }
    }

    /**
     * @param list<string>                 $labels the name of every file, by position in the merge
     * @param array<string, DepositSource> $owners column => the first file that gives it
     */
    private function mergeFile(string $batch, string $joinKey, DepositSource $source, int $index, array $labels, MergeReport $report, ?string $decimalSeparator, array &$owners, ?\Closure $beat): void
    {
        null === $beat || $beat();
        $definition = $source->definition;
        $reader = $this->opener->open($source->path, $definition->sheet, $decimalSeparator, $definition->headerLines);
        $headers = $reader->headers();
        $this->assertHeaders($joinKey, $source, $headers);
        $long = FileLayout::Long === $definition->layout;

        $shared = [];
        $ignored = [];
        $renamed = [];
        $featureCells = [];

        if (!$long) {
            foreach ($headers as $header) {
                $report->addColumn($header === $definition->key ? $joinKey : $header);

                if ($header === $definition->key) {
                    continue;
                }

                $owners[$header] ??= $source;

                if ($owners[$header] !== $source) {
                    $shared[$header] = $owners[$header];
                }
            }
        }

        $keep = null === $definition->keep ? null : array_flip($definition->keep);
        $slice = [];
        $seen = [];
        $repeated = 0;
        $repeatedExamples = [];
        $firstLine = true;

        foreach ($reader->rows() as $row) {
            if (0 === ++$report->rowsRead % self::ROWS_PER_BEAT && null !== $beat) {
                $beat();
            }

            if (null !== $row->problem) {
                ++$report->rowsUnreadable;
                $report->addProblem(\sprintf('%s line %d: %s', $source->label(), $row->lineNumber, $this->describe($row)));

                continue;
            }

            if ($firstLine && !$long) {
                $firstLine = false;

                if (1 === $definition->headerLines && $this->isLabelLine($row->cells, $definition->key)) {
                    ++$report->rowsOfLabels;
                    $report->addLabelLine($source->label(), $row->lineNumber, $row->cells[$definition->key]);

                    continue;
                }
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

            if (!$long) {
                if (isset($seen[$key])) {
                    ++$repeated;

                    if (\count($repeatedExamples) < RepeatedReferences::MAX_EXAMPLES && !\in_array($key, $repeatedExamples, true)) {
                        $repeatedExamples[] = $key;
                    }
                } else {
                    $seen[$key] = true;
                }
            }

            if ($long) {
                $name = $row->cells[(string) $definition->nameColumn] ?? '';
                $value = $row->cells[(string) $definition->valueColumn] ?? '';

                if ('' === $name || (null !== $keep && !isset($keep[$name]))) {
                    ++$report->namesDropped;

                    continue;
                }

                if ('' === $value) {
                    continue;
                }

                $column = $renamed[$name] ??= $this->columnOfName($name, $owners);

                if ($column !== $name) {
                    $featureCells[$name] = ($featureCells[$name] ?? 0) + 1;
                }

                $report->addColumn($column);
                $slice[] = [$key, $column, $value];
            } else {
                $slice[] = [$key, $joinKey, $key];

                foreach ($row->cells as $header => $value) {
                    if ((string) $header === $definition->key || '' === $value) {
                        continue;
                    }

                    $slice[] = [$key, (string) $header, $value];
                }
            }

            if (\count($slice) >= WorkTable::INSERT_CHUNK) {
                $this->flush($batch, $slice, $long, $shared, $index, $labels, $ignored, $report);
                $slice = [];
            }
        }

        $this->flush($batch, $slice, $long, $shared, $index, $labels, $ignored, $report);

        unset($seen);
        $report->addRepeatedReferences($source->label(), $repeated, $repeatedExamples);

        foreach ($ignored as $cell => $cells) {
            [$column, $keptBy] = explode("\0", (string) $cell, 2);
            $report->addIgnoredCells($column, $keptBy, $source->label(), $cells);
        }

        foreach ($featureCells as $name => $cells) {
            $report->addFeatureCells((string) $name, $owners[(string) $name]->label(), $source->label(), $renamed[(string) $name], $cells);
        }
    }

    /**
     * The line under the header that names what each column holds, "(article code)" under the reference, "(text)" under the
     * others. It belongs to the header of the file, not to the articles. The header of two lines is not the way to read it:
     * the columns would be named after the labels ("Reference (article code)") and the profile of the model would not find
     * them. Left out only when nothing in it can be an article: the reference cell is filled, every filled cell is a text
     * between brackets, and no cell holds a digit (a reference, a quantity, a price or a weight always has one). The caller
     * asks it of the first line under a header of one line only, and the merge says which line it left out.
     *
     * @param array<string, string> $cells
     */
    private function isLabelLine(array $cells, string $key): bool
    {
        if ('' === trim($cells[$key] ?? '')) {
            return false;
        }

        foreach ($cells as $value) {
            $value = trim($value);

            if ('' !== $value && (1 !== preg_match('/^\(.+\)$/u', $value) || 1 === preg_match('/\d/u', $value))) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<array{0: string, 1: string, 2: string}> $slice
     * @param array<string, DepositSource>                 $shared  the columns an earlier file gives too, by the first file that gives them
     * @param list<string>                                 $labels  the name of every file, by position in the merge
     * @param array<string, int>                           $ignored by column and file that kept the cell: cells left out because the cell held another value
     */
    private function flush(string $batch, array $slice, bool $long, array $shared, int $index, array $labels, array &$ignored, MergeReport $report): void
    {
        if ([] === $slice) {
            return;
        }

        $report->cellsWritten += \count($slice);

        if ($long) {
            $this->table->insert($batch, $slice, true);

            return;
        }

        $contested = array_values(array_filter($slice, static fn (array $cell): bool => isset($shared[$cell[1]])));

        if ([] !== $contested) {
            $wanted = [];

            foreach ($contested as [$key, $column]) {
                $wanted[] = [$key, $column];
                $wanted[] = [$key, self::ORIGIN_PREFIX.$column];
            }

            $existing = $this->table->existing($batch, $wanted);

            foreach ($contested as [$key, $column, $value]) {
                $kept = $existing[$key."\0".$column] ?? null;

                if (null === $kept || $kept === $value) {
                    continue;
                }

                $origin = $existing[$key."\0".self::ORIGIN_PREFIX.$column] ?? null;

                if ((string) $index === $origin) {
                    continue;
                }

                $keptBy = null === $origin ? $shared[$column]->label() : $labels[(int) $origin];
                $ignored[$column."\0".$keptBy] = ($ignored[$column."\0".$keptBy] ?? 0) + 1;
            }

            foreach ($contested as [$key, $column]) {
                if (!isset($existing[$key."\0".$column])) {
                    $slice[] = [$key, self::ORIGIN_PREFIX.$column, (string) $index];
                }
            }
        }

        $this->table->insert($batch, $slice, false, true);
    }

    /**
     * The column a name of a file in long layout is written in: its own name, unless a file in wide layout has a column
     * of that name (the key included), in which case the characteristic is a column apart.
     *
     * @param array<string, DepositSource> $owners
     */
    private function columnOfName(string $name, array $owners): string
    {
        if (!isset($owners[$name])) {
            return $name;
        }

        $column = $name.self::FEATURE_SUFFIX;

        while (isset($owners[$column])) {
            $column .= self::FEATURE_SUFFIX;
        }

        return $column;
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
                throw new InvalidSupplierModel(\sprintf('The file "%s" has no column "%s"', $source->label(), $column));
            }
        }

        if (FileLayout::Wide === $definition->layout && $joinKey !== $definition->key && \in_array($joinKey, $headers, true)) {
            throw new InvalidSupplierModel(\sprintf('The file "%s" has a column "%s", which is the name of the join key', $source->label(), $joinKey));
        }
    }

    private function describe(SourceRow $row): string
    {
        return strtr((string) $row->problem, array_map('strval', $row->problemParameters));
    }
}
