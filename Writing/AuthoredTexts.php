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

namespace CatalogAssistant\Writing;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * The texts an AI call returned for a set of sheets, and what the call cost.
 */
#[Exclude]
final readonly class AuthoredTexts
{
    /**
     * @param array<int, SheetTexts> $texts by product id
     */
    public function __construct(public array $texts, public string $cost)
    {
    }
}
