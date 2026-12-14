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

namespace CatalogAssistant\Tests\Unit\Recognition;

use CatalogAssistant\Recognition\HeaderNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HeaderNormalizerTest extends TestCase
{
    #[DataProvider('headers')]
    public function testAHeaderIsLoweredUnaccentedAndMadeOfWordsJoinedByUnderscores(string $header, string $expected): void
    {
        self::assertSame($expected, (new HeaderNormalizer())->normalize($header));
    }

    public static function headers(): iterable
    {
        yield 'accents and case' => ['Référence', 'reference'];
        yield 'spaces' => ['Prix achat HT', 'prix_achat_ht'];
        yield 'punctuation runs collapse' => ['Poids (g)', 'poids_g'];
        yield 'edges are trimmed' => ['  --Désignation--  ', 'designation'];
        yield 'digits are kept' => ['Tarif 2026 / EUR', 'tarif_2026_eur'];
        yield 'cedilla and tilde' => ['Façade Año', 'facade_ano'];
        yield 'only punctuation' => ['(?)', ''];
    }

    public function testASetKeepsOneEntryPerHeaderInOrderAndDropsBlanks(): void
    {
        self::assertSame(['reference', 'prix'], (new HeaderNormalizer())->normalizeAll(['Référence', 'REFERENCE', '', '(?)', 'Prix']));
    }
}
