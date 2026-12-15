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

use CatalogAssistant\Sheet\SheetStatus;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * A sheet as the review lists it. The texts have no tag; the titles are in the language of the filter, or in the default
 * language of the shop when the product has none in it.
 */
#[Exclude]
final readonly class SheetReviewRow
{
    /**
     * @param list<array{featureId: int, title: string, value: string, multiple: bool}> $features
     * @param array<string, string>                                                     $reasons  field (or column) to reason, in English: the screen translates
     */
    public function __construct(
        public int $productId,
        public string $reference,
        public string $title,
        public string $excerpt,
        public string $description,
        public ?int $categoryId,
        public string $categoryTitle,
        public ?int $brandId,
        public string $brandTitle,
        public int $templateId,
        public array $features,
        public SheetStatus $status,
        public array $reasons,
        public bool $visible,
        public int $variantCount,
    ) {
    }
}
