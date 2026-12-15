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
use CatalogAssistant\Analysis\DepositInput;
use CatalogAssistant\Analysis\FileSampler;
use CatalogAssistant\Analysis\StrayLines;
use CatalogAssistant\Tests\TemporaryDirectory;
use PHPUnit\Framework\TestCase;

final class FileSamplerTest extends TestCase
{
    use BuildsAnalysis;
    use TemporaryDirectory;

    /**
     * @param list<string> $lines
     */
    private function sample(array $lines, string $header = 'REF;NAME;FAMILY;NOTE'): \CatalogAssistant\Analysis\FileSample
    {
        $path = $this->writeFile('file.csv', $header."\n".implode("\n", $lines)."\n");

        return (new FileSampler($this->opener()))->sample(new DepositInput($path, 'file.csv'));
    }

    public function testTheSampleHoldsTheStartTheMiddleAndTheEndOfTheFileWithinTheBound(): void
    {
        $sample = $this->sample(array_map(static fn (int $number): string => \sprintf('R%d;Name %d;F%d;note', $number, $number, $number % 5), range(1, 1000)));

        $references = array_map(static fn (array $row): string => $row['cells']['REF'], $sample->rows);

        self::assertSame(1000, $sample->rowCount);
        self::assertLessThanOrEqual(AnalysisBounds::SAMPLE_HEAD_ROWS + AnalysisBounds::SAMPLE_SPREAD_ROWS + AnalysisBounds::SAMPLE_TAIL_ROWS, \count($sample->rows));
        self::assertCount(30, $sample->rows);
        self::assertSame(range(1, 10), array_map(static fn (string $reference): int => (int) substr($reference, 1), \array_slice($references, 0, 10)), 'the start');
        self::assertSame(range(991, 1000), array_map(static fn (string $reference): int => (int) substr($reference, 1), \array_slice($references, -10)), 'the end');

        $middle = array_map(static fn (string $reference): int => (int) substr($reference, 1), \array_slice($references, 10, 10));

        self::assertGreaterThan(10, min($middle));
        self::assertLessThan(991, max($middle));
        self::assertGreaterThan(300, max($middle) - min($middle), 'spread over the file, not a block');
        self::assertSame($references, array_values(array_unique($references)), 'no line twice');
    }

    public function testASmallFileIsSentWhole(): void
    {
        $sample = $this->sample(['R1;A;F1;x', 'R2;B;F2;y', 'R3;C;F1;z']);

        self::assertCount(3, $sample->rows);
        self::assertSame(3, $sample->rowCount);
        self::assertSame([2, 3, 4], array_column($sample->rows, 'line'));
    }

    public function testTheDistinctValuesOfAShortColumnAreCountedAndALongColumnIsNotTracked(): void
    {
        $lines = [];

        foreach (range(1, 40) as $number) {
            $lines[] = \sprintf('R%d;Name %d;%s;%s', $number, $number, $number <= 30 ? 'CASQUES' : 'GANTS', str_repeat('long ', 30).$number);
        }

        $sample = $this->sample($lines);

        self::assertSame(['CASQUES' => 30, 'GANTS' => 10], $sample->distinct['FAMILY']['values']);
        self::assertTrue($sample->distinct['FAMILY']['complete']);
        self::assertFalse($sample->distinct['NOTE']['complete'], 'a value longer than '.AnalysisBounds::DISTINCT_VALUE_CHARACTERS.' characters');
        self::assertSame([], $sample->distinct['NOTE']['values']);
    }

    public function testAColumnWithMoreDistinctValuesThanTheTrackingBoundIsNotComplete(): void
    {
        $sample = $this->sample(array_map(static fn (int $number): string => \sprintf('R%d;N;F%d;x', $number, $number), range(1, AnalysisBounds::DISTINCT_TRACKED + 5)));

        self::assertFalse($sample->distinct['FAMILY']['complete']);
        self::assertTrue($sample->distinct['NAME']['complete']);
    }

    public function testTheTextSentIsWithinTheBoundsAndLongCellsAreCut(): void
    {
        $sample = $this->sample(array_map(static fn (int $number): string => \sprintf('R%d;%s;F%d;x', $number, str_repeat('a', 300), $number % 3), range(1, 200)));

        $text = $sample->render(0);

        self::assertLessThanOrEqual(AnalysisBounds::SAMPLE_CHARACTERS_PER_FILE + AnalysisBounds::DISTINCT_CHARACTERS_PER_FILE + 2000, mb_strlen($text));
        self::assertStringNotContainsString(str_repeat('a', 121), $text);
        self::assertStringContainsString('Headers: REF | NAME | FAMILY | NOTE', $text);
        self::assertStringContainsString('F1 x', $text);
    }

    public function testATotalLineAndASecondLineOfHeaderAreSpotted(): void
    {
        $withTotal = $this->sample(['R1;A;F1;10', 'R2;B;F2;20', 'Total;;;30']);
        $secondHeader = $this->sample(['Reference;Name;Family;Amount', 'R1;A;F1;10', 'R2;B;F2;20', 'R3;C;F1;30', 'R4;D;F1;40']);
        $plain = $this->sample(['R1;A;F1;10', 'R2;B;F2;20', 'R3;C;F1;30', 'R4;D;F1;40']);

        self::assertSame(['Total'], array_column(StrayLines::detect($withTotal, 'REF'), 'value'));
        self::assertSame(['Reference'], array_column(StrayLines::detect($secondHeader, 'REF'), 'value'));
        self::assertSame([], StrayLines::detect($plain, 'REF'));
    }

    public function testABoundedSampleReadsNoMoreRowsThanTheBound(): void
    {
        $lines = array_map(static fn (int $number): string => \sprintf('R%d;Name %d;F%d;%s', $number, $number, $number % 5, $number <= 200 ? 'early' : 'late'), range(1, 1000));
        $path = $this->writeFile('file.csv', "REF;NAME;FAMILY;NOTE\n".implode("\n", $lines)."\n");
        $sampler = new FileSampler($this->opener());

        $bounded = $sampler->sample(new DepositInput($path, 'file.csv'), null, null, 200);
        $whole = $sampler->sample(new DepositInput($path, 'file.csv'));

        self::assertSame(200, $bounded->rowCount, 'the rows read, not the size of the file');
        self::assertSame(['early'], array_values(array_unique(array_map(static fn (array $row): string => $row['cells']['NOTE'], $bounded->rows))), 'nothing past the bound is in the sample');
        self::assertSame(1000, $whole->rowCount, 'without a bound the analysis reads the file as before');
        self::assertContains('late', array_map(static fn (array $row): string => $row['cells']['NOTE'], $whole->rows));
        self::assertSame($bounded->headers, $whole->headers);
    }

    public function testABoundBiggerThanTheFileChangesNothing(): void
    {
        $path = $this->writeFile('file.csv', "REF;NAME;FAMILY;NOTE\nR1;A;F1;x\nR2;B;F2;y\n");
        $sampler = new FileSampler($this->opener());

        self::assertEquals($sampler->sample(new DepositInput($path, 'file.csv')), $sampler->sample(new DepositInput($path, 'file.csv'), null, null, 200));
    }
}
