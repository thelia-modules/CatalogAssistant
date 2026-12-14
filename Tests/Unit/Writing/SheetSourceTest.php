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

use CatalogAssistant\Writing\SheetSource;
use PHPUnit\Framework\TestCase;
use Thelia\Domain\Ai\UntrustedSource;

final class SheetSourceTest extends TestCase
{
    public function testTheFingerprintDoesNotDependOnTheOrderOfTheRowsOrOfTheCells(): void
    {
        $one = new SheetSource([20 => ['Taille' => 'L', 'Couleur' => 'Noir'], 10 => ['Couleur' => 'Noir', 'Taille' => 'M']], ['title' => 'Casque', 'chapo' => 'Court']);
        $other = new SheetSource([10 => ['Taille' => 'M', 'Couleur' => 'Noir'], 20 => ['Couleur' => 'Noir', 'Taille' => 'L']], ['chapo' => 'Court', 'title' => 'Casque']);

        self::assertSame($one->fingerprint(), $other->fingerprint());
        self::assertSame($one->toJson(), $other->toJson());
    }

    public function testAChangeOfACellOrOfATextChangesTheFingerprint(): void
    {
        $base = new SheetSource([10 => ['Taille' => 'M']], ['title' => 'Casque']);

        self::assertNotSame($base->fingerprint(), (new SheetSource([10 => ['Taille' => 'L']], ['title' => 'Casque']))->fingerprint());
        self::assertNotSame($base->fingerprint(), (new SheetSource([10 => ['Taille' => 'M']], ['title' => 'Casque jet']))->fingerprint());
        self::assertNotSame($base->fingerprint(), (new SheetSource([10 => ['Taille' => 'M'], 11 => ['Taille' => 'M']], ['title' => 'Casque']))->fingerprint());
    }

    public function testTheSourceIsReadBackAsItWasWritten(): void
    {
        $source = new SheetSource([10 => ['Taille' => 'M', '2024' => 'année', '0' => 'zéro']], ['title' => 'Casque']);

        self::assertEquals($source, SheetSource::fromJson($source->toJson()));
        self::assertSame($source->fingerprint(), SheetSource::fromJson($source->toJson())->fingerprint());
    }

    public function testTheContentGivesEachValueOfAHeaderOnceAcrossTheRows(): void
    {
        $content = (new SheetSource([
            10 => ['Désignation' => 'Casque jet', 'Taille' => 'M'],
            11 => ['Désignation' => 'Casque jet', 'Taille' => 'L'],
            12 => ['Désignation' => 'Casque jet', 'Taille' => 'M'],
        ], []))->content(42);

        self::assertSame(UntrustedSource::Document, $content->source);
        self::assertSame('sheet 42', $content->reference);
        self::assertSame("Désignation: Casque jet\nTaille: M | L", $content->content);
    }

    public function testTheContentIsCleanedLikeAnyTextOfTheFileAndBounded(): void
    {
        $content = (new SheetSource([10 => ['Description' => '<p>Calotte</p><script>x</script>', 'Valeur' => str_repeat('a', 5000)]], []))->content(1);

        self::assertStringNotContainsString('<p>', $content->content);
        self::assertLessThanOrEqual(8000, mb_strlen($content->content));
    }

    public function testASheetWithNoCellGivesNoContent(): void
    {
        self::assertNull((new SheetSource([], ['title' => 'Casque']))->content(1));
        self::assertNull((new SheetSource([10 => []], []))->content(1));
    }

    public function testTheNumberOfValuesOfAHeaderIsBounded(): void
    {
        $rows = [];

        for ($size = 1; $size <= 30; ++$size) {
            $rows[$size] = ['Taille' => 'T'.$size];
        }

        $line = (new SheetSource($rows, []))->content(1)->content;

        self::assertSame(11, substr_count($line, ' | '), 'twelve values');
        self::assertStringContainsString('T12', $line);
        self::assertStringNotContainsString('T13', $line);
    }
}
