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

/**
 * What a text of the catalogue holds once its HTML is gone. The product form of the administration saves "<p></p>"
 * in a text it was given nothing for: such a text is no text.
 */
final readonly class HtmlText
{
    /** An element that holds content or structure without a word: a text made of it is never blank */
    private const CONTENT_ELEMENT = '#<\s*(?:img|picture|svg|iframe|video|audio|object|embed|hr|table)\b#i';

    /**
     * True when nothing is left of the text once the tags are removed, the entities decoded (a non-breaking space
     * included) and every space, line break and invisible space taken out. A text that holds an image, a video, a
     * frame, a rule or a table is never blank, whatever its words.
     */
    public static function isBlank(string $text): bool
    {
        if (1 === preg_match(self::CONTENT_ELEMENT, $text)) {
            return false;
        }

        $visible = html_entity_decode(strip_tags(mb_scrub($text, 'UTF-8')), \ENT_QUOTES | \ENT_HTML5, 'UTF-8');

        return '' === preg_replace('/[\s\p{Z}\p{Cf}]+/u', '', $visible);
    }
}
