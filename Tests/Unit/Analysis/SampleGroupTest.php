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

namespace CatalogAssistant\Tests\Unit\Analysis;

use CatalogAssistant\Analysis\AnalysisBounds;
use CatalogAssistant\Analysis\FileSample;
use CatalogAssistant\Analysis\SampleGroup;
use PHPUnit\Framework\TestCase;

final class SampleGroupTest extends TestCase
{
    public function testEveryListOfHeadersOfAGroupIsBounded(): void
    {
        $oneLine = new SampleGroup(40);
        $twoLines = new SampleGroup(40);

        foreach (range(1, 40) as $file) {
            $headers = array_map(static fn (int $column): string => "A rather long name of the column $column of the file $file", range(1, 100));
            $oneLine->add(new FileSample("file $file.csv", $headers, 1, 0, [], []));
            $twoLines->add(new FileSample("file $file.csv", $headers, 1, 0, [], [], null, 2));
        }

        $text = $oneLine->sample()->withTwoLineReading($twoLines->sample())->render(0);

        foreach (explode("\n", $text) as $line) {
            self::assertLessThan(AnalysisBounds::HEADER_CHARACTERS_PER_GROUP + 500, mb_strlen($line), mb_substr($line, 0, 80));
        }
    }
}
