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

namespace CatalogAssistant\Absence;

/**
 * What can be done when the products absent from the files of an import that succeeded were not taken offline.
 */
enum AbsenceRetry: string
{
    case Available = 'available';
    /** A later import of the supplier exists: the list of absent products is out of date */
    case Superseded = 'superseded';
    /** The import ended too long ago, or its end is not recorded */
    case Expired = 'expired';
    /** Nothing was kept of the references of the files */
    case Impossible = 'impossible';
}
