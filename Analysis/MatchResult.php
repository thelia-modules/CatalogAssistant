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
 * What the AI answered for one value, once the code has checked it.
 */
#[Exclude]
final readonly class MatchResult
{
    /**
     * @param list<string> $alternatives
     * @param list<string> $associated   other categories of the shop the product also belongs in: only the ones the AI is sure about
     */
    public function __construct(
        public MatchItem $item,
        public ?string $target,
        public bool $creates,
        public array $alternatives,
        public float $certainty,
        public string $reason,
        public array $associated = [],
    ) {
    }
}
