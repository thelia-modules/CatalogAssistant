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

namespace CatalogAssistant\Recognition;

/**
 * Turns a header into what it is compared by: lower case, no accent, every run of
 * characters that are neither letters nor digits becomes a single "_", trimmed of "_".
 */
final readonly class HeaderNormalizer
{
    public function normalize(string $header): string
    {
        $decomposed = \Normalizer::normalize($header, \Normalizer::FORM_D);
        $plain = preg_replace('/\p{Mn}+/u', '', false === $decomposed ? $header : $decomposed) ?? $header;
        $lower = mb_strtolower($plain);

        return trim((string) preg_replace('/[^\p{L}\p{N}]+/u', '_', $lower), '_');
    }

    /**
     * @param list<string> $headers
     *
     * @return list<string> the set of normalised headers, in order of first appearance, without blanks
     */
    public function normalizeAll(array $headers): array
    {
        $set = [];

        foreach ($headers as $header) {
            $normalized = $this->normalize($header);

            if ('' !== $normalized) {
                $set[$normalized] = true;
            }
        }

        return array_map('strval', array_keys($set));
    }
}
