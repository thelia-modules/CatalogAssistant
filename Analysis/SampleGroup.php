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
 * The one sample that stands for several files of the same nature, built one file at a time so that only what is
 * sent is held: the union of the headers and of the values, the headers every file holds, and a few lines of each,
 * within the bounds of the sample of a single file.
 */
#[Exclude]
final class SampleGroup
{
    private const SAMPLE_ROWS = AnalysisBounds::SAMPLE_HEAD_ROWS + AnalysisBounds::SAMPLE_SPREAD_ROWS + AnalysisBounds::SAMPLE_TAIL_ROWS;

    private ?string $name = null;
    private int $headerLines = 1;
    private int $rowCount = 0;
    private int $unreadableRows = 0;

    /** @var list<string> */
    private array $fileNames = [];

    /** @var array<string, true> */
    private array $headers = [];

    /** @var list<string>|null */
    private ?array $shared = null;

    /** @var list<array{line: int, cells: array<string, string>}> */
    private array $rows = [];

    /** @var array<string, array<string, int>> */
    private array $values = [];

    /** @var array<string, true> headers with too many distinct values to be listed */
    private array $overflowed = [];

    /**
     * @param int $files the files the group will hold, which says how many lines each one brings
     */
    public function __construct(private readonly int $files)
    {
    }

    public function add(FileSample $sample): void
    {
        $this->name ??= $sample->name;
        $this->headerLines = $sample->headerLines;
        $this->fileNames[] = $sample->name;
        $this->rowCount += $sample->rowCount;
        $this->unreadableRows += $sample->unreadableRows;
        $this->shared = null === $this->shared ? $sample->headers : array_values(array_intersect($this->shared, $sample->headers));

        foreach ($sample->headers as $header) {
            $this->headers[$header] = true;
        }

        $share = max(1, intdiv(self::SAMPLE_ROWS, max(1, $this->files)));

        for ($position = 0, $count = \count($sample->rows); $position < min($share, $count) && \count($this->rows) < self::SAMPLE_ROWS; ++$position) {
            $this->rows[] = $sample->rows[intdiv($position * $count, min($share, $count))];
        }

        foreach ($sample->distinct as $header => $column) {
            if (!$column['complete']) {
                $this->overflowed[$header] = true;
                unset($this->values[$header]);
            }

            if (isset($this->overflowed[$header])) {
                continue;
            }

            foreach ($column['values'] as $value => $rows) {
                $this->values[$header][$value] = ($this->values[$header][$value] ?? 0) + $rows;
            }

            if (\count($this->values[$header] ?? []) > AnalysisBounds::DISTINCT_TRACKED) {
                $this->overflowed[$header] = true;
                unset($this->values[$header]);
            }
        }
    }

    public function sample(): FileSample
    {
        $headers = array_map(strval(...), array_keys($this->headers));
        $distinct = [];

        foreach ($headers as $header) {
            $complete = !isset($this->overflowed[$header]);
            $distinct[$header] = ['values' => $complete ? ($this->values[$header] ?? []) : [], 'complete' => $complete];
        }

        return new FileSample((string) $this->name, $headers, $this->rowCount, $this->unreadableRows, $this->rows, $distinct, null, $this->headerLines, $this->fileNames, $this->shared ?? []);
    }
}
