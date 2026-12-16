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
 * The line a file in wide layout holds right under its header and that only names what the columns hold, left out of the
 * articles: what it says in the reference column is kept so that the merchant can see which line it was.
 */
#[Exclude]
final readonly class LabelLine
{
    public function __construct(
        public string $file,
        public int $line,
        public string $key,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self((string) ($data['file'] ?? ''), (int) ($data['line'] ?? 0), (string) ($data['key'] ?? ''));
    }

    /**
     * @return array{file: string, line: int, key: string}
     */
    public function toArray(): array
    {
        return ['file' => $this->file, 'line' => $this->line, 'key' => $this->key];
    }
}
