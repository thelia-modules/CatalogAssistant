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

namespace CatalogAssistant\Supplier;

use CatalogAssistant\Recognition\HeaderNormalizer;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * What the module knows about one supplier: how to recognise its files, how to join and pivot
 * them into one table, the profile that table is imported with, what was learned, and how to write.
 */
#[Exclude]
final readonly class SupplierModelDefinition
{
    private const FEATURE_ORIGINS = ['ai', 'mapping', 'merchant'];

    /**
     * @param list<string>                                                                                                                                                                                                                                                                                                                                                        $headers            normalised headers of the main file
     * @param list<FileDefinition>                                                                                                                                                                                                                                                                                                                                                $files              the first one is the main file
     * @param array<string, mixed>                                                                                                                                                                                                                                                                                                                                                $profile            CsvImporter profile, version 2
     * @param array{families: array<string, string>, attributeValues: array<string, array<string, string>>, units: array<string, string>, references: array<string, string>, features: array<string, array{keep: bool, featureId: ?int, names: array<string, string>, separator: ?string, values: array<string, array<string, string>>, templateIds: list<int>, origin: string}>} $dictionaries
     * @param list<string>                                                                                                                                                                                                                                                                                                                                                        $categoryExclusions names of shop categories that are never proposed
     * @param list<array{kind: string, column: ?string, value: string, attribute: ?string}>                                                                                                                                                                                                                                                                                       $unmatched          values of the files an analysis left without asking the AI to the end: in no dictionary, the files that hold them are not imported
     */
    public function __construct(
        public string $name,
        public int $version,
        public array $headers,
        public array $files,
        public string $joinKey,
        public ?string $decimalSeparator,
        public array $profile,
        public array $dictionaries,
        public string $instruction,
        public ?int $id = null,
        public ?int $profileId = null,
        public float $certaintyThreshold = 0.8,
        public ?string $defaultCategory = null,
        public array $categoryExclusions = [],
        public WritingSettings $writing = new WritingSettings(),
        public array $unmatched = [],
    ) {
        if ('' === trim($name) || mb_strlen($name) > 100) {
            throw new InvalidSupplierModel('The name of a supplier model holds 1 to 100 characters');
        }

        if ($version < 1) {
            throw new InvalidSupplierModel('The version of a supplier model starts at 1');
        }

        if ([] === $files) {
            throw new InvalidSupplierModel('A supplier model describes at least one file');
        }

        if ('' === trim($joinKey)) {
            throw new InvalidSupplierModel('A supplier model needs the name of its join key');
        }

        if (null !== $decimalSeparator && !\in_array($decimalSeparator, ['.', ','], true)) {
            throw new InvalidSupplierModel('The decimal separator is a dot or a comma');
        }

        if (!\is_array($profile['columns'] ?? null)) {
            throw new InvalidSupplierModel('The profile of a supplier model holds its columns in "columns"');
        }

        if (!is_finite($certaintyThreshold) || $certaintyThreshold <= 0.0 || $certaintyThreshold > 1.0) {
            throw new InvalidSupplierModel('The certainty threshold is a number above 0 and up to 1');
        }

        if (null !== $defaultCategory && '' === trim($defaultCategory)) {
            throw new InvalidSupplierModel('The default category is a category path, or nothing');
        }

        if (!array_is_list($categoryExclusions) || !self::isTextList($categoryExclusions)) {
            throw new InvalidSupplierModel('The category exclusions are a list of category names');
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data, ?int $id = null, ?int $profileId = null): self
    {
        $recognition = $data['recognition'] ?? [];
        $files = $data['files'] ?? null;

        if (!\is_array($recognition) || !\is_array($files) || !array_is_list($files)) {
            throw new InvalidSupplierModel('A supplier model holds "recognition" and a list of "files"');
        }

        $headers = $recognition['headers'] ?? [];

        if (!\is_array($headers) || \in_array(false, array_map(\is_string(...), $headers), true)) {
            throw new InvalidSupplierModel('The recognition headers are a list of texts');
        }

        $profile = $data['profile'] ?? null;

        if (!\is_array($profile)) {
            throw new InvalidSupplierModel('A supplier model holds its "profile"');
        }

        $dictionaries = $data['dictionaries'] ?? [];

        if (!\is_array($dictionaries)) {
            throw new InvalidSupplierModel('"dictionaries" is an object');
        }

        $normalizer = new HeaderNormalizer();
        $writing = $data['writing'] ?? [];

        if (!\is_array($writing)) {
            throw new InvalidSupplierModel('"writing" is an object');
        }

        $threshold = $data['certaintyThreshold'] ?? 0.8;

        if (!\is_int($threshold) && !\is_float($threshold)) {
            throw new InvalidSupplierModel('The certainty threshold is a number above 0 and up to 1');
        }

        $defaultCategory = $data['defaultCategory'] ?? null;

        if (null !== $defaultCategory && !\is_string($defaultCategory)) {
            throw new InvalidSupplierModel('The default category is a category path, or nothing');
        }

        $exclusions = $data['categoryExclusions'] ?? [];

        if (!\is_array($exclusions) || !array_is_list($exclusions) || !self::isTextList($exclusions)) {
            throw new InvalidSupplierModel('The category exclusions are a list of category names');
        }

        $unmatched = $data['unmatched'] ?? [];

        if (!\is_array($unmatched) || !array_is_list($unmatched) || array_filter($unmatched, static fn (mixed $entry): bool => !\is_array($entry) || !\is_string($entry['kind'] ?? null) || !\is_string($entry['value'] ?? null)) !== []) {
            throw new InvalidSupplierModel('The values left without a match are a list of kinds and texts');
        }

        return new self(
            (string) ($data['name'] ?? ''),
            (int) ($data['version'] ?? 1),
            $normalizer->normalizeAll(array_values($headers)),
            array_map(static fn (mixed $file): FileDefinition => \is_array($file) ? FileDefinition::fromArray($file) : throw new InvalidSupplierModel('A file is an object'), $files),
            (string) ($data['joinKey'] ?? ''),
            isset($data['decimalSeparator']) ? (string) $data['decimalSeparator'] : null,
            $profile,
            self::dictionariesFrom($dictionaries),
            (string) ($data['instruction'] ?? ''),
            $id,
            $profileId,
            (float) $threshold,
            $defaultCategory,
            $exclusions,
            WritingSettings::fromArray($writing),
            $unmatched,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'version' => $this->version,
            'recognition' => ['headers' => $this->headers],
            'joinKey' => $this->joinKey,
            'decimalSeparator' => $this->decimalSeparator,
            'files' => array_map(static fn (FileDefinition $file): array => $file->toArray(), $this->files),
            'certaintyThreshold' => $this->certaintyThreshold,
            'defaultCategory' => $this->defaultCategory,
            'categoryExclusions' => $this->categoryExclusions,
            'writing' => $this->writing->toArray(),
            'dictionaries' => $this->dictionaries,
            'instruction' => $this->instruction,
            'profile' => $this->profile,
        ] + ([] === $this->unmatched ? [] : ['unmatched' => $this->unmatched]);
    }

    /**
     * Name patterns of the files a deposit of this supplier holds.
     *
     * @return list<string>
     */
    public function filePatterns(): array
    {
        return array_values(array_filter(array_map(static fn (FileDefinition $file): ?string => $file->pattern, $this->files)));
    }

    public function withProfileId(?int $profileId): self
    {
        return new self($this->name, $this->version, $this->headers, $this->files, $this->joinKey, $this->decimalSeparator, $this->profile, $this->dictionaries, $this->instruction, $this->id, $profileId, $this->certaintyThreshold, $this->defaultCategory, $this->categoryExclusions, $this->writing, $this->unmatched);
    }

    /**
     * Adds values left without a match and forgets the ones a dictionary holds now.
     *
     * @param list<array{kind: string, column: ?string, value: string, attribute: ?string}> $added
     */
    public function withUnmatched(array $added = []): self
    {
        $known = $this->knownValues();
        $kept = [];

        foreach ([...$this->unmatched, ...$added] as $entry) {
            $value = mb_strtolower(trim($entry['value']));

            if (!isset($known[$entry['kind']."\x1F".($entry['attribute'] ?? '')][$value])) {
                $kept[$entry['kind']."\x1F".($entry['column'] ?? '')."\x1F".$value] = $entry;
            }
        }

        return $this->withChanges(['unmatched' => array_values($kept)]);
    }

    /**
     * @param \Closure(array{kind: string, column: ?string, value: string, attribute: ?string}): bool $keeps
     */
    public function keepingUnmatched(\Closure $keeps): self
    {
        return $this->withChanges(['unmatched' => array_values(array_filter($this->unmatched, $keeps))]);
    }

    /**
     * Whether a value still waits for an answer: no dictionary holds it, and its column is still read the way it was when
     * the value was left, as the category, as this attribute, or, for a product, with no category column at all. A column
     * the merchant has turned into something else leaves nothing to say about its values: a rule written for them would
     * put a category or a value in another field. The answer changes again if the column does.
     *
     * @param list<string> $openColumns columns whose question is still open: not in the model yet, so not corrected
     */
    public function awaits(string $kind, ?string $column, string $value, ?string $attribute = null, array $openColumns = []): bool
    {
        if ($this->knows($kind, $value, $attribute)) {
            return false;
        }

        if (\in_array($column, $openColumns, true)) {
            return true;
        }

        $target = null === $column ? null : ($this->profile['columns'][$column] ?? null);

        return match ($kind) {
            'family' => null === $column || 'category' === ($target['field'] ?? null),
            'attribute_value' => null === $column || ('attribute' === ($target['field'] ?? null)
                && mb_strtolower(trim((string) ($target['name'] ?? $column))) === mb_strtolower(trim((string) $attribute))),
            'reference' => !$this->readsACategoryColumn(),
            default => true,
        };
    }

    public function readsACategoryColumn(): bool
    {
        return \in_array('category', array_column($this->profile['columns'], 'field'), true);
    }

    /**
     * Whether the column of a family or of the value of an attribute is read as something else: a rule written there for
     * this value would put a category, or the value of an attribute, in another field. A column that is not read at all is not.
     */
    public function readsAsAnotherField(string $kind, ?string $column, ?string $attribute = null): bool
    {
        $target = null === $column ? null : ($this->profile['columns'][$column] ?? null);

        return null !== $target && match ($kind) {
            'family' => 'category' !== $target['field'],
            'attribute_value' => 'attribute' !== $target['field']
                || mb_strtolower(trim((string) ($target['name'] ?? $column))) !== mb_strtolower(trim((string) $attribute)),
            default => false,
        };
    }

    /**
     * The values left without a match that still wait. The others stay in the model: their column may be read again.
     *
     * @param list<string> $openColumns see awaits()
     *
     * @return list<array{kind: string, column: ?string, value: string, attribute: ?string}>
     */
    public function awaitedUnmatched(array $openColumns = []): array
    {
        return array_values(array_filter($this->unmatched, fn (array $entry): bool => $this->awaits($entry['kind'], $entry['column'] ?? null, $entry['value'], $entry['attribute'] ?? null, $openColumns)));
    }

    /**
     * True when the dictionary of this kind of value holds it.
     */
    public function knows(string $kind, string $value, ?string $attribute = null): bool
    {
        return isset($this->knownValues()[$kind."\x1F".($attribute ?? '')][mb_strtolower(trim($value))]);
    }

    /**
     * @return array<string, array<string, true>> the values of the dictionaries, by kind of value and attribute
     */
    private function knownValues(): array
    {
        $maps = ["family\x1F" => $this->dictionaries['families'], "reference\x1F" => $this->dictionaries['references']];

        foreach ($this->dictionaries['attributeValues'] as $attribute => $values) {
            $maps["attribute_value\x1F".$attribute] = $values;
        }

        return array_map(static fn (array $map): array => array_fill_keys(array_map(static fn (int|string $value): string => mb_strtolower(trim((string) $value)), array_keys($map)), true), $maps);
    }

    /**
     * Replaces keys of the first level of the model. A dictionary is replaced as a whole: pass the complete "dictionaries".
     *
     * @param array<string, mixed> $data
     */
    public function withChanges(array $data): self
    {
        return self::fromArray(array_replace($this->toArray(), $data), $this->id, $this->profileId);
    }

    /**
     * @param array<mixed> $dictionaries
     *
     * @return array{families: array<string, string>, attributeValues: array<string, array<string, string>>, units: array<string, string>, references: array<string, string>, features: array<string, array{keep: bool, featureId: ?int, names: array<string, string>, separator: ?string, values: array<string, array<string, string>>, templateIds: list<int>, origin: string}>}
     */
    private static function dictionariesFrom(array $dictionaries): array
    {
        $families = $dictionaries['families'] ?? [];
        $attributeValues = $dictionaries['attributeValues'] ?? [];
        $units = $dictionaries['units'] ?? [];
        $references = $dictionaries['references'] ?? [];
        $features = $dictionaries['features'] ?? [];

        if (!self::isTextMap($families) || !self::isTextMap($units) || !self::isTextMap($references) || !\is_array($attributeValues) || array_filter($attributeValues, static fn (mixed $values): bool => !self::isTextMap($values)) !== []) {
            throw new InvalidSupplierModel('The dictionaries "families", "units" and "references" map texts to texts, "attributeValues" maps an attribute to such a map');
        }

        if (!\is_array($features)) {
            throw new InvalidSupplierModel('The dictionary "features" maps the name of a supplier feature to its description');
        }

        $normalised = [];

        foreach ($features as $name => $feature) {
            $normalised[(string) $name] = self::featureFrom((string) $name, $feature);
        }

        return ['families' => $families, 'attributeValues' => $attributeValues, 'units' => $units, 'references' => $references, 'features' => $normalised];
    }

    /**
     * @return array{keep: bool, featureId: ?int, names: array<string, string>, separator: ?string, values: array<string, array<string, string>>, templateIds: list<int>, origin: string}
     */
    private static function featureFrom(string $name, mixed $feature): array
    {
        $broken = static fn (string $reason): InvalidSupplierModel => new InvalidSupplierModel(\sprintf('The feature "%s" of the dictionaries %s', $name, $reason));

        if ('' === $name || !\is_array($feature)) {
            throw $broken('is described by an object, under a name that is not empty');
        }

        $keep = $feature['keep'] ?? false;
        $featureId = $feature['featureId'] ?? null;
        $names = $feature['names'] ?? [];
        $separator = $feature['separator'] ?? null;
        $values = $feature['values'] ?? [];
        $templateIds = $feature['templateIds'] ?? [];
        $origin = $feature['origin'] ?? 'ai';

        if (!\is_bool($keep)) {
            throw $broken('has a "keep" that is true or false');
        }

        if (null !== $featureId && (!\is_int($featureId) || $featureId < 1)) {
            throw $broken('has a "featureId" that is a feature id, or null');
        }

        if (!self::isTextMap($names)) {
            throw $broken('has "names" that map a locale to a name');
        }

        if (null !== $separator && (!\is_string($separator) || '' === $separator)) {
            throw $broken('has a "separator" that is a text, or null');
        }

        if (!\is_array($values) || array_filter($values, static fn (mixed $translations): bool => !self::isTextMap($translations)) !== [] || \in_array('', array_map(strval(...), array_keys($values)), true)) {
            throw $broken('has "values" that map a source value to its translations by locale');
        }

        if (!\is_array($templateIds) || !array_is_list($templateIds) || array_filter($templateIds, static fn (mixed $id): bool => !\is_int($id) || $id < 1) !== []) {
            throw $broken('has "templateIds" that are a list of template ids');
        }

        if (!\in_array($origin, self::FEATURE_ORIGINS, true)) {
            throw $broken('has an "origin" that is "ai", "mapping" or "merchant"');
        }

        return ['keep' => $keep, 'featureId' => $featureId, 'names' => $names, 'separator' => $separator, 'values' => $values, 'templateIds' => $templateIds, 'origin' => $origin];
    }

    private static function isTextList(mixed $value): bool
    {
        return \is_array($value) && array_filter($value, static fn (mixed $item): bool => !\is_string($item) || '' === trim($item)) === [];
    }

    private static function isTextMap(mixed $value): bool
    {
        if (!\is_array($value)) {
            return false;
        }

        foreach ($value as $key => $item) {
            if (!\is_string($item) || '' === (string) $key) {
                return false;
            }
        }

        return true;
    }
}
