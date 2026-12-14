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
    public int $rowsUnreadable = 0;
    public int $namesDropped = 0;
    public int $cellsWritten = 0;

    /** @var list<string> */
    public array $columns = [];

    /** @var list<string> */
    public array $problems = [];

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
}
