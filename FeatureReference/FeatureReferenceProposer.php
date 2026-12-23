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

use CatalogAssistant\Ai\AiCallFailed;
use CatalogAssistant\Ai\StructuredCall;
use CatalogAssistant\Ai\StructuredCaller;
use CatalogAssistant\Referential\ShopSnapshot;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use Thelia\Domain\Ai\AiAudience;
use Thelia\Domain\Ai\AiCapability;
use Thelia\Domain\Ai\AiOutputSchema;
use Thelia\Domain\Ai\AiTier;
use Thelia\Domain\Ai\AsAiUsage;
use Thelia\Domain\Ai\UntrustedContent;
use Thelia\Domain\Ai\UntrustedSource;

/**
 * Proposes the features of the shop a supplier deposit needs: which to keep, which existing feature each one is, their
 * names and the translations of their values, the templates they belong to.
 *
 * Only what the supplier model does not know yet goes to the AI: the features it has no entry for, and the names and values
 * missing in a language. A deposit whose features and values are all known costs no call. The name of a feature of the merchant's
 * mapping table is fixed by the table and never sent for matching; its values, and its name in a language the table does not give,
 * are translated like any other. Nothing is written here: the result is a proposal.
 *
 * @phpstan-import-type Entry from FeatureProposal
 */
