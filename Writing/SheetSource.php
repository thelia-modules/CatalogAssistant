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

namespace CatalogAssistant\Writing;

use CatalogAssistant\Ai\UntrustedText;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Thelia\Domain\Ai\UntrustedContent;

/**
 * What the supplier file says about one product sheet: the cells of each of its rows (one per combination),
 * and the texts the file gives in the default language.
 */
#[Exclude]
final readonly class SheetSource
{
    private const MAXIMUM_VALUES_PER_CELL = 12;
    private const MAXIMUM_LINE_LENGTH = 1500;
    private const MAXIMUM_SUMMARY_LENGTH = 8000;

    /**
     * @param array<int, array<string, string>> $rows  the cells of each row, by combination
     * @param array<string, string>             $texts raw texts of the file in the default language, by field
     */
    public function __construct(public array $rows, public array $texts)
    {
    }

    public static function fromJson(string $json): self
    {
        $data = json_decode($json, true, 8, \JSON_THROW_ON_ERROR);

        return new self($data['rows'] ?? [], $data['texts'] ?? []);
    }

    public function toJson(): string
    {
        return json_encode($this->canonical(), \JSON_THROW_ON_ERROR | \JSON_FORCE_OBJECT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
    }

    public function fingerprint(): string
    {
        return hash('sha256', $this->toJson());
    }

    /**
     * The data of the product for the AI, one line per header: the values of its rows, each one once.
     * Null when the file gives nothing to write from.
     */
    public function content(int $productId): ?UntrustedContent
    {
        $values = [];

        foreach ($this->canonical()['rows'] as $row) {
            foreach ($row as $header => $value) {
                $values[$header][$value] = true;
            }
        }

        $lines = [];

        foreach ($values as $header => $distinct) {
            $line = $header.': '.implode(' | ', \array_slice(array_map('strval', array_keys($distinct)), 0, self::MAXIMUM_VALUES_PER_CELL));
            $lines[] = mb_strimwidth($line, 0, self::MAXIMUM_LINE_LENGTH, '...', 'UTF-8');
        }

        return UntrustedText::from(\sprintf('sheet %d', $productId), mb_strimwidth(implode("\n", $lines), 0, self::MAXIMUM_SUMMARY_LENGTH, '...', 'UTF-8'));
    }

    /**
     * How many characters of data the AI reads for this sheet.
     */
    public function contentLength(): int
    {
        return mb_strlen($this->content(0)?->content ?? '', 'UTF-8');
    }

    /**
     * @return array{rows: array<int, array<string, string>>, texts: array<string, string>}
     */
    private function canonical(): array
    {
        $rows = $this->rows;
        ksort($rows);

        foreach ($rows as &$row) {
            ksort($row);
        }

        $texts = $this->texts;
        ksort($texts);

        return ['rows' => $rows, 'texts' => $texts];
    }
}
