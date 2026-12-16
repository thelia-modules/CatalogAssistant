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

namespace CatalogAssistant\Merge;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * The lines of a file in wide layout left out because their reference was already read higher in the same file: the
 * first line of a reference is the one that stays.
 */
#[Exclude]
final readonly class RepeatedReferences
{
    public const MAX_EXAMPLES = 5;

    /**
     * @param int          $rows     the lines left out
     * @param list<string> $examples the first references met again, in the order of the file
     */
    public function __construct(
        public string $file,
        public int $rows,
        public array $examples,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            (string) ($data['file'] ?? ''),
            (int) ($data['rows'] ?? 0),
            \is_array($data['examples'] ?? null) ? array_values(array_filter($data['examples'], \is_string(...))) : [],
        );
    }

    /**
     * @return array{file: string, rows: int, examples: list<string>}
     */
    public function toArray(): array
    {
        return ['file' => $this->file, 'rows' => $this->rows, 'examples' => $this->examples];
    }
}
