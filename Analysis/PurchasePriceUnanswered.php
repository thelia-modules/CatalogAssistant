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
 * A series cannot be finished: a column that looks like a purchase price has no answer. Taking the proposed answers of the
 * open questions never answers it, because it would import the price the supplier sells at as the selling price.
 */
#[Exclude]
final class PurchasePriceUnanswered extends \LogicException
{
    public function __construct(public readonly int $columns)
    {
        parent::__construct(\sprintf('%d column(s) that look like a purchase price have no answer.', $columns));
    }
}
