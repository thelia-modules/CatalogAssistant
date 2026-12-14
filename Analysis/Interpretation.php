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

use CatalogAssistant\Supplier\SupplierModelDefinition;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * An answer of the analysis, read by the code: what is wrong with it, or the model and the proposals it holds.
 */
#[Exclude]
final readonly class Interpretation
{
    /**
     * @param list<string>   $errors    readable, without any text of the supplier file
     * @param list<Proposal> $proposals
     */
    public function __construct(
        public array $errors,
        public ?SupplierModelDefinition $skeleton = null,
        public ?SupplierModelDefinition $candidate = null,
        public array $proposals = [],
    ) {
    }
}
