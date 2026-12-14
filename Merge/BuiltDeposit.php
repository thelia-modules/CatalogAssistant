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

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class BuiltDeposit
{
    public function __construct(
        public string $path,
        public MergeReport $report,
        public int $articles,
        public int $articlesWithoutKey,
    ) {
    }
}
