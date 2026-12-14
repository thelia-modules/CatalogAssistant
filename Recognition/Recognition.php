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

namespace CatalogAssistant\Recognition;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * What the recogniser found: one model, two models too close to tell apart (the merchant chooses), or none.
 */
#[Exclude]
final readonly class Recognition
{
    /**
     * @param list<RecognitionCandidate> $candidates best first; two when ambiguous, one when recognised, empty when unknown
     */
    public function __construct(
        public RecognitionStatus $status,
        public array $candidates,
    ) {
    }

    public function best(): ?RecognitionCandidate
    {
        return RecognitionStatus::Recognized === $this->status ? $this->candidates[0] : null;
    }
}
