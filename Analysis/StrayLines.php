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

namespace CatalogAssistant\Analysis;

/**
 * Lines of a file that are not articles: a total at the bottom, a second line of header under the first. The code
 * spots them on the sample; they are proposed to the merchant as lines to leave out.
 */
final readonly class StrayLines
{
    private const TOTAL = '/^\s*(?:total|totals|totaux|sous[- ]?total|grand total|subtotal)\b/iu';
    private const NUMBER = '/^-?\d[\d\s.,\']*$/u';

    /**
     * @return list<array{value: string, reason: string, rows: int}>
     */
    public static function detect(FileSample $sample, string $keyHeader): array
    {
        $found = [];

        foreach ($sample->rows as $row) {
            $key = trim($row['cells'][$keyHeader] ?? '');

            if ('' !== $key && 1 === preg_match(self::TOTAL, $key)) {
                $found[$key] = ['value' => $key, 'reason' => 'This line looks like a total', 'rows' => 1];
            }
        }

        $first = $sample->rows[0]['cells'] ?? null;

        if (null !== $first && '' !== trim($first[$keyHeader] ?? '') && !self::hasNumber($first)) {
            $following = \array_slice($sample->rows, 1, 5);
            $numeric = \count(array_filter($following, static fn (array $row): bool => self::hasNumber($row['cells'])));

            if (\count($following) >= 3 && $numeric >= 3) {
                $key = trim($first[$keyHeader]);
                $found[$key] ??= ['value' => $key, 'reason' => 'This line looks like a second line of header: it holds no number, the lines below do', 'rows' => 1];
            }
        }

        return array_values($found);
    }

    /**
     * @param array<string, string> $cells
     */
    private static function hasNumber(array $cells): bool
    {
        foreach ($cells as $cell) {
            if (1 === preg_match(self::NUMBER, trim($cell))) {
                return true;
            }
        }

        return false;
    }
}
