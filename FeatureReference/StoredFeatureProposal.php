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

namespace CatalogAssistant\FeatureReference;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class StoredFeatureProposal
{
    public const PENDING = 'pending';
    public const APPLIED = 'applied';
    public const DISCARDED = 'discarded';

    public function __construct(
        public int $id,
        public int $supplierModelId,
        public string $status,
        public FeatureProposal $proposal,
    ) {
    }
}
