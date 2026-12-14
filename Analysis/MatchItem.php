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

namespace CatalogAssistant\Analysis;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * A value of the file the dictionaries of the model do not know: a family, a value of an attribute, or a product
 * (by its reference and its title) when the file has no family column.
 */
#[Exclude]
final readonly class MatchItem
{
    public function __construct(
        public ProposalKind $kind,
        public string $value,
        public int $rows,
        public ?string $column = null,
        public ?string $attribute = null,
        public ?string $title = null,
    ) {
    }
}
