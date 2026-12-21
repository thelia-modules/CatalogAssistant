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

namespace CatalogAssistant\Tests\Unit\Writing;

use CatalogAssistant\Writing\HtmlText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HtmlTextTest extends TestCase
{
    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function texts(): iterable
    {
        yield 'nothing' => ['', true];
        yield 'spaces' => [" \t\n", true];
        yield 'empty paragraph' => ['<p></p>', true];
        yield 'paragraph of a non-breaking space entity' => ['<p>&nbsp;</p>', true];
        yield 'paragraph of a non-breaking space character' => ["<p>\u{00A0}</p>", true];
        yield 'numeric entity of a space' => ['<p>&#xA0;&#x20;</p>', true];
        yield 'line breaks' => ['<br><br/><br />', true];
        yield 'nested empty tags' => ['<div><p><strong> </strong></p></div>', true];
        yield 'zero width space' => ["<p>\u{200B}</p>", true];
        yield 'invalid bytes only' => ["<p>\xFF</p>", false];
        yield 'an image alone' => ['<p><img src="guide.jpg" alt=""></p>', false];
        yield 'an image in upper case' => ['<IMG SRC="guide.jpg">', false];
        yield 'a frame' => ['<iframe src="https://example.org/v"></iframe>', false];
        yield 'a video' => ['<video src="v.mp4"></video>', false];
        yield 'an audio' => ['<audio src="a.mp3"></audio>', false];
        yield 'a picture' => ['<picture><source srcset="a.webp"></picture>', false];
        yield 'a vector image' => ['<svg viewBox="0 0 1 1"></svg>', false];
        yield 'an object' => ['<object data="a.pdf"></object>', false];
        yield 'an embed' => ['<embed src="a.pdf">', false];
        yield 'a rule' => ['<hr>', false];
        yield 'a table without a word' => ['<table><tr><td></td></tr></table>', false];
        yield 'a tag that only starts like an image' => ['<imgx></imgx>', true];
        yield 'a word' => ['<p>x</p>', false];
        yield 'a word without tag' => ['x', false];
        yield 'a word among entities' => ['<p>&nbsp;x&nbsp;</p>', false];
        yield 'zero' => ['<p>0</p>', false];
        yield 'escaped tag shown as text' => ['&lt;p&gt;', false];
    }

    #[DataProvider('texts')]
    public function testATextWithNothingLeftOnceTheHtmlIsGoneIsBlank(string $text, bool $blank): void
    {
        self::assertSame($blank, HtmlText::isBlank($text));
    }
}
