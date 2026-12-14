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
 * What a run would cost before it starts. The cost is measured on the last calls of the model; without any, it is
 * estimated from the size of the data and the price of the AI model of each usage, and says so. It is null only
 * when there is neither history nor model: the module then states that the cost is unknown, and makes no call to find out.
 */
#[Exclude]
final readonly class WritingEstimate
{
    /**
     * @param int         $sheets    sheets waiting for their texts
     * @param int         $languages languages the texts are written or translated into, the default one included
     * @param int         $calls     calls to the AI, at the usual number of sheets per call
     * @param string|null $cost      decimal text with six decimals, in the currency of the AI connections
     * @param bool        $estimated the cost comes from the size of the data and the prices of the models, not from calls already made
     */
    public function __construct(public int $sheets, public int $languages, public int $calls, public ?string $cost, public bool $estimated = false)
    {
    }
}
