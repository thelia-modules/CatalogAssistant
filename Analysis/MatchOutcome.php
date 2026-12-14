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

#[Exclude]
final readonly class MatchOutcome
{
    /**
     * @param list<MatchResult> $results
     */
    public function __construct(
        public array $results,
        public string $cost,
        public int $requests,
    ) {
    }
}
