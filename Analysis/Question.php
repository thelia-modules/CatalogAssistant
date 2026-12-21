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
 * A question of a series: a proposal that waits for the merchant. Above the certainty threshold of the model it can be
 * accepted with the others in one gesture; under it, it needs an answer of its own, and so does a proposal that must be
 * answered whatever its certainty (see Proposal::mustBeAnswered).
 */
#[Exclude]
final readonly class Question
{
    public const OPEN = 'open';
    public const ANSWERED = 'answered';

    /**
     * @param array<string, mixed>|null $given the answer of the merchant, null while the question is open
     */
    public function __construct(
        public int $id,
        public int $seriesId,
        public int $position,
        public Proposal $proposal,
        public string $status,
        public ?array $given = null,
    ) {
    }

    public function isOpen(): bool
    {
        return self::OPEN === $this->status;
    }

    public function isAcceptableInBlock(float $certaintyThreshold): bool
    {
        return !$this->proposal->mustBeAnswered() && $this->proposal->certainty >= $certaintyThreshold;
    }
}
