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

namespace CatalogAssistant\Tests\Unit\Ai;

use CatalogAssistant\Ai\UntrustedText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Thelia\Domain\Ai\UntrustedSource;

final class UntrustedTextTest extends TestCase
{
    #[DataProvider('texts')]
    public function testTheTextIsCleanedToPlainLines(string $html, string $expected): void
    {
        self::assertSame($expected, UntrustedText::plain($html));
    }

    public static function texts(): iterable
    {
        yield 'tags removed' => ['<p>Hard <strong>shell</strong> helmet</p>', 'Hard shell helmet'];
        yield 'br' => ['One<br>Two', "One\nTwo"];
        yield 'self closed br' => ['One<br/>Two<br />Three', "One\nTwo\nThree"];
        yield 'closing br' => ['One</br>Two', "One\nTwo"];
        yield 'upper case br' => ['One<BR>Two', "One\nTwo"];
        yield 'paragraphs stay apart' => ['<p>One</p><p>Two</p>', "One\nTwo"];
        yield 'entities decoded' => ['Fish &amp; chips &quot;large&quot; &eacute;t&eacute; &#39;x&#39;', 'Fish & chips "large" été \'x\''];
        yield 'escaped tag is removed like a tag' => ['&lt;b&gt;bold&lt;/b&gt;', 'bold'];
        yield 'escaped script is removed like a tag' => ['&lt;script&gt;alert(1)&lt;/script&gt;ok', 'alert(1)ok'];
        yield 'a comparison stays text' => ['<p>5 &lt; 6 and 7 &gt; 3</p>', '5 < 6 and 7 > 3'];
        yield 'spaces normalised' => ["  Too \t  many&nbsp;&nbsp;spaces  \n\n\n\n  end ", "Too many spaces\n\nend"];
        yield 'script tag removed' => ['Before<script>alert(1)</script>After', 'Beforealert(1)After'];
    }

    public function testAnEmptyTextGivesNothing(): void
    {
        self::assertNull(UntrustedText::from('file.csv', ''));
        self::assertNull(UntrustedText::from('file.csv', "  <p> </p><br>\n&nbsp; "));
    }

    public function testTheTextBecomesDocumentContentWithItsReference(): void
    {
        $content = UntrustedText::from('prices.csv', '<p>Helmet &amp; visor</p>');

        self::assertNotNull($content);
        self::assertSame(UntrustedSource::Document, $content->source);
        self::assertSame('Helmet & visor', $content->content);
        self::assertSame('prices.csv', $content->reference);
    }

    public function testAnEmptyReferenceIsDropped(): void
    {
        self::assertNull(UntrustedText::from('  ', 'Helmet')?->reference);
    }

    public function testALongReferenceIsCutAtTheByteLimitWithoutBreakingACharacter(): void
    {
        $reference = str_repeat('a', 2047).'é'.str_repeat('b', 10);

        $content = UntrustedText::from($reference, 'Helmet');

        self::assertNotNull($content);
        self::assertSame(str_repeat('a', 2047), $content->reference);
        self::assertTrue(mb_check_encoding((string) $content->reference, 'UTF-8'));

        $fits = UntrustedText::from(str_repeat('é', 1024).'z', 'Helmet');
        self::assertSame(2048, \strlen((string) $fits?->reference));
        self::assertTrue(mb_check_encoding((string) $fits?->reference, 'UTF-8'));
    }

    public function testBrokenUtf8IsRepairedInsteadOfFailing(): void
    {
        $content = UntrustedText::from("file\xC3.csv", "Hel\xC3met");

        self::assertNotNull($content);
        self::assertTrue(mb_check_encoding($content->content, 'UTF-8'));
        self::assertTrue(mb_check_encoding((string) $content->reference, 'UTF-8'));
    }
}
