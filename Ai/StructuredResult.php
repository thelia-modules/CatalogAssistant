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

namespace CatalogAssistant\Ai;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class StructuredResult
{
    /**
     * @param array<string, mixed> $data
     * @param string               $cost   decimal sum of the cost of every attempt
     * @param list<int>            $logIds rows of the AI usage log, one per attempt
     */
    public function __construct(
        public array $data,
        public string $cost,
        public int $attempts,
        public array $logIds,
    ) {
    }
}
