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

namespace CatalogAssistant\FeatureReference;

/**
 * Finds the features a supplier writes several times, once per unit of measure ("Width", "Width Metric",
 * "Width Imperial", "Weight (kg)", "Weight (lb)"): they hold the same fact, only one of them is worth keeping.
 *
 * A name is cut at its trailing unit qualifiers; names that leave the same base are one group. A qualifier is
 * a word that only names a system or a unit of measure (metric, imperial, mm, cm, inch, kg, lb...), or any
 * unit symbol written between brackets: "Size M" or "Grade G" are not unit variants.
 */
final readonly class UnitDuplicates
{
    private const QUALIFIER_WORDS = ['metric', 'imperial', 'mm', 'cm', 'km', 'inch', 'inches', 'kg', 'lb', 'lbs', 'oz', 'ml', 'cl'];
    private const BRACKETED_UNITS = ['metric', 'imperial', 'mm', 'cm', 'm', 'km', 'in', 'inch', 'inches', 'ft', 'feet', 'yd', 'g', 'kg', 'lb', 'lbs', 'oz', 'ml', 'cl', 'l', 'us', 'uk'];

    /**
     * @param list<string> $names
     *
     * @return list<list<string>> the groups of two names or more, each name in the order it was given
     */
    public static function groups(array $names): array
    {
        $byBase = [];

        foreach (array_values(array_unique($names)) as $name) {
            $base = self::baseOf($name);

            if ('' !== $base) {
                $byBase[$base][] = $name;
            }
        }

        return array_values(array_filter($byBase, static fn (array $group): bool => \count($group) > 1));
    }

    public static function baseOf(string $name): string
    {
        $base = mb_strtolower(trim($name));
        $base = (string) preg_replace_callback(
            '/[(\[]\s*([^)\]]*?)\s*[)\]]/u',
            static fn (array $match): string => \in_array($match[1], self::BRACKETED_UNITS, true) ? ' ' : $match[0],
            $base,
        );
        $base = trim((string) preg_replace('/[\s_\-\/,.:]+/u', ' ', $base));

        $words = '' === $base ? [] : explode(' ', $base);

        while (\count($words) > 1 && \in_array(end($words), self::QUALIFIER_WORDS, true)) {
            array_pop($words);
        }

        return implode(' ', $words);
    }
}
