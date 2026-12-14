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

namespace CatalogAssistant\Supplier;

enum FileLayout: string
{
    /** One line per article, one column per piece of data. */
    case Wide = 'wide';

    /** One line per article, name and value: each name becomes a column. */
    case Long = 'long';
}
