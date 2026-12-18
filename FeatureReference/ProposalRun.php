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

/**
 * The state of one proposal while the calls go on: what was decided, what is taken, what the calls cost.
 *
 * @phpstan-import-type Entry from FeatureProposal
 */
#[Exclude]
final class ProposalRun
{
    /** @var array<string, Entry> */
    public array $entries = [];

    /** @var array<string, array{certainty: float, reason: string}> */
    public array $details = [];

    /** @var array<string, true> lower-case default names of the kept features */
    public array $takenNames = [];

    /** @var array<int, true> */
    public array $takenIds = [];

    public string $cost = '0';

    public int $calls = 0;

    public function __construct(public readonly string $correlationId, public readonly ?string $reasonLocale = null)
    {
    }

    public function charge(string $cost, int $attempts): void
    {
        $this->cost = bcadd($this->cost, $cost, 6);
        $this->calls += $attempts;
    }
}
