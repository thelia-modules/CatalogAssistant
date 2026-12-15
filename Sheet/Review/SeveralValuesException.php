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

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * A feature a product holds several values of cannot be corrected in place: one text field would replace them all by one
 * value. The merchant corrects it in the product sheet.
 */
#[Exclude]
final class SeveralValuesException extends \InvalidArgumentException
{
    public static function of(int $productId, int $featureId): self
    {
        return new self(\sprintf('The product %d holds several values of the feature %d: correct it in the product sheet', $productId, $featureId));
    }
}
