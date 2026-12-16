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

namespace CatalogAssistant\Tests\Unit\Merge;

use CatalogAssistant\Merge\ReaderFactoryWorkSourceOpener;
use CatalogAssistant\Tests\TemporaryDirectory;
use CsvImporter\Reader\ReaderFactory;
use PHPUnit\Framework\TestCase;

final class HeaderLinesOpenerTest extends TestCase
{
    use TemporaryDirectory;

    public function testTheOpenerReadsTheHeaderOnTheNumberOfLinesItIsAskedFor(): void
    {
        $path = $this->writeFile('tarif.csv', "REF;Dimensions;;Prix\n;Longueur;Largeur;HT\nA1;10;5;12,00\n");
        $opener = new ReaderFactoryWorkSourceOpener(new ReaderFactory());

        $one = $opener->open($path);
        $two = $opener->open($path, null, null, 2);

        self::assertSame(['REF', 'Dimensions', 'Prix'], $one->headers());
        self::assertSame(['REF', 'Dimensions Longueur', 'Dimensions Largeur', 'Prix HT'], $two->headers());
        self::assertSame(['REF' => 'A1', 'Dimensions Longueur' => '10', 'Dimensions Largeur' => '5', 'Prix HT' => '12,00'], iterator_to_array($two->rows(), false)[0]->cells);
    }
}