#[AsAiUsage(
    id: 'catalogassistant.feature_reference',
    purpose: 'Chooses the product features of the shop a supplier file needs, matches them with the existing ones and translates their names and values.',
    audience: AiAudience::Admin,
    tier: AiTier::Advanced,
    capabilities: [AiCapability::StructuredOutput],
)]
final readonly class FeatureReferenceProposer
{
    private const USAGE = 'catalogassistant.feature_reference';
    private const DECISION_OUTPUT_TOKENS = 8000;
    private const TRANSLATION_OUTPUT_TOKENS = 16000;

    public function __construct(private StructuredCaller $caller)
    {
    }

    /**
     * @param list<string> $locales      the default language of the shop first, then the languages ticked for the import
     * @param string|null  $reasonLocale the language the AI writes its reasons in; the default language of the shop when omitted
     *
     * @throws AiCallFailed        when the AI cannot give a usable answer: nothing is proposed
     * @throws InvalidMappingTable
     */
    public function propose(SupplierModelDefinition $model, FeatureInventory $inventory, array $locales, ShopSnapshot $shop, ?MappingTable $mapping = null, ?string $reasonLocale = null): FeatureProposal
    {
        $locales = $this->locales($locales);
        $default = $locales[0];
        $dictionary = $model->dictionaries['features'];
        $run = new ProposalRun(bin2hex(random_bytes(8)), $reasonLocale);

        $ordered = $inventory->byFrequency();
        $candidates = \array_slice($ordered, 0, Limits::FEATURES_PER_RUN);
        $undecided = array_map(static fn (SourceFeature $feature): string => $feature->name, \array_slice($ordered, Limits::FEATURES_PER_RUN));

        $titles = [];
        $byTitle = [];
        $shopValues = [];

        foreach ($shop->features as $feature) {
            if ('' === $feature['title']) {
                continue;
            }

            $titles[$feature['id']] = $feature['title'];
            $byTitle[mb_strtolower($feature['title'])] ??= $feature['id'];
            $shopValues[$feature['id']] = array_column($feature['values'], 'title');
        }

        $templateIds = array_column($shop->templates, 'id');
        $groupOf = $this->groupNumbers([...array_map(static fn (SourceFeature $feature): string => $feature->name, $candidates), ...array_map(strval(...), array_keys($dictionary))]);

        [$overridden, $ignored] = $this->mappingOverrides($candidates, $dictionary, $mapping);

        foreach ($dictionary as $name => $entry) {
            if ($entry['keep'] && !isset($overridden[(string) $name])) {
                $this->take($run, $entry, $default);
            }
        }

        $decide = [];

        foreach ($candidates as $feature) {
            if (isset($overridden[$feature->name])) {
                $run->entries[$feature->name] = $this->mappedEntry($feature->name, $mapping, $locales, $byTitle, $run, $dictionary[$feature->name] ?? null);

                continue;
            }

            if (!isset($dictionary[$feature->name])) {
                $decide[] = $feature;
            }
        }

        $decide = $this->dropSiblingsOfKept($decide, $dictionary, $run, $groupOf);

        foreach ($this->decisionBatches($decide, $groupOf) as $batch) {
            $this->decide($batch, $locales, $shop, $titles, $byTitle, $templateIds, $groupOf, $run);
        }

        $final = [];

        foreach ($candidates as $feature) {
            $final[$feature->name] = $run->entries[$feature->name] ?? $dictionary[$feature->name] ?? null;
        }

        $this->translate($candidates, $final, $locales, $titles, $shopValues, $run);
        $this->assertNoDuplicateName(array_replace($dictionary, $run->entries), $default);

        $combinations = [];

        foreach ($candidates as $feature) {
            $entry = $run->entries[$feature->name] ?? $dictionary[$feature->name] ?? null;

            if (null !== $entry && $entry['keep'] && [] !== $feature->combinations) {
                $combinations[$feature->name] = $feature->combinations;
            }
        }

        return new FeatureProposal(
            $locales,
            $run->entries,
            $run->details,
            $combinations,
            array_map(static fn (SourceFeature $feature): string => $feature->name, $candidates),
            $undecided,
            $ignored,
            $run->cost,
            $run->calls,
        );
    }

    /**
     * @param list<string> $locales
     *
     * @return list<string>
     */
    private function locales(array $locales): array
    {
        $locales = array_values(array_unique($locales));

        if ([] === $locales) {
            throw new InvalidFeatureProposal('A proposal needs the default language of the shop');
        }

        foreach ($locales as $locale) {
            if (1 !== preg_match('/^[a-z]{2}_[A-Z]{2}$/', $locale)) {
                throw new InvalidFeatureProposal('A language is a locale written like fr_FR');
            }
        }

        return $locales;
    }

    /**
     * The feature name => the number shared by the features that hold one fact in several units.
     *
     * @param list<string> $names
     *
     * @return array<string, int>
     */
    private function groupNumbers(array $names): array
    {
        $numbers = [];

        foreach (UnitDuplicates::groups($names) as $position => $group) {
            foreach ($group as $name) {
                $numbers[$name] = $position + 1;
            }
        }

        return $numbers;
    }

    /**
     * The mapping table wins over what the AI decided earlier, unless the feature was created already or the merchant edited it.
     *
     * @param list<SourceFeature>  $candidates
     * @param array<string, Entry> $dictionary
     *
     * @return array{0: array<string, true>, 1: list<string>} the names the table decides, the names it could not decide
     */
    private function mappingOverrides(array $candidates, array $dictionary, ?MappingTable $mapping): array
    {
        $overridden = [];
        $ignored = [];

        foreach ($candidates as $feature) {
            if (null === $mapping || !$mapping->has($feature->name)) {
                continue;
            }

            $known = $dictionary[$feature->name] ?? null;

            if (null === $known || (null === $known['featureId'] && 'merchant' !== $known['origin'])) {
                $overridden[$feature->name] = true;
            } else {
                $ignored[] = $feature->name;
            }
        }

        return [$overridden, $ignored];
    }

    /**
     * @param Entry $entry
     */
    private function take(ProposalRun $run, array $entry, string $default): void
    {
        if (isset($entry['names'][$default])) {
            $run->takenNames[mb_strtolower($entry['names'][$default])] = true;
        }

        if (null !== $entry['featureId']) {
            $run->takenIds[$entry['featureId']] = true;
        }
    }

    /**
     * @param list<string>       $locales
     * @param array<string, int> $byTitle
     * @param Entry|null         $known   the entry already stored for this feature: its translations are kept
     *
     * @return Entry
     */
    private function mappedEntry(string $name, ?MappingTable $mapping, array $locales, array $byTitle, ProposalRun $run, ?array $known): array
    {
        $names = ($mapping?->namesOf($name, $locales) ?? []) + array_intersect_key($known['names'] ?? [], array_flip($locales));
        $default = $locales[0];
        $lowered = mb_strtolower($names[$default] ?? '');

        if (isset($run->takenNames[$lowered])) {
            throw new InvalidMappingTable('The name "%name%" of the mapping table is already the name of another feature to keep.', ['%name%' => $names[$default] ?? '']);
        }

        $run->takenNames[$lowered] = true;
        $featureId = $byTitle[$lowered] ?? null;

        if (null !== $featureId && isset($run->takenIds[$featureId])) {
            $featureId = null;
        }

        if (null !== $featureId) {
            $run->takenIds[$featureId] = true;
        }

        return ['keep' => true, 'featureId' => $featureId, 'names' => $names, 'separator' => ValueSplitter::SEPARATOR, 'values' => $known['values'] ?? [], 'templateIds' => [], 'origin' => 'mapping'];
    }

    /**
     * A feature that holds the same fact as a feature already kept, in another unit, is dropped without asking.
     *
     * @param list<SourceFeature>  $features
     * @param array<string, Entry> $dictionary
     * @param array<string, int>   $groupOf
     *
     * @return list<SourceFeature> the features still to decide
     */
    private function dropSiblingsOfKept(array $features, array $dictionary, ProposalRun $run, array $groupOf): array
    {
        $keptGroups = [];

        foreach (array_replace($dictionary, $run->entries) as $name => $entry) {
            if ($entry['keep'] && isset($groupOf[(string) $name])) {
                $keptGroups[$groupOf[(string) $name]] = true;
            }
        }

        $remaining = [];

        foreach ($features as $feature) {
            if (isset($groupOf[$feature->name], $keptGroups[$groupOf[$feature->name]])) {
                $run->entries[$feature->name] = ['keep' => false, 'featureId' => null, 'names' => [], 'separator' => null, 'values' => [], 'templateIds' => [], 'origin' => 'ai'];
                $run->details[$feature->name] = ['certainty' => 1.0, 'reason' => 'The same measure in another unit is already kept.'];

                continue;
            }

            $remaining[] = $feature;
        }

        return $remaining;
    }

    /**
     * Calls hold at most the limit of features; the features of a unit group stay in one call, so that one answer chooses between them.
     *
     * @param list<SourceFeature> $features
     * @param array<string, int>  $groupOf
     *
     * @return list<list<SourceFeature>>
     */
    private function decisionBatches(array $features, array $groupOf): array
    {
        $placed = [];
        $batches = [];
        $current = [];

        foreach ($features as $feature) {
            if (isset($placed[$feature->name])) {
                continue;
            }

            $unit = [$feature];

            if (isset($groupOf[$feature->name])) {
                foreach ($features as $other) {
                    if ($other->name !== $feature->name && ($groupOf[$other->name] ?? null) === $groupOf[$feature->name]) {
                        $unit[] = $other;
                    }
                }
            }

            foreach ($unit as $member) {
                $placed[$member->name] = true;
            }

            if ([] !== $current && \count($current) + \count($unit) > Limits::DECISIONS_PER_CALL) {
                $batches[] = $current;
                $current = [];
            }

            array_push($current, ...$unit);
        }

        if ([] !== $current) {
            $batches[] = $current;
        }

        return $batches;
    }

    /**
     * @param list<SourceFeature> $batch
     * @param list<string>        $locales
     * @param array<int, string>  $titles
     * @param array<string, int>  $byTitle
     * @param list<int>           $templateIds
     * @param array<string, int>  $groupOf
     */
    private function decide(array $batch, array $locales, ShopSnapshot $shop, array $titles, array $byTitle, array $templateIds, array $groupOf, ProposalRun $run): void
    {
        $default = $locales[0];
        $groups = array_map(static fn (SourceFeature $feature): ?int => $groupOf[$feature->name] ?? null, $batch);

        $supplier = ['features' => array_map(static fn (SourceFeature $feature, int $index): array => [
            'index' => $index,
            'name' => $feature->name,
            'articles' => $feature->articles,
            'sampleValues' => array_map(static fn (string|int $value): string => mb_strimwidth((string) $value, 0, Limits::VALUE_LENGTH, '...', 'UTF-8'), \array_slice(array_keys($feature->values), 0, Limits::SAMPLE_VALUES)),
            'moreValues' => max(0, \count($feature->values) - Limits::SAMPLE_VALUES),
            'unitGroup' => $groupOf[$feature->name] ?? null,
        ], $batch, array_keys($batch))];

        $reference = [
            'defaultLanguage' => $default,
            'languages' => $locales,
            'features' => array_map(static fn (array $feature): array => ['id' => $feature['id'], 'title' => $feature['title']], \array_slice(array_values(array_filter($shop->features, static fn (array $feature): bool => '' !== $feature['title'])), 0, Limits::SHOP_FEATURES)),
            'templates' => array_map(static fn (array $template): array => ['id' => $template['id'], 'name' => $template['name']], $shop->templates),
        ];

        $validator = new DecisionValidator($batch, $locales, $titles, $templateIds, $byTitle, $groups, $run->takenNames, $run->takenIds);
        $data = $this->call(FeaturePrompts::decisionSystem($run->reasonLocale ?? $default), FeaturePrompts::DECISION_INSTRUCTION, ['supplier-features' => $supplier, 'shop-reference' => $reference], FeatureSchemas::decision(), self::DECISION_OUTPUT_TOKENS, $validator, $run);

        foreach ($data['features'] as $answer) {
            $feature = $batch[$answer['index']];
            $details = ['certainty' => (float) $answer['certainty'], 'reason' => mb_strimwidth(trim((string) $answer['reason']), 0, 300, '...', 'UTF-8')];
            $run->details[$feature->name] = $details;

            if (!$answer['keep']) {
                $run->entries[$feature->name] = ['keep' => false, 'featureId' => null, 'names' => [], 'separator' => null, 'values' => [], 'templateIds' => [], 'origin' => 'ai'];

                continue;
            }

            $matched = 0 !== $answer['matchedFeatureId'] ? $answer['matchedFeatureId'] : null;
            $names = [];

            foreach ($answer['names'] as $name) {
                $names[$name['locale']] = trim($name['text']);
            }

            if (null !== $matched) {
                $names[$default] = $titles[$matched];
            }

            $templates = array_values(array_unique($answer['templateIds']));
            sort($templates);

            $entry = ['keep' => true, 'featureId' => $matched, 'names' => $names, 'separator' => ValueSplitter::SEPARATOR, 'values' => [], 'templateIds' => $templates, 'origin' => 'ai'];
            $run->entries[$feature->name] = $entry;
            $this->take($run, $entry, $default);
        }
    }

    /**
     * Asks for the names and the values missing in a language, for the kept features the deposit holds.
     *
     * @param list<SourceFeature>       $candidates
     * @param array<string, Entry|null> $final
     * @param list<string>              $locales
     * @param array<int, string>        $titles
     * @param array<int, list<string>>  $shopValues
     */
    private function translate(array $candidates, array $final, array $locales, array $titles, array $shopValues, ProposalRun $run): void
    {
        $default = $locales[0];
        $items = [];

        foreach ($candidates as $feature) {
            $entry = $final[$feature->name] ?? null;

            if (null === $entry || !$entry['keep']) {
                continue;
            }

            $names = array_values(array_filter($locales, static fn (string $locale): bool => !isset($entry['names'][$locale])));
            $values = [];

            if (!$feature->isFreeForm()) {
                foreach (array_keys($feature->values) as $value) {
                    $value = (string) $value;
                    $missing = array_values(array_filter($locales, static fn (string $locale): bool => !isset($entry['values'][$value][$locale])));

                    if ([] !== $missing) {
                        $values[] = ['text' => $value, 'locales' => $missing];
                    }
                }
            }

            if ([] !== $names || [] !== $values) {
                $items[] = ['feature' => $feature, 'entry' => $entry, 'names' => $names, 'values' => $values];
            }
        }

        foreach ($this->translationBatches($items) as $batch) {
            $this->translateBatch($batch, $locales, $titles, $shopValues, $default, $run);
        }
    }

    /**
     * @param list<array{feature: SourceFeature, entry: Entry, names: list<string>, values: list<array{text: string, locales: list<string>}>}> $items
     *
     * @return list<list<array{feature: SourceFeature, entry: Entry, names: list<string>, values: list<array{text: string, locales: list<string>}>}>>
     */
    private function translationBatches(array $items): array
    {
        $batches = [];
        $current = [];
        $values = 0;

        foreach ($items as $item) {
            $count = \count($item['values']);

            if ([] !== $current && (\count($current) >= Limits::TRANSLATED_FEATURES_PER_CALL || $values + $count > Limits::TRANSLATED_VALUES_PER_CALL)) {
                $batches[] = $current;
                $current = [];
                $values = 0;
            }

            $current[] = $item;
            $values += $count;
        }

        if ([] !== $current) {
            $batches[] = $current;
        }

        return $batches;
    }

    /**
     * @param list<array{feature: SourceFeature, entry: Entry, names: list<string>, values: list<array{text: string, locales: list<string>}>}> $batch
     * @param list<string>                                                                                                                     $locales
     * @param array<int, string>                                                                                                               $titles
     * @param array<int, list<string>>                                                                                                         $shopValues
     */
    private function translateBatch(array $batch, array $locales, array $titles, array $shopValues, string $default, ProposalRun $run): void
    {
        $document = ['defaultLanguage' => $default, 'features' => []];
        $asked = [];

        foreach ($batch as $index => $item) {
            $entry = $item['entry'];
            $existing = null !== $entry['featureId'] ? \array_slice($shopValues[$entry['featureId']] ?? [], 0, Limits::SHOP_VALUES_PER_FEATURE) : [];

            $document['features'][] = [
                'index' => $index,
                'sourceName' => 'mapping' === $entry['origin'] ? ($entry['names'][$default] ?? '') : $item['feature']->name,
                'title' => $entry['names'][$default] ?? ($titles[$entry['featureId']] ?? ''),
                'existingValues' => $existing,
                'names' => $item['names'],
                'values' => array_map(static fn (array $value, int $position): array => ['index' => $position, 'text' => $value['text'], 'locales' => $value['locales']], $item['values'], array_keys($item['values'])),
            ];

            $asked[$index] = ['names' => $item['names'], 'values' => array_map(static fn (array $value): array => $value['locales'], $item['values'])];
        }

        $data = $this->call(FeaturePrompts::TRANSLATION_SYSTEM, FeaturePrompts::TRANSLATION_INSTRUCTION, ['translations' => $document], FeatureSchemas::translation(), self::TRANSLATION_OUTPUT_TOKENS, new TranslationValidator($asked, $locales), $run);

        foreach ($data['features'] as $answer) {
            $item = $batch[$answer['index']];
            $name = $item['feature']->name;
            $entry = $run->entries[$name] ?? $item['entry'];
            $reusable = [];

            foreach (null !== $entry['featureId'] ? ($shopValues[$entry['featureId']] ?? []) : [] as $title) {
                $reusable[mb_strtolower($title)] ??= $title;
            }

            foreach ($answer['names'] as $translated) {
                $entry['names'][$translated['locale']] = trim($translated['text']);
            }

            foreach ($answer['values'] as $value) {
                $source = $item['values'][$value['index']]['text'];
                $texts = $entry['values'][$source] ?? [];

                foreach ($value['translations'] as $translated) {
                    $texts[$translated['locale']] = trim($translated['text']);
                }

                if (isset($texts[$default])) {
                    $texts[$default] = $reusable[mb_strtolower($texts[$default])] ?? $texts[$default];
                }

                $entry['values'][$source] = $texts;
            }

            $run->entries[$name] = $entry;
        }
    }

    /**
     * @param array<string, Entry> $entries
     */
    private function assertNoDuplicateName(array $entries, string $default): void
    {
        $seen = [];
        $ids = [];

        foreach ($entries as $entry) {
            if (!$entry['keep']) {
                continue;
            }

            $name = mb_strtolower($entry['names'][$default] ?? '');

            if ('' !== $name && isset($seen[$name])) {
                throw new InvalidFeatureProposal('Two features of the supplier would become the same feature of the shop');
            }

            $seen[$name] = true;

            if (null !== $entry['featureId']) {
                if (isset($ids[$entry['featureId']])) {
                    throw new InvalidFeatureProposal('Two features of the supplier would become the same feature of the shop');
                }

                $ids[$entry['featureId']] = true;
            }
        }
    }

    /**
     * @param array<string, array<string, mixed>> $documents reference => data
     *
     * @return array<string, mixed>
     *
     * @throws AiCallFailed
     */
    private function call(string $system, string $instruction, array $documents, AiOutputSchema $schema, int $maxOutputTokens, callable $validate, ProposalRun $run): array
    {
        $contents = [];

        foreach ($documents as $reference => $data) {
            $contents[] = new UntrustedContent(
                UntrustedSource::Document,
                json_encode($data, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_HEX_TAG | \JSON_HEX_AMP | \JSON_PRESERVE_ZERO_FRACTION),
                (string) $reference,
            );
        }

        $result = $this->caller->call(new StructuredCall(self::USAGE, $system, $instruction, $contents, $schema, $maxOutputTokens, $run->correlationId, $validate instanceof TranslationValidator), $validate);
        $run->charge($result->cost, $result->attempts);

        return $result->data;
    }
}
