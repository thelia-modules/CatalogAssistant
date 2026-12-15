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
 * What putting sheets online did: the sheets whose product was made visible, and the sheets whose product was visible
 * already (they are online all the same).
 */
#[Exclude]
final readonly class PublishResult
{
    public function __construct(
        public int $published,
        public int $alreadyOnline,
    ) {
    }
}
