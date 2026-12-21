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
     * The headers of the columns a profile maps to an attribute (a size, a colour of the combinations).
     *
     * @param array<string, mixed> $profile the profile of a supplier model
     *
     * @return list<string>
     */
    public static function attributeHeadersOf(array $profile): array
    {
        $headers = [];

        foreach (\is_array($profile['columns'] ?? null) ? $profile['columns'] : [] as $header => $target) {
            if (\is_array($target) && 'attribute' === ($target['field'] ?? null)) {
                $headers[] = (string) $header;
            }
        }

        return $headers;
    }

    /**
     * The name the catalogue gives to each column mapped to a characteristic or an attribute, by header of the file:
     * the line of the data the AI reads is named after it, as the shop names it, not after the header of the file.
     *
     * @param array<string, mixed> $profile the profile of a supplier model
     *
     * @return array<string, string>
     */
    public static function labelsOf(array $profile): array
    {
        $labels = [];

        foreach (\is_array($profile['columns'] ?? null) ? $profile['columns'] : [] as $header => $target) {
            if (\is_array($target) && \in_array($target['field'] ?? null, ['feature', 'attribute'], true) && \is_string($target['name'] ?? null) && '' !== trim($target['name'])) {
                $labels[(string) $header] = trim($target['name']);
            }
        }

        return $labels;
    }

    /**
     * The data of the product for the AI, one line per header: the values of its rows, each one once. The values of
     * an attribute are in the natural order of sizes (see SizeOrder) rather than in the order of the rows. Only the
     * display changes: a line may carry the name the catalogue gives it instead of the header of the file, and what
     * is stored, and its fingerprint, stay the cells of the file.
     * Null when the file gives nothing to write from.
     *
     * @param list<string>          $attributeHeaders the headers whose values are sorted as sizes
     * @param array<string, string> $labels           the name to show for a header, when it is not the header itself
     */
    public function content(int $productId, array $attributeHeaders = [], array $labels = []): ?UntrustedContent
    {
        $values = [];

        foreach ($this->canonical()['rows'] as $row) {
            foreach ($row as $header => $value) {
                $values[$header][$value] = true;
            }
        }

        $lines = [];

        foreach ($values as $header => $distinct) {
            $given = array_map('strval', array_keys($distinct));
            $ordered = \in_array((string) $header, $attributeHeaders, true) ? SizeOrder::sort($given) : $given;
            $line = ($labels[$header] ?? $header).': '.implode(' | ', \array_slice($ordered, 0, self::MAXIMUM_VALUES_PER_CELL));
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
