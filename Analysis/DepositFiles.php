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

use CatalogAssistant\Recognition\SupplierRecognizer;
use CatalogAssistant\Supplier\FileDefinition;

/**
 * Which files of a deposit a file definition of the model stands for.
 */
final readonly class DepositFiles
{
    /**
     * A definition without a name pattern accepts every file of the deposit.
     *
     * @param list<DepositInput> $inputs
     *
     * @return list<DepositInput>
     */
    public static function matching(FileDefinition $definition, array $inputs): array
    {
        if (null === $definition->pattern) {
            return $inputs;
        }

        return array_values(array_filter($inputs, static fn (DepositInput $input): bool => SupplierRecognizer::matches((string) $definition->pattern, $input->name)));
    }

    /**
     * A name pattern that matches the file and its next editions: the runs of digits (dates, numbers of version) become jokers.
     * Two files of the same deposit that would get the same pattern keep their own name.
     *
     * @param list<string> $names
     *
     * @return list<string>
     */
    public static function patternsFor(array $names): array
    {
        $patterns = array_map(self::wildcard(...), $names);

        if (\count($patterns) !== \count(array_unique($patterns))) {
            return array_map(static fn (string $name): string => self::escape(basename($name)), $names);
        }

        return $patterns;
    }

    /**
     * The patterns of definitions of which some stand for a group of files. A group gets the extension of its files
     * when no other file of the deposit has it, so that a file added next time is taken too; otherwise the list of
     * the patterns of its files (see SupplierRecognizer::matches). No pattern takes a file of another definition.
     *
     * @param list<list<string>> $groups the names of the files of each definition
     *
     * @return list<string>
     */
    public static function patternsForGroups(array $groups): array
    {
        $patterns = [];

        foreach ($groups as $position => $names) {
            $others = $groups;
            unset($others[$position]);
            $others = array_merge(...array_values($others), ...[[]]);
            $takesAnother = static fn (string $pattern): bool => [] !== array_filter($others, static fn (string $other): bool => SupplierRecognizer::matches($pattern, $other));
            $own = static function (string $name) use ($takesAnother): string {
                $pattern = self::wildcard($name);

                return $takesAnother($pattern) ? self::escape(basename($name)) : $pattern;
            };

            if (1 === \count($names)) {
                $patterns[] = $own($names[0]);

                continue;
            }

            $extensions = array_values(array_unique(array_map(static fn (string $name): string => mb_strtolower(pathinfo($name, \PATHINFO_EXTENSION)), $names)));
            $whole = 1 === \count($extensions) && '' !== $extensions[0] ? '*.'.$extensions[0] : null;

            $alternatives = null !== $whole && !$takesAnother($whole) ? [$whole] : array_values(array_unique(array_map($own, $names)));
            $patterns[] = implode(SupplierRecognizer::PATTERN_SEPARATOR, $alternatives).SupplierRecognizer::PATTERN_SEPARATOR;
        }

        return $patterns;
    }

    private static function wildcard(string $name): string
    {
        return (string) preg_replace('/\*+/', '*', (string) preg_replace('/\d+/', '*', self::escape(basename($name))));
    }

    private static function escape(string $name): string
    {
        return (string) preg_replace('/([\\\\*?\[])/', '\\\\$1', $name);
    }
}
