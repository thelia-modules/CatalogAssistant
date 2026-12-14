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

namespace CatalogAssistant\Tests\Unit\Supplier;

use CatalogAssistant\Recognition\HeaderNormalizer;
use CatalogAssistant\Supplier\FileLayout;
use CatalogAssistant\Supplier\InvalidSupplierModel;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Supplier\WritingMode;
use CatalogAssistant\Supplier\WritingSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SupplierModelDefinitionTest extends TestCase
{
    public static function example(): array
    {
        return json_decode((string) file_get_contents(__DIR__.'/../../../Resources/example/supplier-model.json'), true, 32, \JSON_THROW_ON_ERROR);
    }

    public function testTheExampleModelIsReadAndWrittenBackAsItIs(): void
    {
        $model = SupplierModelDefinition::fromArray(self::example());

        self::assertSame('Acme Distribution', $model->name);
        self::assertSame('REF', $model->joinKey);
        self::assertSame([FileLayout::Wide, FileLayout::Long], array_map(static fn ($file): FileLayout => $file->layout, $model->files));
        self::assertSame(['acme_tarif_*.xlsx', 'acme_caracteristiques_*.csv'], $model->filePatterns());
        self::assertEquals(self::example(), $model->toArray());
    }

    public function testTheRecognitionHeadersOfTheExampleAreTheNormalisedHeadersOfItsPriceFile(): void
    {
        $priceFileHeaders = ['Référence', 'Désignation', 'Famille', 'Marque', 'Prix achat HT', 'Stock', 'Poids (g)', 'EAN', 'Taille'];

        self::assertSame((new HeaderNormalizer())->normalizeAll($priceFileHeaders), self::example()['recognition']['headers']);
    }

    public function testHeadersWrittenByHandAreNormalisedWhenTheModelIsRead(): void
    {
        $data = self::example();
        $data['recognition']['headers'] = ['Référence', 'Prix achat HT'];

        self::assertSame(['reference', 'prix_achat_ht'], SupplierModelDefinition::fromArray($data)->headers);
    }

    public function testAModelWrittenBeforeTheExtendedKeysIsReadWithTheirDefaults(): void
    {
        $data = self::example();

        foreach (['certaintyThreshold', 'defaultCategory', 'categoryExclusions', 'writing'] as $key) {
            unset($data[$key]);
        }

        unset($data['dictionaries']['references'], $data['dictionaries']['features']);

        $model = SupplierModelDefinition::fromArray($data);

        self::assertSame(0.8, $model->certaintyThreshold);
        self::assertNull($model->defaultCategory);
        self::assertSame([], $model->categoryExclusions);
        self::assertEquals(new WritingSettings(WritingMode::Rewrite, []), $model->writing);
        self::assertSame([], $model->dictionaries['references']);
        self::assertSame([], $model->dictionaries['features']);
        self::assertSame(0.8, $model->toArray()['certaintyThreshold']);
        self::assertSame(['mode' => 'rewrite', 'examples' => []], $model->toArray()['writing']);
    }

    public function testTheExtendedKeysOfTheExampleAreRead(): void
    {
        $model = SupplierModelDefinition::fromArray(self::example());

        self::assertSame(0.8, $model->certaintyThreshold);
        self::assertSame('Équipement', $model->defaultCategory);
        self::assertSame(['Promotions', 'Nouveautés', 'Marques'], $model->categoryExclusions);
        self::assertSame(WritingMode::Rewrite, $model->writing->mode);
        self::assertCount(2, $model->writing->examples);
        self::assertSame('Casques > Modulables', $model->dictionaries['references']['CA-200']);
        self::assertTrue($model->dictionaries['features']['Color']['keep']);
        self::assertSame(['fr_FR' => 'Noir', 'de_DE' => 'Schwarz'], $model->dictionaries['features']['Color']['values']['Black']);
        self::assertSame('ai', $model->dictionaries['features']['Width Imperial']['origin']);
    }

    public function testAFeatureEntryIsCompletedWithItsDefaults(): void
    {
        $data = self::example();
        $data['dictionaries']['features'] = ['Size' => ['keep' => true]];

        self::assertSame(
            ['keep' => true, 'featureId' => null, 'names' => [], 'separator' => null, 'values' => [], 'templateIds' => [], 'origin' => 'ai'],
            SupplierModelDefinition::fromArray($data)->dictionaries['features']['Size'],
        );
    }

    public function testWithChangesReplacesTheKeysGivenAndKeepsTheIdentityOfTheModel(): void
    {
        $model = SupplierModelDefinition::fromArray(self::example(), 7, 9);

        $changed = $model->withChanges(['certaintyThreshold' => 0.5, 'defaultCategory' => null, 'writing' => ['mode' => 'verbatim', 'examples' => []]]);

        self::assertSame(7, $changed->id);
        self::assertSame(9, $changed->profileId);
        self::assertSame(0.5, $changed->certaintyThreshold);
        self::assertNull($changed->defaultCategory);
        self::assertSame(WritingMode::Verbatim, $changed->writing->mode);
        self::assertSame($model->name, $changed->name);
        self::assertSame($model->dictionaries, $changed->dictionaries);
        self::assertSame(0.8, $model->certaintyThreshold, 'The model it was called on does not change');
    }

    public function testWithChangesReplacesADictionaryAsAWhole(): void
    {
        $model = SupplierModelDefinition::fromArray(self::example());
        $dictionaries = $model->dictionaries;
        $dictionaries['features']['Color']['featureId'] = 12;

        self::assertSame(12, $model->withChanges(['dictionaries' => $dictionaries])->dictionaries['features']['Color']['featureId']);
    }

    public function testWithChangesRefusesAnInvalidChange(): void
    {
        $this->expectException(InvalidSupplierModel::class);

        SupplierModelDefinition::fromArray(self::example())->withChanges(['certaintyThreshold' => 2]);
    }

    public function testWithProfileIdKeepsTheExtendedKeys(): void
    {
        $model = SupplierModelDefinition::fromArray(self::example())->withProfileId(4);

        self::assertSame(4, $model->profileId);
        self::assertSame('Équipement', $model->defaultCategory);
        self::assertCount(2, $model->writing->examples);
        self::assertEquals(self::example(), $model->toArray());
    }

    public function testTheThresholdOfOneIsAccepted(): void
    {
        self::assertSame(1.0, SupplierModelDefinition::fromArray(['certaintyThreshold' => 1] + self::example())->certaintyThreshold);
    }

    #[DataProvider('brokenModels')]
    public function testABrokenModelIsRefusedWithAReadableReason(callable $break, string $reason): void
    {
        $data = self::example();
        $data = $break($data);

        $this->expectException(InvalidSupplierModel::class);
        $this->expectExceptionMessageMatches($reason);

        SupplierModelDefinition::fromArray($data);
    }

    public static function brokenModels(): iterable
    {
        yield 'no name' => [static fn (array $data): array => ['name' => ''] + $data, '/name/'];
        yield 'no file' => [static function (array $data): array {
            $data['files'] = [];

            return $data;
        }, '/at least one file/'];
        yield 'unknown layout' => [static function (array $data): array {
            $data['files'][0]['layout'] = 'tall';

            return $data;
        }, '/"wide" or "long"/'];
        yield 'long file without value column' => [static function (array $data): array {
            unset($data['files'][1]['valueColumn']);

            return $data;
        }, '/valueColumn/'];
        yield 'no join key' => [static function (array $data): array {
            $data['joinKey'] = ' ';

            return $data;
        }, '/join key/'];
        yield 'no profile columns' => [static function (array $data): array {
            unset($data['profile']['columns']);

            return $data;
        }, '/columns/'];
        yield 'dictionary of numbers' => [static function (array $data): array {
            $data['dictionaries']['families'] = ['A' => 3];

            return $data;
        }, '/dictionaries/'];
        yield 'two characters decimal separator' => [static function (array $data): array {
            $data['decimalSeparator'] = ',,';

            return $data;
        }, '/dot or a comma/'];
        yield 'a space as decimal separator' => [static function (array $data): array {
            $data['decimalSeparator'] = ' ';

            return $data;
        }, '/dot or a comma/'];
        yield 'an apostrophe as decimal separator' => [static function (array $data): array {
            $data['decimalSeparator'] = '\'';

            return $data;
        }, '/dot or a comma/'];
        foreach ([0, 0.0, -0.1, 1.01, 2, 'high', true] as $threshold) {
            yield 'threshold '.var_export($threshold, true) => [static function (array $data) use ($threshold): array {
                $data['certaintyThreshold'] = $threshold;

                return $data;
            }, '/certainty threshold/'];
        }

        yield 'unknown writing mode' => [static function (array $data): array {
            $data['writing']['mode'] = 'shout';

            return $data;
        }, '/"rewrite", "translate" or "verbatim"/'];
        yield 'four writing examples' => [static function (array $data): array {
            $data['writing']['examples'] = ['<p>a</p>', '<p>b</p>', '<p>c</p>', '<p>d</p>'];

            return $data;
        }, '/at most 3 examples/'];
        yield 'empty writing example' => [static function (array $data): array {
            $data['writing']['examples'] = [' '];

            return $data;
        }, '/example/'];
        yield 'writing is not an object' => [static function (array $data): array {
            $data['writing'] = 'rewrite';

            return $data;
        }, '/"writing"/'];
        yield 'exclusions are not texts' => [static function (array $data): array {
            $data['categoryExclusions'] = ['Sale', 3];

            return $data;
        }, '/category exclusions/'];
        yield 'blank default category' => [static function (array $data): array {
            $data['defaultCategory'] = ' ';

            return $data;
        }, '/default category/'];
        yield 'features is a list of texts' => [static function (array $data): array {
            $data['dictionaries']['features'] = ['Color'];

            return $data;
        }, '/feature "0"/'];
        yield 'feature without a boolean keep' => [static function (array $data): array {
            $data['dictionaries']['features']['Color']['keep'] = 'yes';

            return $data;
        }, '/feature "Color".*"keep"/'];
        yield 'feature with a bad id' => [static function (array $data): array {
            $data['dictionaries']['features']['Color']['featureId'] = 'abc';

            return $data;
        }, '/feature "Color".*"featureId"/'];
        yield 'feature names that are not texts' => [static function (array $data): array {
            $data['dictionaries']['features']['Color']['names'] = ['fr_FR' => 3];

            return $data;
        }, '/feature "Color".*"names"/'];
        yield 'feature values that are not translations' => [static function (array $data): array {
            $data['dictionaries']['features']['Color']['values'] = ['Black' => 'Noir'];

            return $data;
        }, '/feature "Color".*"values"/'];
        yield 'feature with bad template ids' => [static function (array $data): array {
            $data['dictionaries']['features']['Color']['templateIds'] = ['a'];

            return $data;
        }, '/feature "Color".*"templateIds"/'];
        yield 'feature with an unknown origin' => [static function (array $data): array {
            $data['dictionaries']['features']['Color']['origin'] = 'guess';

            return $data;
        }, '/feature "Color".*"origin"/'];
        yield 'feature with an empty separator' => [static function (array $data): array {
            $data['dictionaries']['features']['Color']['separator'] = '';

            return $data;
        }, '/feature "Color".*"separator"/'];
        yield 'references of numbers' => [static function (array $data): array {
            $data['dictionaries']['references'] = ['CA-200' => 3];

            return $data;
        }, '/dictionaries/'];
    }
}
