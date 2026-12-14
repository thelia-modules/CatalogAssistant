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
 * A file of a deposit, as the merchant dropped it.
 */
#[Exclude]
final readonly class DepositInput
{
    public function __construct(
        public string $path,
        public string $name,
    ) {
    }
}
