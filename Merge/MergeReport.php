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

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final class MergeReport
{
    public const MAX_PROBLEMS = 20;

    public int $rowsRead = 0;
    public int $rowsKept = 0;
    public int $rowsFiltered = 0;
    public int $rowsWithoutKey = 0;
    public int $rowsOfLabels = 0;
    public int $rowsUnreadable = 0;
    public int $namesDropped = 0;
    public int $cellsWritten = 0;

    /** @var list<string> */
    public array $columns = [];

    /** @var list<string> */
    public array $problems = [];

    /** @var array<string, ColumnCollision> by column name and file that keeps it */
    private array $collisions = [];

    /** @var list<RepeatedReferences> */
    private array $repeatedReferences = [];

    /** @var list<LabelLine> */
    private array $labelLines = [];

    /** @var list<string> */
    private array $unmatchedFiles = [];

    /**
     * A file of the deposit that no file of the model reads: it is not part of the merge.
     */
    public function addUnmatchedFile(string $name): void
    {
        $this->unmatchedFiles[] = $name;
    }

    /**
     * @return list<string> in the order of the deposit
     */
    public function unmatchedFiles(): array
    {
        return $this->unmatchedFiles;
    }

    public function addColumn(string $column): void
    {
        if (!\in_array($column, $this->columns, true)) {
            $this->columns[] = $column;
        }
    }

    public function addProblem(string $problem): void
    {
        if (\count($this->problems) < self::MAX_PROBLEMS) {
            $this->problems[] = $problem;
        }
    }

    /**
     * Cells of a file in wide layout left out because a file merged before it kept the cell.
     */
    public function addIgnoredCells(string $column, string $keptBy, string $file, int $cells): void
    {
        if ($cells < 1) {
            return;
        }

        $slot = $column."\0".$keptBy;
        $known = $this->collisions[$slot] ?? null;

        $this->collisions[$slot] = new ColumnCollision(
            $column,
            $keptBy,
            self::withFile($known->ignoredFiles ?? [], $file),
            ($known->ignoredCells ?? 0) + $cells,
            $known?->featureColumn,
            $known->featureFiles ?? [],
            $known->featureCells ?? 0,
        );
    }

    /**
     * Values of a file in long layout that were written in `$featureColumn` because a file in wide layout has the column.
     */
    public function addFeatureCells(string $column, string $keptBy, string $file, string $featureColumn, int $cells): void
    {
        if ($cells < 1) {
            return;
        }

        $slot = $column."\0".$keptBy;
        $known = $this->collisions[$slot] ?? null;

        $this->collisions[$slot] = new ColumnCollision(
            $column,
            $keptBy,
            $known->ignoredFiles ?? [],
            $known->ignoredCells ?? 0,
            $featureColumn,
            self::withFile($known->featureFiles ?? [], $file),
            ($known->featureCells ?? 0) + $cells,
        );
    }

    /**
     * @param list<string> $examples
     */
    public function addRepeatedReferences(string $file, int $rows, array $examples): void
    {
        if ($rows < 1) {
            return;
        }

        $this->repeatedReferences[] = new RepeatedReferences($file, $rows, \array_slice($examples, 0, RepeatedReferences::MAX_EXAMPLES));
    }

    public function addLabelLine(string $file, int $line, string $key): void
    {
        $this->labelLines[] = new LabelLine($file, $line, $key);
    }

    /**
     * @return list<LabelLine> in the order of the files
     */
    public function labelLines(): array
    {
        return $this->labelLines;
    }

    /**
     * @return list<RepeatedReferences> in the order of the files
     */
    public function repeatedReferences(): array
    {
        return $this->repeatedReferences;
    }

    /**
     * @return list<ColumnCollision> in the order the collisions were met
     */
    public function collisions(): array
    {
        return array_values($this->collisions);
    }

    /**
     * @param list<string> $files
     *
     * @return list<string>
     */
    private static function withFile(array $files, string $file): array
    {
        return \in_array($file, $files, true) ? $files : [...$files, $file];
    }
}
