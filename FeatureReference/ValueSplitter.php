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
 * The values of a cell of a feature column. CsvImporter always splits on the vertical bar, and the work
 * file joins the rows of a long file with it, so the bar splits whatever separator the supplier uses.
 */
final readonly class ValueSplitter
{
    public const SEPARATOR = '|';

    /**
     * @return list<string> trimmed, never empty, without repetition, in the order of the cell
     */
    public static function parts(string $cell, ?string $separator = null): array
    {
        $separators = array_values(array_unique([self::SEPARATOR, null === $separator || '' === $separator ? self::SEPARATOR : $separator]));
        $pieces = preg_split('/'.implode('|', array_map(static fn (string $item): string => preg_quote($item, '/'), $separators)).'/u', $cell);

        return array_values(array_unique(array_filter(array_map('trim', false === $pieces ? [$cell] : $pieces), static fn (string $part): bool => '' !== $part)));
    }
}
