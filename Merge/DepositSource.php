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

use CatalogAssistant\Supplier\FileDefinition;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * One file to merge, with how the supplier model describes it.
 */
#[Exclude]
final readonly class DepositSource
{
    /**
     * @param \Closure(array<string, string>): bool|null $filter receives the cells of a row as read, before any pivot; false leaves the row out
     */
    public function __construct(
        public string $path,
        public FileDefinition $definition,
        public ?\Closure $filter = null,
    ) {
    }
}
