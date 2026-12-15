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
 * The SQL conditions of a filter, on the state of the sheets (alias s) and the products (alias p).
 */
#[Exclude]
final class ReviewScope
{
    private function __construct()
    {
    }

    /**
     * @return array{0: string, 1: list<int|string>} the conditions, to put after WHERE, and their values
     */
    public static function conditions(SheetReviewFilter $filter): array
    {
        $conditions = ['s.`supplier_model_id` = ?'];
        $values = [$filter->supplierModelId];

        if (null === $filter->status) {
            $conditions[] = 's.`state` IN (?, ?, ?)';
            array_push($values, SheetStatus::Imported->value, SheetStatus::ToReview->value, SheetStatus::Validated->value);
        } else {
            $conditions[] = 's.`state` = ?';
            $values[] = $filter->status->value;
        }

        if (0 === $filter->templateId) {
            $conditions[] = '(p.`template_id` IS NULL OR p.`template_id` = 0)';
        } elseif (SheetReviewFilter::EVERY_TEMPLATE !== $filter->templateId) {
            $conditions[] = 'p.`template_id` = ?';
            $values[] = $filter->templateId;
        }

        return [implode(' AND ', $conditions), $values];
    }

    /**
     * @param list<int|string> $values
     */
    public static function placeholders(array $values): string
    {
        return implode(', ', array_fill(0, \count($values), '?'));
    }
}
