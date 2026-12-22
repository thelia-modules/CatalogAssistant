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

namespace CatalogAssistant\Sheet;

enum SheetStatus: string
{
    case Imported = 'imported';
    case ToReview = 'to_review';
    case Validated = 'validated';
    case Online = 'online';
    /** Taken offline because a later file of the supplier no longer holds the product */
    case Withdrawn = 'withdrawn';
}
