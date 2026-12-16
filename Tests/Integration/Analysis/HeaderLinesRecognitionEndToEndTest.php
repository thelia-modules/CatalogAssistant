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

namespace CatalogAssistant\Tests\Integration\Analysis;

use CatalogAssistant\Analysis\DepositInput;
use CatalogAssistant\Analysis\FileAnalyzer;
use CatalogAssistant\Analysis\OutcomeStatus;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CatalogAssistant\Tests\Ai\ScriptedGateway;
use CatalogAssistant\Tests\TemporaryDirectory;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer;
use Thelia\Test\IntegrationTestCase;

final class HeaderLinesRecognitionEndToEndTest extends IntegrationTestCase
{
    use AnalysisFixtures;
    use TemporaryDirectory;

    private const LINES = [
        ['REF', 'Dimensions', '', '', 'Prix'],
        ['', 'Longueur', 'Largeur', 'Poids', 'HT'],
        ['A1', '10', '5', '2,5', '12,00'],
        ['B2', '20', '6', '3,5', '15,00'],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->createShop();
    }

    private function save(int $headerLines): SupplierModelDefinition
    {
        $data = self::acmeData();
        $data['name'] = 'Double header zz';
        $data['recognition'] = ['headers' => ['REF', 'Dimensions Longueur', 'Dimensions Largeur', 'Dimensions Poids', 'Prix HT']];
        $data['files'] = [['role' => 'price', 'pattern' => null, 'sheet' => null, 'layout' => 'wide', 'key' => 'REF', 'headerLines' => $headerLines]];
        $data['dictionaries']['families'] = ['5' => 'Casques zz > Jet zz', '6' => 'Gants zz > Été zz'];
        $data['categoryExclusions'] = [];
        $data['profile']['columns'] = ['REF' => ['field' => 'reference'], 'Prix HT' => ['field' => 'price'], 'Dimensions Largeur' => ['field' => 'category']];
        $data['profile']['rules'] = [['type' => 'map', 'column' => 'Dimensions Largeur', 'values' => $data['dictionaries']['families']]];

        return (new SupplierModelRepository())->save(SupplierModelDefinition::fromArray($data));
    }

    private function csv(): DepositInput
    {
        $path = $this->writeFile('tarif.csv', implode("\n", array_map(static fn (array $line): string => implode(';', $line), self::LINES))."\n");

        return new DepositInput($path, 'tarif.csv');
    }

    private function workbook(): DepositInput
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

        return new DepositInput($path, 'tarif.xlsx');
    }

    public function testADepositOnTwoHeaderLinesIsRecognisedByTheModelThatReadsTwoLines(): void
    {
        $this->save(2);
        $gateway = new ScriptedGateway([]);

        foreach ([$this->csv(), $this->workbook()] as $input) {
            $outcome = $this->analyzer($gateway)->analyse('Whatever', [$input], $this->locale());

            self::assertSame(OutcomeStatus::Recognized, $outcome->status, $input->name);
            self::assertSame('Double header zz', $outcome->model?->name);
        }

        self::assertSame([], $gateway->requests, 'a known supplier costs no request');
    }

    public function testTheSameDepositIsNotRecognisedByAModelThatReadsOneLine(): void
    {
        $this->save(1);
        $gateway = new ScriptedGateway([]);

        try {
            $this->analyzer($gateway)->analyse('Whatever', [$this->csv()], $this->locale());
        } catch (\LogicException) {
            // the gateway holds no answer: the point is the first request
        }

        self::assertSame(FileAnalyzer::USAGE, $gateway->requests[0]->usageId, 'the model of one line does not know this file: it is analysed as an unknown supplier');
    }
}
