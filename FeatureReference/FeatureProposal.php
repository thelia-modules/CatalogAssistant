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
 * What the feature reference proposes for the features of a deposit, waiting for the merchant to validate it.
 * Nothing in it is written in the shop or in the supplier model until it is applied.
 *
 * @phpstan-type Entry array{keep: bool, featureId: ?int, names: array<string, string>, separator: ?string, values: array<string, array<string, string>>, templateIds: list<int>, origin: string}
 */
#[Exclude]
final readonly class FeatureProposal
{
    /**
     * @param list<string>                                           $locales        the default language first, then the languages ticked for the import
     * @param array<string, Entry>                                   $entries        the dictionary entries that change, complete as they will be stored, by supplier name
     * @param array<string, array{certainty: float, reason: string}> $details        the certainty and the motive of the features the AI decided
     * @param array<string, list<string>>                            $combinations   by supplier name, the cells of the files that join several values
     * @param list<string>                                           $observed       the supplier names found in the files this proposal was made from
     * @param list<string>                                           $undecided      features left for a next run, once the run limit was reached
     * @param list<string>                                           $ignoredMapping supplier names of the mapping table that were not applied, their feature being already created
     */
    public function __construct(
        public array $locales,
        public array $entries,
        public array $details = [],
        public array $combinations = [],
        public array $observed = [],
        public array $undecided = [],
        public array $ignoredMapping = [],
        public string $cost = '0',
        public int $calls = 0,
    ) {
        if ([] === $locales || array_values($locales) !== $locales) {
            throw new InvalidFeatureProposal('A proposal names its languages, the default one first');
        }
    }

    public function defaultLocale(): string
    {
        return $this->locales[0];
    }

    /**
     * Features the AI kept or matched with less certainty than the threshold of the model: the ones to read first.
     *
     * @return list<string>
     */
    public function needsReview(float $threshold): array
    {
        $names = [];

        foreach ($this->entries as $name => $entry) {
            if (isset($this->details[$name]) && $this->details[$name]['certainty'] < $threshold) {
                $names[] = (string) $name;
            }
        }

        return $names;
    }

    /**
     * The merchant corrected one entry: it is now theirs.
     *
     * @param Entry $entry
     */
    public function withEntry(string $name, array $entry): self
    {
        $entry['origin'] = 'merchant';

        return new self($this->locales, [...$this->entries, $name => $entry], $this->details, $this->combinations, $this->observed, $this->undecided, $this->ignoredMapping, $this->cost, $this->calls);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'locales' => $this->locales,
            'entries' => $this->entries,
            'details' => $this->details,
            'combinations' => $this->combinations,
            'observed' => $this->observed,
            'undecided' => $this->undecided,
            'ignoredMapping' => $this->ignoredMapping,
            'cost' => $this->cost,
            'calls' => $this->calls,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $locales = $data['locales'] ?? null;
        $entries = $data['entries'] ?? null;

        if (!\is_array($locales) || !\is_array($entries) || \in_array(false, array_map(\is_string(...), $locales), true)) {
            throw new InvalidFeatureProposal('A proposal holds its "locales" and its "entries"');
        }

        $list = static fn (string $key): array => \is_array($data[$key] ?? []) ? array_values(array_map(strval(...), $data[$key] ?? [])) : [];

        return new self(
            array_values($locales),
            $entries,
            \is_array($data['details'] ?? null) ? $data['details'] : [],
            \is_array($data['combinations'] ?? null) ? $data['combinations'] : [],
            $list('observed'),
            $list('undecided'),
            $list('ignoredMapping'),
            (string) ($data['cost'] ?? '0'),
            (int) ($data['calls'] ?? 0),
        );
    }
}
