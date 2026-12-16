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

namespace CatalogAssistant\Deposit;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * One file of a deposit: where it is kept, the name the merchant gave it (for display and for the name patterns of the
 * supplier model, never for a path), its size and the hash of its content when it was deposited. The column headers (read
 * on the first line, and on the first two lines when they may be one header) and the sheets of a workbook are read once,
 * when the file is deposited, so that no page has to open the file again.
 */
#[Exclude]
final readonly class DepositedFile
{
    /**
     * @param list<string>|null $headers        the column names of the sheet the deposit read (the one the supplier model reads, else the first); null for a deposit made before they were kept
     * @param list<string>|null $sheets         the sheet names of a workbook, none for a text file; null for a deposit made before they were kept
     * @param list<string>|null $twoLineHeaders the headers when the first two lines are read as one header (a line of groups over the line of the columns); null when the file does not look like that, and for a deposit made before they were kept
     */
    public function __construct(
        public string $path,
        public string $name,
        public int $size,
        public string $sha256,
        public ?array $headers = null,
        public ?array $sheets = null,
        public ?array $twoLineHeaders = null,
    ) {
    }

    /**
     * @return array{path: string, name: string, size: int, sha256: string, headers?: list<string>, sheets?: list<string>, twoLineHeaders?: list<string>}
     */
    public function toArray(): array
    {
        $data = ['path' => $this->path, 'name' => $this->name, 'size' => $this->size, 'sha256' => $this->sha256];

        if (null !== $this->headers) {
            $data['headers'] = $this->headers;
        }

        if (null !== $this->sheets) {
            $data['sheets'] = $this->sheets;
        }

        if (null !== $this->twoLineHeaders) {
            $data['twoLineHeaders'] = $this->twoLineHeaders;
        }

        return $data;
    }

    /**
     * @param array<mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            (string) ($data['path'] ?? ''),
            (string) ($data['name'] ?? ''),
            (int) ($data['size'] ?? 0),
            (string) ($data['sha256'] ?? ''),
            self::texts($data['headers'] ?? null),
            self::texts($data['sheets'] ?? null),
            self::texts($data['twoLineHeaders'] ?? null),
        );
    }

    /**
     * @return list<string>|null
     */
    private static function texts(mixed $value): ?array
    {
        return \is_array($value) ? array_values(array_map(static fn (mixed $text): string => (string) $text, $value)) : null;
    }
}
