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

namespace CatalogAssistant\Tests\Unit\FeatureReference;

use CatalogAssistant\FeatureReference\FeatureProfileBinder;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use PHPUnit\Framework\TestCase;

final class FeatureProfileBinderTest extends TestCase
{
    use FeatureFixtures;

    private const FR = 'fr_FR';

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function color(?string $separator = '|'): array
    {
        return ['Color' => ['keep' => true, 'featureId' => 7, 'names' => [self::FR => 'Couleur'], 'separator' => $separator, 'values' => ['Black' => [self::FR => 'Noir'], 'White' => [self::FR => 'Blanc'], 'Matte' => [self::FR => 'Mat'], 'Red' => [self::FR => 'Red']], 'templateIds' => [], 'origin' => 'ai']];
    }

    private function modelWith(array $profileChanges): SupplierModelDefinition
    {
        $model = self::model();

        return $model->withChanges(['profile' => array_replace($model->profile, $profileChanges)]);
    }

    public function testAKeptFeatureOfTheDepositIsMappedUnderItsNameInTheDefaultLanguageWithTheTableOfItsValues(): void
    {
        $bound = (new FeatureProfileBinder())->bind(self::model(), self::color(), ['Color'], ['Color' => ['Black| Matte', 'White|Red']], self::FR);

        self::assertSame(['field' => 'feature', 'name' => 'Couleur'], $bound['profile']['columns']['Color']);
        self::assertSame([['type' => 'map', 'column' => 'Color', 'values' => [
            'Black' => 'Noir', 'White' => 'Blanc', 'Matte' => 'Mat',
            'Black| Matte' => 'Noir|Mat',
            'White|Red' => 'Blanc|Red',
        ]]], $bound['profile']['rules'], 'an identity entry is left out, a cell that joins values is translated one by one');
    }

    public function testTheSeparatorOfTheSupplierIsTurnedIntoTheBarEvenWhenNothingIsTranslated(): void
    {
        $features = ['Tags' => ['keep' => true, 'featureId' => null, 'names' => [self::FR => 'Tags'], 'separator' => ';', 'values' => [], 'templateIds' => [], 'origin' => 'mapping']];

        $bound = (new FeatureProfileBinder())->bind(self::model(), $features, ['Tags'], ['Tags' => ['a;b']], self::FR);

        self::assertSame([['type' => 'map', 'column' => 'Tags', 'values' => ['a;b' => 'a|b']]], $bound['profile']['rules']);
    }

    public function testADroppedFeatureHasNoColumnAndAKeptFeatureAbsentFromTheDepositHasNone(): void
    {
        $model = $this->modelWith(['columns' => [
            'REF' => ['field' => 'reference'],
            'Pallet code' => ['field' => 'feature', 'name' => 'Pallet code'],
            'Material' => ['field' => 'feature', 'name' => 'Material'],
            'Undecided' => ['field' => 'feature', 'name' => 'Undecided'],
        ]]);
        $features = self::color() + ['Pallet code' => self::entry(false), 'Material' => self::entry(true, [self::FR => 'Matiere'])];

        $bound = (new FeatureProfileBinder())->bind($model, $features, ['Pallet code'], [], self::FR);

        self::assertSame(['REF', 'Undecided'], array_keys($bound['profile']['columns']));
        self::assertSame([], $bound['profile']['rules']);
    }

    public function testThePivotOfALongFileKeepsTheKeptNamesAndWhatTheProfileStillReads(): void
    {
        $model = $this->modelWith([
            'rules' => [['type' => 'filter', 'column' => 'Famille', 'notIn' => ['X'], 'reason' => 'No']],
            'grouping' => ['parentColumn' => 'Parent'],
        ]);
        $features = self::color() + ['Pallet code' => self::entry(false)];

        $bound = (new FeatureProfileBinder())->bind($model, $features, ['Color', 'Pallet code'], [], self::FR);

        $price = $bound['files'][0];
        $long = $bound['files'][1];
        self::assertArrayNotHasKey('keep', $price, 'a wide file has no pivot');
        self::assertSame(['Color', 'REF', 'Désignation', 'Famille', 'Prix achat HT', 'Parent'], $long['keep']);
        self::assertNotContains('Pallet code', $long['keep']);
    }

    public function testTheTableOfValuesIsRebuiltWithoutLosingTheOtherRulesOrTheCellsAlreadyKnown(): void
    {
        $model = $this->modelWith(['rules' => [
            ['type' => 'filter', 'column' => 'Famille', 'notIn' => ['X'], 'reason' => 'No'],
            ['type' => 'map', 'column' => 'Color', 'values' => ['Black' => 'stale', 'Black|White' => 'stale']],
            ['type' => 'map', 'column' => 'Famille', 'values' => ['A' => 'B']],
        ]]);

        $bound = (new FeatureProfileBinder())->bind($model, self::color(), ['Color'], ['Color' => ['Matte|Red']], self::FR);

        self::assertCount(3, $bound['profile']['rules']);
        self::assertSame('filter', $bound['profile']['rules'][0]['type']);
        self::assertSame(['A' => 'B'], $bound['profile']['rules'][1]['values']);
        $values = $bound['profile']['rules'][2]['values'];
        self::assertSame('Noir', $values['Black']);
        self::assertSame('Noir|Blanc', $values['Black|White'], 'the cell of an earlier deposit stays and follows the dictionary');
        self::assertSame('Mat|Red', $values['Matte|Red']);
    }

    public function testTheTableOfValuesOfAColumnIsBounded(): void
    {
        $values = [];

        for ($number = 0; $number < 2100; ++$number) {
            $values['Value '.$number] = [self::FR => 'Valeur '.$number];
        }

        $features = ['Many' => ['keep' => true, 'featureId' => null, 'names' => [self::FR => 'Many'], 'separator' => '|', 'values' => $values, 'templateIds' => [], 'origin' => 'ai']];

        $bound = (new FeatureProfileBinder())->bind(self::model(), $features, ['Many'], [], self::FR);

        self::assertCount(2000, $bound['profile']['rules'][0]['values']);
    }

    public function testTheBoundProfileIsAValidModel(): void
    {
        $model = self::model();
        $bound = (new FeatureProfileBinder())->bind($model, self::color(), ['Color'], [], self::FR);

        $changed = $model->withChanges(['profile' => $bound['profile'], 'files' => $bound['files']]);

        self::assertSame('Couleur', $changed->profile['columns']['Color']['name']);
    }
}
