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

namespace CatalogAssistant\Writing;

/**
 * Puts the values of a size in their natural order: the letter sizes from the smallest to the largest (XXS, XS, S, M,
 * L, XL, 2XL or XXL, 3XL or XXXL…), then the numbers from the smallest to the largest. A value that is no size keeps
 * the place the file gave it, after the sizes that are recognised.
 */
final readonly class SizeOrder
{
    private const LETTER_SIZE = '/^(?:(?<count>\d{1,2})\s*)?(?<x>X{0,5})(?<base>[SML])$/u';
    private const NUMBER = '/^\d+(?:[.,]\d+)?$/';

    /**
     * @param array<int, string> $values
     *
     * @return list<string>
     */
    public static function sort(array $values): array
    {
        $ranked = [];

        foreach (array_values($values) as $position => $value) {
            $ranked[] = [self::rank($value), $position, $value];
        }

        usort($ranked, static fn (array $one, array $other): int => [$one[0][0], $one[0][1], $one[1]] <=> [$other[0][0], $other[0][1], $other[1]]);

        return array_map(static fn (array $entry): string => $entry[2], $ranked);
    }

    /**
     * @return array{0: int, 1: float} the kind (letter size, number, anything else) and the place within the kind
     */
    private static function rank(string $value): array
    {
        $value = mb_strtoupper(trim($value), 'UTF-8');

        if (1 === preg_match(self::NUMBER, $value)) {
            return [1, (float) str_replace(',', '.', $value)];
        }

        if (1 === preg_match(self::LETTER_SIZE, $value, $match)) {
            $steps = '' === $match['count'] ? \strlen($match['x']) : (int) $match['count'];

            if ('' !== $match['count'] && (1 !== \strlen($match['x']) || 2 > $steps)) {
                return [2, 0.0];
            }

            if ('M' === $match['base']) {
                return 0 === $steps ? [0, 1.0] : [2, 0.0];
            }

            return [0, 'S' === $match['base'] ? (float) -$steps : 2.0 + $steps];
        }

        return [2, 0.0];
    }
}
