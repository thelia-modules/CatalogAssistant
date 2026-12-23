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
 * A series cannot be finished: values the AI gave no usable answer for wait for the merchant. There is no proposed
 * answer to take for them.
 */
#[Exclude]
final class ValuesUnanswered extends \LogicException
{
    public function __construct(public readonly int $values)
    {
        parent::__construct(\sprintf('%d value(s) have no answer.', $values));
    }
}
