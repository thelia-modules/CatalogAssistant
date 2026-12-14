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

namespace CatalogAssistant\Tests\Unit\Profile;

use CatalogAssistant\Profile\ProfileGenerator;
use CatalogAssistant\Supplier\InvalidSupplierModel;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Tests\Unit\Supplier\SupplierModelDefinitionTest;
use CsvImporter\Mapping\CatalogField;
use CsvImporter\Mapping\ImportMapping;
use CsvImporter\Mapping\MappingValidator;
use CsvImporter\Parsing\NumberParser;
use CsvImporter\Rule\RuleSetFactory;
use PHPUnit\Framework\TestCase;

final class ProfileGeneratorTest extends TestCase
{
    private const WORK_COLUMNS = ['REF', 'Désignation', 'Famille', 'Marque', 'Prix achat HT', 'Stock', 'Poids (g)', 'EAN', 'Taille', 'Couleur', 'Matière'];

    private function generator(): ProfileGenerator
    {
        return new ProfileGenerator(new MappingValidator(), new RuleSetFactory(new NumberParser()));
    }

    private function model(?callable $change = null): SupplierModelDefinition
    {
        $data = SupplierModelDefinitionTest::example();

        return SupplierModelDefinition::fromArray(null === $change ? $data : $change($data));
    }

    public function testTheProfileOfTheExampleIsTheOneItDeclaresAndCsvImporterReadsIt(): void
    {
        $json = $this->generator()->generate($this->model(), self::WORK_COLUMNS);

        self::assertEquals(SupplierModelDefinitionTest::example()['profile'], json_decode($json, true));

        $mapping = ImportMapping::fromJson($json);

        self::assertNull($mapping->sheet);
        self::assertSame('REF', $mapping->headerFor(CatalogField::Reference));
        self::assertSame('REF_PARENT', $mapping->grouping?->parentColumn);
        self::assertCount(7, $mapping->rules);
        self::assertSame('Prix achat HT', $mapping->headerFor(CatalogField::Price));
    }

    public function testTheProfileAlwaysReadsTheWorkFileAsAVersionTwoWithoutSheet(): void
    {
        $model = $this->model(static function (array $data): array {
            $data['profile'] = ['sheet' => 'Tarif', 'columns' => ['REF' => ['field' => 'reference']]];

            return $data;
        });

        $profile = json_decode($this->generator()->generate($model), true);

        self::assertSame(2, $profile['version']);
        self::assertNull($profile['sheet']);
        self::assertSame([], $profile['rules']);
        self::assertNull($profile['grouping']);
        self::assertNull($profile['defaultCombination']);
    }

    public function testAColumnThatTheWorkFileDoesNotHoldIsRefusedByName(): void
    {
        $this->expectException(InvalidSupplierModel::class);
        $this->expectExceptionMessageMatches('/"Matière"/');

        $this->generator()->generate($this->model(), array_diff(self::WORK_COLUMNS, ['Matière']));
    }

    public function testAColumnProducedByARuleNeedsNoColumnInTheWorkFile(): void
    {
        $json = $this->generator()->generate($this->model(), self::WORK_COLUMNS);

        self::assertArrayHasKey('REF_PARENT', json_decode($json, true)['columns']);
        self::assertNotContains('REF_PARENT', self::WORK_COLUMNS);
    }

    public function testAProfileCsvImporterWouldRefuseIsRefusedHere(): void
    {
        $model = $this->model(static function (array $data): array {
            $data['profile']['columns']['Libellé'] = ['field' => 'title', 'locale' => 'fr_FR'];

            return $data;
        });

        $this->expectException(InvalidSupplierModel::class);
        $this->expectExceptionMessageMatches('/mapped to several columns/');

        $this->generator()->generate($model);
    }

    public function testARuleThatDoesNotCompileIsRefusedWithItsIndex(): void
    {
        $model = $this->model(static function (array $data): array {
            $data['profile']['rules'][1]['pattern'] = '/(unclosed';

            return $data;
        });

        $this->expectException(InvalidSupplierModel::class);
        $this->expectExceptionMessageMatches('/Rule 2/');

        $this->generator()->generate($model);
    }

    public function testTheRulesAreTriedOnTheSampleAndAFailureNamesTheLine(): void
    {
        $sample = [
            ['REF' => 'A-S', 'Famille' => 'CASQUES JET', 'Désignation' => 'CASQUE', 'Prix achat HT' => '40,00', 'Poids (g)' => '500', 'Taille' => 'S'],
            ['REF' => 'B-M', 'Famille' => 'CASQUES JET', 'Désignation' => 'CASQUE', 'Prix achat HT' => 'not a price', 'Poids (g)' => '500', 'Taille' => 'M'],
        ];

        $this->expectException(InvalidSupplierModel::class);
        $this->expectExceptionMessageMatches('/Sample line 2/');

        $this->generator()->generate($this->model(), self::WORK_COLUMNS, $sample);
    }

    public function testASampleTheRulesReadIsAccepted(): void
    {
        $sample = [['REF' => 'A-S', 'Famille' => 'CASQUES JET', 'Désignation' => 'CASQUE', 'Prix achat HT' => '40,00', 'Poids (g)' => '500', 'Taille' => 'S']];

        self::assertJson($this->generator()->generate($this->model(), self::WORK_COLUMNS, $sample));
    }
}
