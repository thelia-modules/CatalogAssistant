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

use CatalogAssistant\Model\ReviewMark;
use CatalogAssistant\Model\ReviewMarkQuery;

/**
 * Values (or the whole file) that went into the model without the merchant's answer: the sheets that hold them are to be reviewed.
 */
final readonly class ReviewMarkRepository
{
    public const EVERY_LINE = '*';

    /** The mark is on the reference of the product the importer computes from the key columns of the grouping: no column of the line holds it. */
    public const PARENT_REFERENCE = '#parent-reference';

    private const MAXIMUM_VALUE_CHARACTERS = 255;

    /**
     * What is stored of a value, and what a cell is compared with: the value lowercased and trimmed, or its SHA-256 when
     * it is too long for the column. The same function on both sides keeps a long value from escaping its mark.
     */
    public static function keyOf(string $value): string
    {
        $normalised = mb_strtolower(trim($value));

        return mb_strlen($normalised) <= self::MAXIMUM_VALUE_CHARACTERS ? $normalised : 'sha256:'.hash('sha256', $normalised);
    }

    public function add(int $supplierModelId, string $column, ?string $value, string $reason): void
    {
        $value = null === $value ? null : self::keyOf($value);
        $query = ReviewMarkQuery::create()->filterBySupplierModelId($supplierModelId)->filterByColumnName($column);
        null === $value ? $query->filterByValue(null, \Propel\Runtime\ActiveQuery\Criteria::ISNULL) : $query->filterByValue($value);

        if (null !== $query->findOne()) {
            return;
        }

        (new ReviewMark())
            ->setSupplierModelId($supplierModelId)
            ->setColumnName($column)
            ->setValue($value)
            ->setReason($reason)
            ->save();
    }

    /**
     * @return list<array{column: string, value: ?string, reason: string}>
     */
    public function forModel(int $supplierModelId): array
    {
        $marks = [];

        foreach (ReviewMarkQuery::create()->filterBySupplierModelId($supplierModelId)->orderById()->find() as $row) {
            $marks[] = ['column' => $row->getColumnName(), 'value' => $row->getValue(), 'reason' => $row->getReason()];
        }

        return $marks;
    }

    public function clear(int $supplierModelId): void
    {
        ReviewMarkQuery::create()->filterBySupplierModelId($supplierModelId)->delete();
    }
}
