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
    /**
     * @param list<string>                                                                                                                $headers      normalised headers of the main file
     * @param list<FileDefinition>                                                                                                        $files        the first one is the main file
     * @param array<string, mixed>                                                                                                        $profile      CsvImporter profile, version 2
     * @param array{families: array<string, string>, attributeValues: array<string, array<string, string>>, units: array<string, string>} $dictionaries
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
        return new self($this->name, $this->version, $this->headers, $this->files, $this->joinKey, $this->decimalSeparator, $this->profile, $this->dictionaries, $this->instruction, $this->id, $profileId);
    }

    /**
     * @param array<mixed> $dictionaries
     *
     * @return array{families: array<string, string>, attributeValues: array<string, array<string, string>>, units: array<string, string>}
     */
    private static function dictionariesFrom(array $dictionaries): array
    {
        $families = $dictionaries['families'] ?? [];
        $attributeValues = $dictionaries['attributeValues'] ?? [];
        $units = $dictionaries['units'] ?? [];

        if (!self::isTextMap($families) || !self::isTextMap($units) || !\is_array($attributeValues) || array_filter($attributeValues, static fn (mixed $values): bool => !self::isTextMap($values)) !== []) {
            throw new InvalidSupplierModel('The dictionaries "families" and "units" map texts to texts, "attributeValues" maps an attribute to such a map');
        }

        return ['families' => $families, 'attributeValues' => $attributeValues, 'units' => $units];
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
