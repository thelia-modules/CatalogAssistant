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
        ];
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
        return new self($this->name, $this->version, $this->headers, $this->files, $this->joinKey, $this->decimalSeparator, $this->profile, $this->dictionaries, $this->instruction, $this->id, $profileId, $this->certaintyThreshold, $this->defaultCategory, $this->categoryExclusions, $this->writing);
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
