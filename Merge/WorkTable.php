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

use CatalogAssistant\Model\Map\WorkRowTableMap;
use CsvImporter\Reader\CsvFormula;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;

/**
 * The table where the files of a deposit are merged: one row per cell, so that a file of any length
 * is written by batches and read back one article at a time, never held in memory. Keys and column names
 * are compared byte for byte: `DS393701` and `ds393701` are two articles.
 */
final readonly class WorkTable
{
    public const INSERT_CHUNK = 500;
    private const EXPORT_CHUNK = 500;
    private const PURGE_CHUNK = 5000;
    private const MAX_NAME_BYTES = 255;

    public function newBatch(): string
    {
        return bin2hex(random_bytes(8));
    }

    /**
     * Adds cells to a batch; a cell written twice keeps its last value, or, when the values are joined, holds
     * every distinct value in the order of the file, separated by the multiple-value separator of the import.
     *
     * @param list<array{0: string, 1: string, 2: string}> $cells article key, column, value
     */
    public function insert(string $batch, array $cells, bool $joinValues = false): void
    {
        $onDuplicate = $joinValues
            ? '`value` = IF(LOCATE(CONCAT(\'|\', VALUES(`value`), \'|\'), CONCAT(\'|\', `value`, \'|\')) > 0, `value`, CONCAT(`value`, \'|\', VALUES(`value`)))'
            : '`value` = VALUES(`value`)';

        $connection = $this->connection();

        foreach (array_chunk($cells, self::INSERT_CHUNK) as $chunk) {
            $parameters = [];

            foreach ($chunk as [$key, $column, $value]) {
                if (\strlen($key) > self::MAX_NAME_BYTES || \strlen($column) > self::MAX_NAME_BYTES) {
                    throw new \InvalidArgumentException('A key or a column name is longer than 255 bytes');
                }

                array_push($parameters, $batch, $key, $column, $value);
            }

            $statement = $connection->prepare(
                'INSERT INTO `catalog_assistant_work_row` (`batch`, `article_key`, `column_name`, `value`) VALUES '
                .implode(', ', array_fill(0, \count($chunk), '(?, ?, ?, ?)'))
                .' ON DUPLICATE KEY UPDATE '.$onDuplicate,
            );
            $statement->execute($parameters);
        }
    }

    /**
     * Writes the batch as a text file, one line per article sorted by key, in the given columns.
     * An article without a value in the required column is left out and counted.
     *
     * A computed column is not stored: its function reads the cells of the article and gives the value written.
     *
     * @param list<string>                                           $columns
     * @param array<string, \Closure(array<string, string>): string> $computed by column name
     *
     * @return array{articles: int, withoutRequiredColumn: int}
     */
    public function export(string $batch, string $path, array $columns, ?string $requiredColumn = null, array $computed = []): array
    {
        if (!@touch($path) || !@chmod($path, 0o600)) {
            throw new \RuntimeException('The work file cannot be created');
        }

        $handle = fopen($path, 'w');

        if (false === $handle) {
            throw new \RuntimeException('The work file cannot be written');
        }

        $articles = 0;
        $left = 0;

        try {
            $this->writeLine($handle, $columns);

            foreach ($this->articles($batch) as $cells) {
                if (null !== $requiredColumn && '' === ($cells[$requiredColumn] ?? '')) {
                    ++$left;

                    continue;
                }

                foreach ($computed as $column => $compute) {
                    $cells[$column] = $compute($cells);
                }

                $this->writeLine($handle, array_map(static fn (string $column): string => $cells[$column] ?? '', $columns));
                ++$articles;
            }
        } finally {
            fclose($handle);
        }

        return ['articles' => $articles, 'withoutRequiredColumn' => $left];
    }

    /**
     * Removes the batch, by slices so that no single statement locks a table of millions of rows.
     */
    public function purge(string $batch): void
    {
        $connection = $this->connection();

        do {
            $statement = $connection->prepare(\sprintf('DELETE FROM `catalog_assistant_work_row` WHERE `batch` = ? LIMIT %d', self::PURGE_CHUNK));
            $statement->execute([$batch]);
            $deleted = $statement->rowCount();
        } while ($deleted > 0);
    }

    /**
     * @return \Generator<array<string, string>> the cells of one article at a time, by column name
     */
    private function articles(string $batch): \Generator
    {
        $connection = $this->connection();
        $last = null;

        while (true) {
            $statement = $connection->prepare(\sprintf(
                'SELECT DISTINCT `article_key` FROM `catalog_assistant_work_row` WHERE `batch` = ?%s ORDER BY `article_key` LIMIT %d',
                null === $last ? '' : ' AND `article_key` > ?',
                self::EXPORT_CHUNK,
            ));
            $statement->execute(null === $last ? [$batch] : [$batch, $last]);
            $keys = $statement->fetchAll(\PDO::FETCH_COLUMN);

            if ([] === $keys) {
                return;
            }

            $first = (string) $keys[0];
            $last = (string) $keys[\count($keys) - 1];

            $statement = $connection->prepare('SELECT `article_key`, `column_name`, `value` FROM `catalog_assistant_work_row` WHERE `batch` = ? AND `article_key` >= ? AND `article_key` <= ? ORDER BY `article_key`');
            $statement->execute([$batch, $first, $last]);

            $current = null;
            $cells = [];

            foreach ($statement->fetchAll(\PDO::FETCH_NUM) as [$key, $column, $value]) {
                if ($key !== $current && null !== $current) {
                    yield $cells;
                    $cells = [];
                }

                $current = $key;
                $cells[(string) $column] = (string) $value;
            }

            if (null !== $current) {
                yield $cells;
            }
        }
    }

    /**
     * @param resource     $handle
     * @param list<string> $cells
     */
    private function writeLine($handle, array $cells): void
    {
        if (false === fputcsv($handle, array_map(CsvFormula::protect(...), $cells), ';', '"', '')) {
            throw new \RuntimeException('The work file cannot be written');
        }
    }

    private function connection(): ConnectionInterface
    {
        return Propel::getWriteConnection(WorkRowTableMap::DATABASE_NAME);
    }
}
