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

namespace CatalogAssistant\Recognition;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * A file the merchant dropped: its name and the headers read on its first line.
 */
#[Exclude]
final readonly class DepositFile
{
    /**
     * @param list<string> $headers
     */
    public function __construct(
        public string $name,
        public array $headers,
    ) {
    }
}
