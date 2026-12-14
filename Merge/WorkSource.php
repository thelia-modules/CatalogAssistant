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

use CsvImporter\Reader\SourceRow;

/**
 * A file read as a stream of rows: the point where the module meets the readers of CsvImporter.
 */
interface WorkSource
{
    /**
     * @return list<string>
     */
    public function headers(): array;

    /**
     * @return iterable<SourceRow>
     */
    public function rows(): iterable;
}
