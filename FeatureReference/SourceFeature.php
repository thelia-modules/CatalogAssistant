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

/**
 * A feature as the files of a supplier hold it: how many articles carry it, its distinct values, and the
 * cells that join several of them.
 */
#[Exclude]
final readonly class SourceFeature
{
    /**
     * @param array<string, int> $values       distinct value => articles, most frequent first
     * @param list<string>       $combinations the distinct cells that hold several values, as the work file writes them
     */
    public function __construct(
        public string $name,
        public int $articles,
        public array $values,
        public array $combinations = [],
        public bool $truncated = false,
    ) {
    }

    /**
     * Free text (many values, or a long one): its values are kept as the supplier writes them.
     */
    public function isFreeForm(): bool
    {
        if ($this->truncated || \count($this->values) > Limits::TRANSLATED_VALUES_PER_FEATURE) {
            return true;
        }

        foreach (array_keys($this->values) as $value) {
            if (mb_strlen((string) $value) > Limits::VALUE_LENGTH) {
                return true;
            }
        }

        return false;
    }
}
