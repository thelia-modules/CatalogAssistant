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

namespace CatalogAssistant\Tests\Integration\FeatureReference;

use CatalogAssistant\FeatureReference\FeatureInventoryReader;
use CatalogAssistant\FeatureReference\Limits;
use CatalogAssistant\Merge\ReaderFactoryWorkSourceOpener;
use CatalogAssistant\Merge\WorkTable;
use CatalogAssistant\Model\WorkRowQuery;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Tests\TemporaryDirectory;
use CatalogAssistant\Tests\Unit\FeatureReference\FeatureFixtures;
use CsvImporter\Reader\ReaderFactory;
use Thelia\Test\IntegrationTestCase;

final class FeatureInventoryReaderTest extends IntegrationTestCase
{
    use FeatureFixtures;
    use TemporaryDirectory;

    private function reader(): FeatureInventoryReader
    {
        return new FeatureInventoryReader(new ReaderFactoryWorkSourceOpener(new ReaderFactory()), new WorkTable());
    }

    private function modelWithFeatureColumns(array $features = []): SupplierModelDefinition
    {
        $model = self::model($features);

        return $model->withChanges(['profile' => array_replace($model->profile, ['columns' => $model->profile['columns'] + [
            'Finish' => ['field' => 'feature', 'name' => 'Finish'],
            'EAN' => ['field' => 'ean'],
        ]])]);
    }

    /**
     * @param list<array{0: string, 1: string, 2: string}> $rows article, name, value
     */
    private function longFile(string $name, array $rows): string
    {
        return $this->writeFile($name, "Référence;Caractéristique;Valeur\n".implode("\n", array_map(static fn (array $row): string => implode(';', $row), $rows))."\n");
    }

    public function testTheFeaturesOfALongFileAreCountedByArticleWithTheirDistinctValuesAndTheCellsThatJoinSeveral(): void
    {
        $rows = [];

        for ($number = 1; $number <= 120; ++$number) {
            $rows[] = [\sprintf('REF%03d', $number), 'Color', $number <= 80 ? 'Black' : ($number <= 110 ? 'White' : 'Black| Matte')];
        }

        $rows[] = ['REF200', 'Color', 'Black'];
        $rows[] = ['REF200', 'Color', 'Matte'];
        $rows[] = ['REF200', 'Color', 'Black'];
        $rows[] = ['REF001', 'Material', 'Leather'];
        $rows[] = ['REF002', 'Material', ' '];
        $rows[] = ['', 'Material', 'Ignored, no article'];
        $rows[] = ['REF003', 'EAN', '3000000000001'];

        $inventory = $this->reader()->read($this->modelWithFeatureColumns(), [$this->longFile('carac_a.csv', $rows)]);

        self::assertSame(['Color', 'Material'], array_keys($inventory->features), 'a name the profile reads as another field is not a feature');
        $color = $inventory->features['Color'];
        self::assertSame(121, $color->articles, '120 lines and an article that has two rows');
        self::assertSame(['Black' => 91, 'White' => 30, 'Matte' => 11], $color->values, 'split on the bar, trimmed, counted by cell');
        self::assertSame(['Black| Matte', 'Black|Matte'], $color->combinations);
        self::assertFalse($color->isFreeForm());
        self::assertSame(1, $inventory->features['Material']->articles);
        self::assertSame(['Color', 'Material'], array_map(static fn ($feature): string => $feature->name, $inventory->byFrequency()));
    }

    public function testTheFeatureColumnsOfAWideFileAreReadAsAStream(): void
    {
        $path = $this->writeFile('tarif_a.csv', "Référence;Désignation;Finish;Poids\nA1;One;Glossy;10\nA2;Two;Matte| Glossy;20\nA3;Three;;30\nA4;Four;Glossy;40\n");

        $inventory = $this->reader()->read($this->modelWithFeatureColumns(), [$path]);

        self::assertSame(['Finish'], array_keys($inventory->features), 'only the columns the profile reads as features');
        self::assertSame(3, $inventory->features['Finish']->articles);
        self::assertSame(['Glossy' => 3, 'Matte' => 1], $inventory->features['Finish']->values);
        self::assertSame(['Matte| Glossy'], $inventory->features['Finish']->combinations);
    }

    public function testAWideFileOnTwoHeaderLinesIsReadUnderTheComposedNames(): void
    {
        $data = self::model()->toArray();
        $data['files'] = [['role' => 'price', 'pattern' => 'tarif_*.csv', 'sheet' => null, 'layout' => 'wide', 'key' => 'REF', 'headerLines' => 2]];
        $data['profile']['columns'] += ['Finish Color' => ['field' => 'feature', 'name' => 'Color']];
        $path = $this->writeFile('tarif_a.csv', "REF;Finish;\n;Color;Grip\nA1;Glossy;x\nA2;Matte;y\nA3;Glossy;z\n");

        $inventory = $this->reader()->read(SupplierModelDefinition::fromArray($data), [$path]);

        self::assertSame(['Finish Color'], array_keys($inventory->features));
        self::assertSame(['Glossy' => 2, 'Matte' => 1], $inventory->features['Finish Color']->values);
        self::assertSame(3, $inventory->features['Finish Color']->articles);
    }

