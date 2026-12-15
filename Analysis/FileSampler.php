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

/**
 * Reads a file once, as a stream, and keeps what the analysis needs: a sample that is varied (the start, lines
 * spread over the file, the end), the number of rows, and the distinct values of the columns that have few.
 */
final readonly class FileSampler
{
    public function __construct(private WorkSourceOpener $opener)
    {
    }

    /**
     * @return list<string>
     *
     * @throws \CsvImporter\Reader\UnreadableFileException
     */
    public function headersOf(DepositInput $input, ?string $sheet = null): array
    {
        return $this->opener->open($input->path, $sheet)->headers();
    }

    /**
     * @param int|null $maxRows stops reading after this many readable rows: the sample then holds the start of the file and its row count is the number read, not the size of the file; null reads the whole file
     *
     * @throws \CsvImporter\Reader\UnreadableFileException
     */
    public function sample(DepositInput $input, ?string $sheet = null, ?string $decimalSeparator = null, ?int $maxRows = null): FileSample
    {
        $source = $this->opener->open($input->path, $sheet, $decimalSeparator);
        $headers = $source->headers();

        $rowCount = 0;
        $unreadable = 0;
        $head = [];
        $tail = [];
        $spread = [];
        $stride = 1;
        $distinct = [];
        $overflowed = [];

        foreach ($source->rows() as $row) {
            if (null !== $row->problem) {
                ++$unreadable;

                continue;
            }

            ++$rowCount;
            $cells = array_map(static fn (mixed $cell): string => (string) $cell, $row->cells);
            $entry = ['line' => $row->lineNumber, 'cells' => $this->shorten($cells)];

            if (\count($head) < AnalysisBounds::SAMPLE_HEAD_ROWS) {
                $head[] = $entry;
            } else {
                $tail[] = $entry;

                if (\count($tail) > AnalysisBounds::SAMPLE_TAIL_ROWS) {
                    $leaving = array_shift($tail);

                    if (0 === ($rowCount - 1 - AnalysisBounds::SAMPLE_TAIL_ROWS - AnalysisBounds::SAMPLE_HEAD_ROWS) % $stride) {
                        $spread[] = $leaving;
                    }

                    if (\count($spread) > 4 * AnalysisBounds::SAMPLE_SPREAD_ROWS) {
                        $spread = array_values(array_filter($spread, static fn (int $position): bool => 0 === $position % 2, \ARRAY_FILTER_USE_KEY));
                        $stride *= 2;
                    }
                }
            }

            foreach ($cells as $header => $value) {
                $this->track((string) $header, trim($value), $distinct, $overflowed);
            }

            if (null !== $maxRows && $rowCount >= $maxRows) {
                break;
            }
        }

        $spreadRows = $this->evenlyChosen($spread, AnalysisBounds::SAMPLE_SPREAD_ROWS);
        $rows = [...$head, ...$spreadRows, ...$tail];
        usort($rows, static fn (array $left, array $right): int => $left['line'] <=> $right['line']);

        $columns = [];

        foreach ($headers as $header) {
            $values = $distinct[$header] ?? [];
            $complete = !isset($overflowed[$header]);
            $columns[$header] = ['values' => $complete ? $values : [], 'complete' => $complete];
        }

        return new FileSample($input->name, $headers, $rowCount, $unreadable, $rows, $columns);
    }

    /**
     * @param array<string, string> $cells
     *
     * @return array<string, string>
     */
    private function shorten(array $cells): array
    {
        return array_map(static fn (string $value): string => mb_strimwidth($value, 0, AnalysisBounds::CELL_CHARACTERS, '...', 'UTF-8'), $cells);
    }

    /**
     * @param array<string, array<string, int>> $distinct
     * @param array<string, true>               $overflowed
     */
    private function track(string $header, string $value, array &$distinct, array &$overflowed): void
    {
        if ('' === $value || isset($overflowed[$header])) {
            return;
        }

        if (mb_strlen($value) > AnalysisBounds::DISTINCT_VALUE_CHARACTERS) {
            $overflowed[$header] = true;
            unset($distinct[$header]);

            return;
        }

        if (!isset($distinct[$header][$value]) && \count($distinct[$header] ?? []) >= AnalysisBounds::DISTINCT_TRACKED) {
            $overflowed[$header] = true;
            unset($distinct[$header]);

            return;
        }

        $distinct[$header][$value] = ($distinct[$header][$value] ?? 0) + 1;
    }

    /**
     * @template T
     *
     * @param list<T> $items
     *
     * @return list<T>
     */
    private function evenlyChosen(array $items, int $wanted): array
    {
        $count = \count($items);

        if ($count <= $wanted) {
            return $items;
        }

        $chosen = [];

        for ($position = 0; $position < $wanted; ++$position) {
            $chosen[] = $items[(int) floor($position * $count / $wanted)];
        }

        return $chosen;
    }
}
