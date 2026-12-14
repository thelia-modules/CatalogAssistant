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

namespace CatalogAssistant\FeatureReference;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class FeatureInventory
{
    /**
     * @param array<string, SourceFeature> $features by supplier name
     */
    public function __construct(public array $features)
    {
    }

    /**
     * @return list<SourceFeature> the most frequent first, then by name
     */
    public function byFrequency(): array
    {
        $features = array_values($this->features);
        usort($features, static fn (SourceFeature $left, SourceFeature $right): int => [$right->articles, $left->name] <=> [$left->articles, $right->name]);

        return $features;
    }
}
