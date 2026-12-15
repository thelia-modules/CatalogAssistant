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

/**
 * A column that several files of the deposit give, for one file whose values stayed: the files that lost against it, how many cells that concerns.
 */
#[Exclude]
final readonly class ColumnCollision
{
    /**
     * @param string       $keptBy       the name of the file whose value stayed in the work file
     * @param list<string> $ignoredFiles the names of the files in wide layout whose value was left out
     * @param int          $ignoredCells their cells of that column, left out
     * @param list<string> $featureFiles the names of the files in long layout that have a name equal to the column
     * @param int          $featureCells their values, written in the column named `$featureColumn` instead
     */
    public function __construct(
        public string $column,
        public string $keptBy,
        public array $ignoredFiles,
        public int $ignoredCells,
        public ?string $featureColumn,
        public array $featureFiles,
        public int $featureCells,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            (string) ($data['column'] ?? ''),
            (string) ($data['keptBy'] ?? ''),
            self::strings($data['ignoredFiles'] ?? null),
            (int) ($data['ignoredCells'] ?? 0),
            isset($data['featureColumn']) && \is_string($data['featureColumn']) ? $data['featureColumn'] : null,
            self::strings($data['featureFiles'] ?? null),
            (int) ($data['featureCells'] ?? 0),
        );
    }

    /**
     * @return array{column: string, keptBy: string, ignoredFiles: list<string>, ignoredCells: int, featureColumn: ?string, featureFiles: list<string>, featureCells: int}
     */
    public function toArray(): array
    {
        return [
            'column' => $this->column,
            'keptBy' => $this->keptBy,
            'ignoredFiles' => $this->ignoredFiles,
            'ignoredCells' => $this->ignoredCells,
            'featureColumn' => $this->featureColumn,
            'featureFiles' => $this->featureFiles,
            'featureCells' => $this->featureCells,
        ];
    }

    public function cells(): int
    {
        return $this->ignoredCells + $this->featureCells;
    }

    /**
     * @return list<string>
     */
    private static function strings(mixed $value): array
    {
        return \is_array($value) ? array_values(array_filter($value, \is_string(...))) : [];
    }
}
