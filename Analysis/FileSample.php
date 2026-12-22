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
     * @param list<array{line: int, cells: array<string, string>}>             $rows           the sample, in file order
     * @param array<string, array{values: array<string, int>, complete: bool}> $distinct       by header: value => number of rows; complete is false when the column holds more distinct values than are tracked
     * @param self|null                                                        $twoLineReading the same file read with a header of two lines, offered when the first two lines may be one header
     * @param int                                                              $headerLines    the lines the headers were read from
     * @param list<string>                                                     $fileNames      the files this sample stands for when it stands for a group (see SampleGroup), empty for one file
     * @param list<string>                                                     $shared         the headers every file of the group holds, empty for one file
     */
    public function __construct(
        public string $name,
        public array $headers,
        public int $rowCount,
        public int $unreadableRows,
        public array $rows,
        public array $distinct,
        public ?self $twoLineReading = null,
        public int $headerLines = 1,
        public array $fileNames = [],
        private array $shared = [],
    ) {
    }

    public function withTwoLineReading(self $reading): self
    {
        return new self($this->name, $this->headers, $this->rowCount, $this->unreadableRows, $this->rows, $this->distinct, $reading, $this->headerLines, $this->fileNames, $this->shared);
    }

    /**
     * @return list<string>
     */
    public function names(): array
    {
        return [] === $this->fileNames ? [$this->name] : $this->fileNames;
    }

    /**
     * The headers every file behind this sample holds: a key column must be one of them.
     *
     * @return list<string>
     */
    public function commonHeaders(): array
    {
        return [] === $this->fileNames ? $this->headers : $this->shared;
    }

    /**
     * The sample as read with a header of this many lines, null when the file was not read that way.
     */
    public function readingFor(int $headerLines): ?self
    {
        if ($this->headerLines === $headerLines) {
            return $this;
        }

        return 2 === $headerLines ? $this->twoLineReading : null;
    }

    /**
     * The sample as text for the AI, within the bounds of the sample and of the distinct values.
     */
    public function render(int $index): string
    {
        $group = [] !== $this->fileNames;
        $lines = [
            \sprintf('File %d: %s', $index, $this->name),
            \sprintf('Rows: %d', $this->rowCount),
            'Headers: '.($group ? self::listed($this->headers, ' | ', AnalysisBounds::HEADER_CHARACTERS_PER_GROUP) : implode(' | ', $this->headers)),
        ];

        if ($group) {
            array_splice($lines, 1, 0, [\sprintf('This entry stands for %d files of the same nature, described once: %s', \count($this->fileNames), self::listed($this->fileNames, ', ', AnalysisBounds::FILE_NAME_CHARACTERS_PER_GROUP))]);
            $lines[] = 'Headers every one of these files holds (the key, and in long layout the name and value columns, are among them): '.self::listed($this->shared, ' | ', AnalysisBounds::HEADER_CHARACTERS_PER_GROUP);
        }

        if (2 === $this->headerLines) {
            $lines[] = 'The header of this file spans its first two lines: a line of groups, then the line of the columns. Each header is the group, a space, then the column.';
        } elseif (null !== $this->twoLineReading) {
            $lines[] = 'If the first two lines of this file are one header (a line of groups over the line of the columns), the headers are: '.($group ? self::listed($this->twoLineReading->headers, ' | ', AnalysisBounds::HEADER_CHARACTERS_PER_GROUP) : implode(' | ', $this->twoLineReading->headers));
        }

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

    /**
     * @param list<string> $items
     */
    private static function listed(array $items, string $separator, int $budget): string
    {
        $kept = [];

        foreach ($items as $item) {
            $budget -= mb_strlen($item) + mb_strlen($separator);

            if ($budget < 0) {
                return implode($separator, $kept).\sprintf('%s(and %d more)', $separator, \count($items) - \count($kept));
            }

            $kept[] = $item;
        }

        return implode($separator, $kept);
    }
}
