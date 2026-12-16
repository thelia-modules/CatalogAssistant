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

use CatalogAssistant\Ai\AiCallFailed;
use CatalogAssistant\Analysis\AnalysisSchemas;
use CatalogAssistant\Analysis\DepositInput;
use CatalogAssistant\Analysis\FileSampler;
use CatalogAssistant\Analysis\ProfileRows;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Tests\Ai\ScriptedGateway;
use CatalogAssistant\Tests\TemporaryDirectory;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer;
use PHPUnit\Framework\TestCase;

final class HeaderLinesAnalysisTest extends TestCase
{
    use BuildsAnalysis;
    use TemporaryDirectory;

    private const LINES = [
        ['REF', 'Dimensions', '', '', 'Prix'],
        ['', 'Longueur', 'Largeur', 'Poids', 'HT'],
        ['A1', '10', '5', '2,5', '12,00'],
        ['B2', '20', '6', '3,5', '15,00'],
    ];

    /**
     * @return list<DepositInput>
     */
    private function csvDeposit(): array
    {
        $path = $this->writeFile('tarif.csv', implode("\n", array_map(static fn (array $line): string => implode(';', $line), self::LINES))."\n");

        return [new DepositInput($path, 'tarif.csv')];
    }

    /**
     * @return list<DepositInput>
     */
    private function mergedWorkbookDeposit(): array
    {
        $options = new Options();
        $options->mergeCells(1, 1, 3, 1);
        $path = $this->directory().'/tarif.xlsx';
        $writer = new Writer($options);
        $writer->openToFile($path);

        foreach (self::LINES as $line) {
            $writer->addRow(new Row(array_map(static fn (string $value): Cell => Cell::fromValue($value), $line)));
        }

        $writer->close();

        return [new DepositInput($path, 'tarif.xlsx')];
    }

    /**
     * @return array<string, mixed>
     */
    private function answer(int $headerLines, string $price = 'Prix HT', string $feature = 'Dimensions Longueur'): array
    {
        $column = static fn (string $name, string $field, ?string $feature = null): array => ['column' => $name, 'field' => $field, 'name' => $feature, 'locale' => null, 'certainty' => 0.9, 'reason' => 'The header says so'];

        return [
            'files' => [['file' => 0, 'role' => 'price', 'layout' => 'wide', 'key' => 'REF', 'headerLines' => $headerLines, 'nameColumn' => null, 'valueColumn' => null, 'keep' => null]],
            'decimalSeparator' => ',',
            'columns' => [$column('REF', 'reference'), $column($price, 'price'), $column($feature, 'feature', 'Longueur')],
            'rules' => [],
            'grouping' => null,
            'defaultCategory' => null,
        ];
    }

    /**
     * @param list<DepositInput> $deposit
     */
    private function analyse(ScriptedGateway $gateway, array $deposit): \CatalogAssistant\Analysis\FileAnalysis
    {
        return $this->fileAnalyzer($gateway)->analyse('New supplier', $deposit, $this->shop(), 'fr_FR');
    }

    public function testAFileWhoseFirstTwoLinesMayBeOneHeaderIsOfferedBothReadingsAndTheAnswerPicksTwoLines(): void
    {
        $gateway = new ScriptedGateway([ScriptedGateway::structured($this->answer(2))]);

        $analysis = $this->analyse($gateway, $this->csvDeposit());

        $documents = implode("\n", array_map(static fn ($content): string => $content->content, $gateway->requests[0]->untrustedContents));
        self::assertStringContainsString('Headers: REF | Dimensions | Prix', $documents);
        self::assertStringContainsString('the headers are: REF | Dimensions Longueur | Dimensions Largeur | Dimensions Poids | Prix HT', $documents);
        self::assertSame(2, $analysis->skeleton->files[0]->headerLines);
        self::assertSame(2, $analysis->skeleton->toArray()['files'][0]['headerLines']);
        self::assertSame('price', $analysis->candidate->profile['columns']['Prix HT']['field']);
        self::assertSame(2, $analysis->proposals[0]->rows, 'the rows counted are those after the two header lines');
    }

    public function testTheAnswerKeepsOneLineWhenTheHeaderIsOnOneLine(): void
    {
        $gateway = new ScriptedGateway([ScriptedGateway::structured($this->answer(1, 'Prix', 'Dimensions'))]);

        $analysis = $this->analyse($gateway, $this->csvDeposit());

        self::assertSame(1, $analysis->skeleton->files[0]->headerLines);
        self::assertArrayNotHasKey('headerLines', $analysis->skeleton->toArray()['files'][0]);
    }

