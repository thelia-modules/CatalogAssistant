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
 * What the analysis of an unknown deposit gave. Nothing of it is saved.
 */
#[Exclude]
final readonly class FileAnalysis
{
    /**
     * @param list<Proposal> $proposals
     * @param list<int>      $logIds
     */
    public function __construct(
        public SupplierModelDefinition $skeleton,
        public SupplierModelDefinition $candidate,
        public array $proposals,
        public string $cost,
        public int $attempts,
        public array $logIds,
    ) {
    }
}
