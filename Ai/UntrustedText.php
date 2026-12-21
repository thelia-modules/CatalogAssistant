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

namespace CatalogAssistant\Ai;

use Thelia\Domain\Ai\UntrustedContent;
use Thelia\Domain\Ai\UntrustedSource;

/**
 * Turns text of a supplier file into content the AI gateway can wrap as data.
 */
final readonly class UntrustedText
{
    private const MAXIMUM_REFERENCE_BYTES = 2048;

    public static function from(string $reference, string $text): ?UntrustedContent
    {
        $content = self::plain($text);

        if ('' === $content) {
            return null;
        }

        $reference = trim(mb_strcut(mb_scrub($reference, 'UTF-8'), 0, self::MAXIMUM_REFERENCE_BYTES, 'UTF-8'));

        return new UntrustedContent(UntrustedSource::Document, $content, '' === $reference ? null : $reference);
    }

    /**
     * Entities decoded, then every tag removed (an escaped tag is a tag too, none survives), line breaks kept, spaces
     * normalised.
     */
    public static function plain(string $html): string
    {
        $text = mb_scrub($html, 'UTF-8');
        $text = (string) preg_replace('#<\s*/?\s*br\s*/?\s*>#i', "\n", $text);
        $text = (string) preg_replace('#</\s*(?:p|div|li|tr|h[1-6])\s*>#i', "\n", $text);
        $text = strip_tags(html_entity_decode($text, \ENT_QUOTES | \ENT_HTML5, 'UTF-8'));
        $text = (string) preg_replace('/(*UCP)[^\S\n]+/u', ' ', $text);
        $text = (string) preg_replace('/ ?\n ?/', "\n", $text);
        $text = (string) preg_replace('/\n{3,}/', "\n\n", $text);

        return trim($text);
    }
}
