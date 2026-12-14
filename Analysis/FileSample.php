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

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * What the module learned of one file by reading it once: the headers, a varied sample of lines, the values
 * of the columns that hold few of them, and the lines that look like they are not articles.
 */
#[Exclude]
final readonly class FileSample
{
    /**
     * @param list<string>                                                     $headers
     * @param list<array{line: int, cells: array<string, string>}>             $rows     the sample, in file order
     * @param array<string, array{values: array<string, int>, complete: bool}> $distinct by header: value => number of rows; complete is false when the column holds more distinct values than are tracked
     */
    public function __construct(
        public string $name,
        public array $headers,
        public int $rowCount,
        public int $unreadableRows,
        public array $rows,
        public array $distinct,
    ) {
    }

    /**
     * The sample as text for the AI, within the bounds of the sample and of the distinct values.
     */
    public function render(int $index): string
    {
        $lines = [
            \sprintf('File %d: %s', $index, $this->name),
            \sprintf('Rows: %d', $this->rowCount),
            'Headers: '.implode(' | ', $this->headers),
        ];

        $lines[] = 'Columns with few distinct values (value x number of rows):';
        $budget = AnalysisBounds::DISTINCT_CHARACTERS_PER_FILE;

        $columns = array_filter($this->distinct, static fn (array $column): bool => $column['complete'] && [] !== $column['values'] && \count($column['values']) <= AnalysisBounds::DISTINCT_SENT);
        uasort($columns, static fn (array $left, array $right): int => \count($left['values']) <=> \count($right['values']));

        foreach ($columns as $header => $column) {
            $parts = [];

            foreach ($column['values'] as $value => $count) {
                $parts[] = \sprintf('%s x%d', $value, $count);
            }

            $line = \sprintf('- %s: %s', $header, implode(' | ', $parts));
            $budget -= mb_strlen($line);

            if ($budget < 0) {
                break;
            }

            $lines[] = $line;
        }

        $lines[] = 'Sample lines (line number of the file, then the non empty cells):';
        $kept = [];
        $budget = AnalysisBounds::SAMPLE_CHARACTERS_PER_FILE;

        foreach ($this->rows as $row) {
            $cells = [];

            foreach ($row['cells'] as $header => $value) {
                if ('' !== $value) {
                    $cells[$header] = mb_strimwidth($value, 0, AnalysisBounds::CELL_CHARACTERS, '...', 'UTF-8');
                }
            }

            $line = \sprintf('[%d] %s', $row['line'], json_encode($cells, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE));
            $budget -= mb_strlen($line);

            if ($budget < 0) {
                break;
            }

            $kept[] = $line;
        }

        return implode("\n", [...$lines, ...$kept]);
    }
}
