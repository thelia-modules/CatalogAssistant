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
 * What the new values of a file became: the model with the matches the AI was sure about written in its
 * dictionaries, and the proposals that need the merchant. Nothing is saved. What a bound left out is counted, for a next
 * run: deferredReferences for products, deferredValues for the distinct values of a column beyond the bound of a column. The
 * values left when the run stopped early are counted there too.
 */
#[Exclude]
final readonly class ValueResolution
{
    /**
     * @param list<Proposal>                                                                $proposals the matches that need the merchant
     * @param list<Proposal>                                                                $applied   the matches written in the dictionaries without a question
     * @param list<array{kind: string, column: ?string, value: string, attribute: ?string}> $left      the values the run stopped before matching
     */
    public function __construct(
        public SupplierModelDefinition $model,
        public array $proposals,
        public string $cost,
        public int $requests,
        public int $deferredReferences = 0,
        public array $applied = [],
        public int $deferredValues = 0,
        public array $left = [],
    ) {
    }
}
