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

use CsvImporter\Mapping\CategoryPath;

/**
 * Category paths as the module writes them ("Casques > Jet"), and the names the merchant never wants proposed.
 */
final readonly class CategoryPaths
{
    public const MAXIMUM_DEPTH = 8;
    public const MAXIMUM_LENGTH = 255;

    /**
     * The path in the form CsvImporter reads, or null when it is not a usable path.
     */
    public static function normalise(string $path): ?string
    {
        $levels = CategoryPath::split($path);

        if ([] === $levels || \count($levels) > self::MAXIMUM_DEPTH) {
            return null;
        }

        $joined = CategoryPath::join($levels);

        return mb_strlen($joined) > self::MAXIMUM_LENGTH ? null : $joined;
    }

    /**
     * True when the category, or one above it, is one the merchant excluded.
     *
     * @param list<string> $exclusions
     */
    public static function isExcluded(string $path, array $exclusions): bool
    {
        $excluded = array_map(static fn (string $name): string => mb_strtolower(trim($name)), $exclusions);

        foreach (CategoryPath::split($path) as $level) {
            if (\in_array(mb_strtolower($level), $excluded, true)) {
                return true;
            }
        }

        return false;
    }

    public static function key(string $path): string
    {
        return mb_strtolower(CategoryPath::join(CategoryPath::split($path)));
    }
}