    public function testAColumnAlreadyDecidedInTheDictionaryIsAFeatureEvenWhenTheProfileDoesNotReadIt(): void
    {
        $path = $this->writeFile('tarif_a.csv', "Référence;Désignation;Finish;Poids\nA1;One;Glossy;10\n");

        $inventory = $this->reader()->read(self::model(['Finish' => self::entry(false)]), [$path]);

        self::assertSame(['Finish'], array_keys($inventory->features), 'a dropped feature leaves the profile and stays known');
        self::assertSame([], array_keys($this->reader()->read(self::model(), [$path])->features));
    }

    public function testTheSeparatorOfTheSupplierSplitsTheValuesOfAKnownFeature(): void
    {
        $entry = self::entry(true, ['fr_FR' => 'Tags']);
        $entry['separator'] = ',';
        $file = $this->longFile('carac_a.csv', [['A1', 'Tags', '"a, b"'], ['A2', 'Tags', 'b|c']]);

        $inventory = $this->reader()->read(self::model(['Tags' => $entry]), [$file]);

        self::assertSame(['b' => 2, 'a' => 1, 'c' => 1], $inventory->features['Tags']->values);
    }

    public function testAFeatureWithMoreCellsThanTheBoundIsCountedAndMarkedAsFreeText(): void
    {
        $rows = [];

        for ($number = 1; $number <= Limits::TRACKED_CELLS_PER_FEATURE + 100; ++$number) {
            $rows[] = [\sprintf('R%05d', $number), 'Serial', 'S'.$number];
        }

        $inventory = $this->reader()->read(self::model(), [$this->longFile('carac_a.csv', $rows)]);

        $serial = $inventory->features['Serial'];
        self::assertSame(Limits::TRACKED_CELLS_PER_FEATURE + 100, $serial->articles, 'every article is counted');
        self::assertCount(Limits::TRACKED_CELLS_PER_FEATURE, $serial->values, 'the cells followed are bounded');
        self::assertTrue($serial->truncated);
        self::assertTrue($serial->isFreeForm());
    }

    public function testTheWorkTableIsLeftAsItWasFound(): void
    {
        $before = WorkRowQuery::create()->count();

        $this->reader()->read(self::model(), [$this->longFile('carac_a.csv', [['A1', 'Color', 'Black']])]);

        self::assertSame($before, WorkRowQuery::create()->count());
    }

    public function testAFileThatDoesNotMatchAnyPatternIsLeftOut(): void
    {
        $inventory = $this->reader()->read(self::model(), [$this->longFile('other.csv', [['A1', 'Color', 'Black']])]);

        self::assertSame([], $inventory->features);
    }

    public function testALongFileWithoutItsNameColumnIsRefused(): void
    {
        $this->expectException(\CatalogAssistant\Supplier\InvalidSupplierModel::class);

        $this->reader()->read(self::model(), [$this->writeFile('carac_a.csv', "Référence;Valeur\nA1;Black\n")]);
    }

    public function testAFileOfADepositIsMatchedByTheNameItIsKnownByAndNotByItsStoredPath(): void
    {
        $price = $this->writeFile('3b1e5f.csv', "Référence;Désignation;Famille;Prix achat HT\nA1;Helmet;Helmets;40,00\n");
        $features = $this->longFile('a07d92.csv', [['A1', 'Color', 'Black'], ['A2', 'Color', 'White']]);
        $names = [$price => 'tarif_may.csv', $features => 'carac_may.csv'];

        $inventory = $this->reader()->read(self::model(), [$price, $features], $names);

        self::assertSame(['Color'], array_keys($inventory->features));
        self::assertSame(2, $inventory->features['Color']->articles);
        self::assertSame([], $this->reader()->read(self::model(), [$price, $features])->features, 'without the names the stored paths match no pattern');
    }

    public function testTheErrorOfAFileOfADepositNamesTheFileTheMerchantDropped(): void
    {
        $features = $this->writeFile('a07d92.csv', "Référence;Valeur\nA1;Black\n");

        try {
            $this->reader()->read(self::model(), [$features], [$features => 'carac_may.csv']);
            self::fail('A long file without its name column must be refused');
        } catch (\CatalogAssistant\Supplier\InvalidSupplierModel $refused) {
            self::assertStringContainsString('carac_may.csv', $refused->getMessage());
            self::assertStringNotContainsString('a07d92', $refused->getMessage());
        }
    }
}
