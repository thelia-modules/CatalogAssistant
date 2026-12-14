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

use CatalogAssistant\Ai\AiCallFailed;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * The AI answered twice with a result that was wrong for some of the sheets of a call only. The sheets whose texts
 * were right are kept, the others are named: they can be asked for again, alone.
 */
#[Exclude]
final class SheetsRefused extends \RuntimeException
{
    /**
     * @param AuthoredTexts $valid  the texts of the sheets the last answer got right; the cost is the one of the failure
     * @param list<int>     $faulty the sheets to ask for again
     */
    public function __construct(public readonly AiCallFailed $failure, public readonly AuthoredTexts $valid, public readonly array $faulty)
    {
        parent::__construct($failure->getMessage(), 0, $failure);
    }
}
