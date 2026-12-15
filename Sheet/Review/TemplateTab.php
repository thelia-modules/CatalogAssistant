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

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * One tab of the review screen: the sheets of a supplier model that share a product template. The template 0 stands for
 * the sheets that have none, and its title is empty: the screen names it.
 */
#[Exclude]
final readonly class TemplateTab
{
    public function __construct(
        public int $templateId,
        public string $title,
        public int $count,
        public int $toReview,
    ) {
    }
}
