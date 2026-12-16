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

use CsvImporter\Reader\ReaderFactory;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * Opens a text file or a workbook the way the import itself does: the delimiter and the encoding of a text
 * file are detected, a workbook is read in the tab the file definition names.
 */
#[AsAlias(WorkSourceOpener::class)]
final readonly class ReaderFactoryWorkSourceOpener implements WorkSourceOpener
{
    public function __construct(private ReaderFactory $readers)
    {
    }

    public function open(string $path, ?string $sheet = null, ?string $decimalSeparator = null, int $headerLines = 1): WorkSource
    {
        return new TabularWorkSource($this->readers->open($path, null, null, $sheet, $decimalSeparator, $headerLines));
    }
}
