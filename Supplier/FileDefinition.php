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
 * One file of a supplier deposit: how to recognise it, which column holds the article key,
 * and for a file in long layout which columns hold the name and the value.
 */
#[Exclude]
final readonly class FileDefinition
{
    /**
     * @param list<string>|null $keep        names kept by the pivot of a long file; null keeps every name
     * @param int               $headerLines the lines the header spans: 1, or 2 for a line of groups over the line of the columns
     * @param list<string>|null $seenColumns for a definition that stands for a group of files, the normalised headers seen in any of them; null for one file
     */
    public function __construct(
        public string $role,
        public FileLayout $layout,
        public string $key,
        public ?string $pattern = null,
        public ?string $sheet = null,
        public ?string $nameColumn = null,
        public ?string $valueColumn = null,
        public ?array $keep = null,
        public int $headerLines = 1,
        public ?array $seenColumns = null,
    ) {
        if ('' === trim($role) || '' === trim($key)) {
            throw new InvalidSupplierModel('A file needs a role and the header of its key column');
        }

        if (!\in_array($headerLines, [1, 2], true)) {
            throw new InvalidSupplierModel(\sprintf('The header of the file "%s" spans 1 or 2 lines', $role));
        }

        if (FileLayout::Long === $layout && (null === $nameColumn || '' === trim($nameColumn) || null === $valueColumn || '' === trim($valueColumn))) {
            throw new InvalidSupplierModel(\sprintf('The file "%s" is in long layout: it needs nameColumn and valueColumn', $role));
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $layout = FileLayout::tryFrom((string) ($data['layout'] ?? ''));

        if (null === $layout) {
            throw new InvalidSupplierModel('The layout of a file is "wide" or "long"');
        }

        $keep = $data['keep'] ?? null;

        if (null !== $keep && (!\is_array($keep) || !array_is_list($keep) || \in_array(false, array_map(\is_string(...), $keep), true))) {
            throw new InvalidSupplierModel('"keep" is a list of names');
        }

        $headerLines = $data['headerLines'] ?? 1;

        if (!\is_int($headerLines)) {
            throw new InvalidSupplierModel('"headerLines" is 1 or 2');
        }

        $seenColumns = $data['seenColumns'] ?? null;

        if (null !== $seenColumns && (!\is_array($seenColumns) || !array_is_list($seenColumns) || \in_array(false, array_map(\is_string(...), $seenColumns), true))) {
            throw new InvalidSupplierModel('"seenColumns" is a list of headers');
        }

        return new self(
            self::text($data, 'role') ?? '',
            $layout,
            self::text($data, 'key') ?? '',
            self::text($data, 'pattern'),
            self::text($data, 'sheet'),
            self::text($data, 'nameColumn'),
            self::text($data, 'valueColumn'),
            $keep,
            $headerLines,
            null === $seenColumns ? null : (new HeaderNormalizer())->normalizeAll($seenColumns),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $data = ['role' => $this->role, 'pattern' => $this->pattern, 'sheet' => $this->sheet, 'layout' => $this->layout->value, 'key' => $this->key];

        if (FileLayout::Long === $this->layout) {
            $data['nameColumn'] = $this->nameColumn;
            $data['valueColumn'] = $this->valueColumn;
            $data['keep'] = $this->keep;
        }

        if (1 !== $this->headerLines) {
            $data['headerLines'] = $this->headerLines;
        }

        if (null !== $this->seenColumns) {
            $data['seenColumns'] = $this->seenColumns;
        }

        return $data;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function text(array $data, string $name): ?string
    {
        $value = $data[$name] ?? null;

        if (null !== $value && !\is_string($value)) {
            throw new InvalidSupplierModel(\sprintf('"%s" is a text', $name));
        }

        return $value;
    }
}
