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

namespace CatalogAssistant\Deposit;

use CsvImporter\Reader\UnreadableFileException;

/**
 * The names of the sheets of an xlsx workbook, read as a stream from the list of sheets of the workbook: the sheets
 * themselves are not opened.
 */
final readonly class WorkbookSheets
{
    public const MAX_SHEETS = 50;

    /**
     * @return list<string> in the order of the workbook
     *
     * @throws UnreadableFileException
     */
    public function of(string $path): array
    {
        $previous = libxml_use_internal_errors(true);
        $reader = new \XMLReader();
        $names = [];

        try {
            if (!@$reader->open('zip://'.$path.'#xl/workbook.xml', null, \LIBXML_NONET)) {
                throw new UnreadableFileException('The workbook has no list of sheets');
            }

            while (@$reader->read()) {
                if (\XMLReader::ELEMENT !== $reader->nodeType || 'sheet' !== $reader->localName) {
                    continue;
                }

                $name = $reader->getAttribute('name');

                if (null === $name || '' === $name) {
                    continue;
                }

                if (\count($names) >= self::MAX_SHEETS) {
                    throw new UnreadableFileException('The workbook holds more than %max% sheets', ['%max%' => (string) self::MAX_SHEETS]);
                }

                $names[] = $name;
            }
        } finally {
            $reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        if ([] === $names) {
            throw new UnreadableFileException('The workbook has no sheet');
        }

        return $names;
    }
}
