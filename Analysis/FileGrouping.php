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

use CatalogAssistant\Recognition\HeaderNormalizer;

/**
 * Puts together the files of a deposit that are of the same nature, such as one workbook per family of products,
 * so that a deposit of many files is described by a few. Only the headers are read.
 *
 * The files are taken in the order of their names. A file joins the first group where all of these hold, and opens
 * a group otherwise:
 * - its header spans the same number of lines;
 * - it holds a price column like the first file of the group, or neither does, so that a tariff never joins the
 *   sheets of characteristics;
 * - its number of columns is at least half of the one of the first file of the group, and at most twice it;
 * - it shares at least 3 columns with those every file of the group holds, or all of the columns of the smaller
 *   side when it has fewer;
 * - when both it and the group name their articles by a column that reads like a reference, one of these columns
 *   is common to them: files keyed by different references cannot be described by one key.
 *
 * When this leaves more groups than asked for, the closest ones are put together, two at a time, until there are
 * few enough or no two can be: they must hold a header of the same number of lines and a reference column common to
 * all their files. Groups without a price are merged first, then groups with one, and only then a group with a price
 * with one without, so that a tariff stays on its own as long as possible.
 */
final readonly class FileGrouping
{
    private const SHARED_COLUMNS = 3;

    /** Words of a header that say the column holds a price */
    private const PRICE_WORDS = ['prix', 'price', 'prices', 'tarif', 'tarifs', 'precio', 'prezzo', 'preis', 'pvp', 'pvc', 'rrp', 'msrp', 'paht', 'ppht', 'cost'];

    /** Words of a header that say the column names the article, those CsvImporter guesses a reference column from */
    private const REFERENCE_WORDS = ['ref', 'refs', 'reference', 'references', 'sku', 'code', 'referencia', 'riferimento', 'codigo', 'codice'];

    /** A barcode reads like a code, yet files may share it and still be keyed by references of their own */
    private const BARCODE_WORDS = ['ean', 'ean13', 'gtin', 'upc', 'barcode', 'barre', 'barres'];

    public function __construct(private HeaderNormalizer $normalizer = new HeaderNormalizer())
    {
    }

    /**
     * @param list<array{name: string, headers: list<string>, headerLines: int}> $files
     *
     * @return list<list<int>> the positions of the files of each group, the groups in the order of their first position
     */
    public function group(array $files, int $maximum = AnalysisBounds::MAXIMUM_FILES): array
    {
        $order = array_keys($files);
        usort($order, static fn (int $left, int $right): int => strcmp($files[$left]['name'], $files[$right]['name']) ?: $left <=> $right);

        $groups = [];

        foreach ($order as $position) {
            $headers = $files[$position]['headers'];
            $width = \count($headers);
            $priced = $this->holdsAPrice($headers);
            $references = $this->referencesOf($headers);
            $headerLines = $files[$position]['headerLines'];

            foreach ($groups as &$group) {
                $shared = array_values(array_intersect($group['shared'], $headers));
                $needed = max(1, min(self::SHARED_COLUMNS, $width, \count($group['shared'])));
                $otherKeys = [] !== $references && [] !== $group['references'] && [] === array_intersect($references, $group['references']);

                if (!$otherKeys && $group['headerLines'] === $headerLines && $group['priced'] === $priced && 2 * min($width, $group['width']) >= max($width, $group['width']) && \count($shared) >= $needed) {
                    $group['shared'] = $shared;
                    $group['columns'] += array_flip($headers);
                    $group['references'] = [] === $references || [] === $group['references'] ? [...$group['references'], ...$references] : array_values(array_intersect($group['references'], $references));
                    $group['positions'][] = $position;

                    continue 2;
                }
            }

            unset($group);
            $groups[] = ['positions' => [$position], 'shared' => $headers, 'columns' => array_flip($headers), 'references' => $references, 'width' => $width, 'priced' => $priced, 'headerLines' => $headerLines];
        }

        unset($group);
        $positions = array_map(static function (array $group): array {
            sort($group['positions']);

            return $group['positions'];
        }, $this->mergedDownTo($maximum, $groups));
        usort($positions, static fn (array $left, array $right): int => $left[0] <=> $right[0]);

        return $positions;
    }

    /**
     * @param list<array{positions: list<int>, shared: list<string>, columns: array<string, int>, references: list<string>, width: int, priced: bool, headerLines: int}> $groups
     *
     * @return list<array{positions: list<int>, shared: list<string>, columns: array<string, int>, references: list<string>, width: int, priced: bool, headerLines: int}>
     */
    private function mergedDownTo(int $maximum, array $groups): array
    {
        if (\count($groups) <= $maximum) {
            return $groups;
        }

        // The rank of every pair that may be merged, the smallest first; only those of a merged group change.
        $ranks = [];

        foreach ($groups as $first => $group) {
            for ($second = $first + 1; $second < \count($groups); ++$second) {
                $ranks[$first.'-'.$second] = $this->rankOf($group, $groups[$second], $first, $second);
            }
        }

        $ranks = array_filter($ranks);

        while (\count($groups) > $maximum && [] !== $ranks) {
            [, , $first, $second] = min($ranks);
            $merged = $groups[$second];
            $kept = $groups[$first];
            $groups[$first] = [
                'positions' => [...$kept['positions'], ...$merged['positions']],
                'shared' => array_values(array_intersect($kept['shared'], $merged['shared'])),
                'columns' => $kept['columns'] + $merged['columns'],
                'references' => array_values(array_intersect($kept['references'], $merged['references'])),
                'width' => $kept['width'],
                'priced' => $kept['priced'] || $merged['priced'],
                'headerLines' => $kept['headerLines'],
            ];
            unset($groups[$second]);
            $ranks = array_filter($ranks, static fn (array $rank): bool => [] === array_intersect([$rank[2], $rank[3]], [$first, $second]));

            foreach ($groups as $other => $group) {
                if ($other !== $first) {
                    [$low, $high] = [min($first, $other), max($first, $other)];
                    $rank = $this->rankOf($groups[$low], $groups[$high], $low, $high);

                    if (null !== $rank) {
                        $ranks[$low.'-'.$high] = $rank;
                    }
                }
            }
        }

        return array_values($groups);
    }

    /**
     * How soon two groups are to be merged, null when they cannot be.
     *
     * @param array{shared: list<string>, columns: array<string, int>, references: list<string>, priced: bool, headerLines: int} $left
     * @param array{shared: list<string>, columns: array<string, int>, references: list<string>, priced: bool, headerLines: int} $right
     *
     * @return array{int, float, int, int}|null
     */
    private function rankOf(array $left, array $right, int $first, int $second): ?array
    {
        if ($left['headerLines'] !== $right['headerLines'] || [] === array_intersect($left['references'], $right['references'], $left['shared'], $right['shared'])) {
            return null;
        }

        $prices = $left['priced'] === $right['priced'] ? (int) $left['priced'] : 2;
        $likeness = \count(array_intersect_key($left['columns'], $right['columns'])) / max(1, \count($left['columns'] + $right['columns']));

        return [$prices, -$likeness, $first, $second];
    }

    /**
     * @param list<string> $headers
     */
    private function holdsAPrice(array $headers): bool
    {
        foreach ($headers as $header) {
            if ([] !== array_intersect($this->wordsOf($header), self::PRICE_WORDS)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $headers
     *
     * @return list<string> the headers that read like the reference of an article
     */
    private function referencesOf(array $headers): array
    {
        return array_values(array_filter($headers, fn (string $header): bool => [] !== array_intersect($this->wordsOf($header), self::REFERENCE_WORDS) && [] === array_intersect($this->wordsOf($header), self::BARCODE_WORDS)));
    }

    /**
     * @return list<string>
     */
    private function wordsOf(string $header): array
    {
        return explode('_', $this->normalizer->normalize($header));
    }
}
