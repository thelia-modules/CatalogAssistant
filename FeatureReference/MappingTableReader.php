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

use CatalogAssistant\Merge\WorkSourceOpener;
use CsvImporter\Reader\UnreadableFileException;

/**
 * Reads the table of correspondence of a merchant, a CSV file or an xlsx workbook (its first sheet).
 *
 * The first row holds the headers. Column 1 is the name of the feature in the supplier file, column 2 its name in the
 * default language of the shop; the headers of these two columns are free. Every column after is a language, its header
 * the locale written xx_XX (de_DE). A row without a name in its first two columns is refused; an empty cell of a
 * language column leaves that language without a name.
 */
final readonly class MappingTableReader
{
    public function __construct(private WorkSourceOpener $opener)
    {
    }

    /**
     * @throws InvalidMappingTable
     */
    public function read(string $path, string $defaultLocale): MappingTable
    {
        try {
            $source = $this->opener->open($path);
            $headers = array_values($source->headers());
            $rows = $source->rows();
        } catch (UnreadableFileException $unreadable) {
            throw new InvalidMappingTable('The mapping table cannot be read: save it as a CSV file or an xlsx workbook.', [], $unreadable);
        }

        if (\count($headers) < 2) {
            throw new InvalidMappingTable('The mapping table needs two columns at least: the name in the supplier file, then the name in the default language.');
        }

        $locales = [];

        foreach (\array_slice($headers, 2) as $header) {
            if (1 !== preg_match('/^[a-z]{2}_[A-Z]{2}$/', $header)) {
                throw new InvalidMappingTable('The column "%column%" of the mapping table is not a language: the columns after the second are named by their locale, such as de_DE.', ['%column%' => $header]);
            }

            if (\in_array($header, $locales, true) || $header === $defaultLocale) {
                throw new InvalidMappingTable('The language "%column%" appears twice in the mapping table, or is the default language of the shop, which is the second column.', ['%column%' => $header]);
            }

            $locales[] = $header;
        }

        $table = [];
        $defaults = [];
        $count = 0;

        try {
            foreach ($rows as $row) {
                if (null !== $row->problem) {
                    throw new InvalidMappingTable('Line %line% of the mapping table cannot be read.', ['%line%' => (string) $row->lineNumber]);
                }

                $cells = array_values($row->cells);
                $supplierName = trim($cells[0] ?? '');
                $name = trim($cells[1] ?? '');

                if ('' === $supplierName && '' === $name && '' === trim(implode('', \array_slice($cells, 2)))) {
                    continue;
                }

                if ('' === $supplierName || '' === $name) {
                    throw new InvalidMappingTable('Line %line% of the mapping table has no supplier name or no name in the default language.', ['%line%' => (string) $row->lineNumber]);
                }

                if (++$count > Limits::MAPPING_ROWS) {
                    throw new InvalidMappingTable('The mapping table holds more than %limit% rows.', ['%limit%' => (string) Limits::MAPPING_ROWS]);
                }

                $key = MappingTable::key($supplierName);

                if (isset($table[$key])) {
                    throw new InvalidMappingTable('The supplier feature of line %line% of the mapping table is already in a previous line.', ['%line%' => (string) $row->lineNumber]);
                }

                $names = [$defaultLocale => $name];

                foreach ($locales as $position => $locale) {
                    $translated = trim($cells[$position + 2] ?? '');

                    if ('' !== $translated) {
                        $names[$locale] = $translated;
                    }
                }

                foreach ($names as $text) {
                    if (mb_strlen($text) > Limits::TEXT_LENGTH) {
                        throw new InvalidMappingTable('Line %line% of the mapping table has a name longer than 255 characters.', ['%line%' => (string) $row->lineNumber]);
                    }
                }

                $taken = mb_strtolower($name);

                if (isset($defaults[$taken])) {
                    throw new InvalidMappingTable('Line %line% of the mapping table gives to a second feature the name of a previous line: two features of the supplier cannot become the same feature.', ['%line%' => (string) $row->lineNumber]);
                }

                $defaults[$taken] = true;
                $table[$key] = $names;
            }
        } catch (UnreadableFileException $unreadable) {
            throw new InvalidMappingTable('The mapping table cannot be read: save it as a CSV file or an xlsx workbook.', [], $unreadable);
        }

        if ([] === $table) {
            throw new InvalidMappingTable('The mapping table has no row below its headers: the first row holds the headers, the next ones the features.');
        }

        return new MappingTable($table, $defaultLocale);
    }
}
