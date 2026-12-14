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
    }
}
