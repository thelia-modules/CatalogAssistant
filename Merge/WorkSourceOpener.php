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

interface WorkSourceOpener
{
    /**
     * @param string|null $sheet            the tab of a workbook; ignored for a text file
     * @param string|null $decimalSeparator the separator the numbers of a workbook cell are handed over with
     *
     * @throws \CsvImporter\Reader\UnreadableFileException
     */
    public function open(string $path, ?string $sheet = null, ?string $decimalSeparator = null): WorkSource;
}
