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

namespace CatalogAssistant\Sheet\Review;

use CatalogAssistant\Sheet\SheetStatus;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Which sheets of a supplier model the review shows. A template of -1 stands for every template, 0 for the sheets
 * without one. Without a status, the sheets still to be handled are shown: imported, to review and validated.
 */
#[Exclude]
final readonly class SheetReviewFilter
{
    public const EVERY_TEMPLATE = -1;

    public function __construct(
        public int $supplierModelId,
        public int $templateId,
        public ?SheetStatus $status,
        public string $locale,
    ) {
    }
}