    public function testAWorkbookWithMergedGroupsIsOnlyReadableOnTwoLinesAndOneLineIsRefused(): void
    {
        $gateway = new ScriptedGateway([ScriptedGateway::structured($this->answer(1)), ScriptedGateway::structured($this->answer(2))]);

        $analysis = $this->analyse($gateway, $this->mergedWorkbookDeposit());

        self::assertCount(2, $gateway->requests, 'the answer with one header line is refused, then asked again');
        self::assertStringContainsString('headerLines', $gateway->requests[1]->messages[1]->content);
        self::assertSame(2, $analysis->skeleton->files[0]->headerLines);
        self::assertSame('feature', $analysis->candidate->profile['columns']['Dimensions Longueur']['field']);
    }

    public function testTwoHeaderLinesAreRefusedForAFileThatWasNotOfferedThatReading(): void
    {
        $path = $this->writeFile('plain.csv', "REF;Prix\nA1;12,00\nB2;15,00\n");
        $answer = $this->answer(2);
        $answer['columns'] = [['column' => 'REF', 'field' => 'reference', 'name' => null, 'locale' => null, 'certainty' => 0.9, 'reason' => 'The header says so']];
        $gateway = new ScriptedGateway([ScriptedGateway::structured($answer), ScriptedGateway::structured($answer)]);

        $this->expectException(AiCallFailed::class);

        $this->analyse($gateway, [new DepositInput($path, 'plain.csv')]);
    }

    public function testTheProbeOfTwoHeaderLinesStaysQuietOnAPlainFile(): void
    {
        $path = $this->writeFile('plain.csv', "REF;Prix\nA1;12,00\nB2;15,00\n");

        $read = (new FileSampler($this->opener()))->readHeaders(new DepositInput($path, 'plain.csv'));

        self::assertSame(['headers' => ['REF', 'Prix'], 'headerLines' => 1, 'twoLines' => null], $read);
    }

    public function testTheReadingOnTwoLinesNamesTheColumnsAndStartsTheRowsAfterThem(): void
    {
        $sampler = new FileSampler($this->opener());
        $input = $this->csvDeposit()[0];

        $read = $sampler->readHeaders($input);
        $sample = $sampler->sample($input, null, null, null, 2);

        self::assertSame(['REF', 'Dimensions', 'Prix'], $read['headers']);
        self::assertSame(['REF', 'Dimensions Longueur', 'Dimensions Largeur', 'Dimensions Poids', 'Prix HT'], $read['twoLines']);
        self::assertSame(['REF', 'Dimensions Longueur', 'Dimensions Largeur', 'Dimensions Poids', 'Prix HT'], $sample->headers);
        self::assertSame(2, $sample->rowCount);
        self::assertSame(3, $sample->rows[0]['line']);
        self::assertSame(['REF' => 'A1', 'Dimensions Longueur' => '10', 'Dimensions Largeur' => '5', 'Dimensions Poids' => '2,5', 'Prix HT' => '12,00'], $sample->rows[0]['cells']);
    }

    public function testTheRowsOfAModelOnTwoHeaderLinesAreReadUnderTheComposedNames(): void
    {
        $data = self::acmeData();
        $data['files'] = [['role' => 'price', 'pattern' => null, 'sheet' => null, 'layout' => 'wide', 'key' => 'REF', 'headerLines' => 2]];
        $data['profile']['columns'] = ['REF' => ['field' => 'reference'], 'Prix HT' => ['field' => 'price']];
        $data['profile']['rules'] = [];

        $rows = iterator_to_array((new ProfileRows($this->opener(), $this->ruleFactory()))->rows(SupplierModelDefinition::fromArray($data), $this->csvDeposit()), false);

        self::assertCount(2, $rows);
        self::assertSame('A1', $rows[0]['REF']);
        self::assertSame('12,00', $rows[0]['Prix HT']);
    }

    public function testTheSchemaOfTheAnswerAsksForTheHeaderLinesOfEachFile(): void
    {
        $properties = AnalysisSchemas::fileAnalysis()->schema['properties']['files']['items']['properties'];

        self::assertSame(['type' => 'integer', 'enum' => [1, 2]], $properties['headerLines']);
    }

    public function testTheDocumentsTellThatTheHeaderOfAFileSpansTwoLinesWhenOnlyThatReadingWorks(): void
    {
        $gateway = new ScriptedGateway([ScriptedGateway::structured($this->answer(2))]);

        $this->analyse($gateway, $this->mergedWorkbookDeposit());

        $documents = implode("\n", array_map(static fn ($content): string => $content->content, $gateway->requests[0]->untrustedContents));
        self::assertStringContainsString('The header of this file spans its first two lines', $documents);
        self::assertStringContainsString('Headers: REF | Dimensions Longueur | Dimensions Largeur | Dimensions Poids | Prix HT', $documents);
        self::assertStringContainsString('"headerLines" 2', $gateway->requests[0]->system);
    }
}
