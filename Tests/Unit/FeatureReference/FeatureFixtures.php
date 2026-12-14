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

use CatalogAssistant\FeatureReference\SourceFeature;
use CatalogAssistant\Referential\ShopSnapshot;
use CatalogAssistant\Supplier\SupplierModelDefinition;

trait FeatureFixtures
{
    /**
     * @param array<string, array<string, mixed>> $features the dictionary of features
     */
    private static function model(array $features = []): SupplierModelDefinition
    {
        return SupplierModelDefinition::fromArray([
            'name' => 'Feature supplier',
            'version' => 1,
            'recognition' => ['headers' => []],
            'joinKey' => 'REF',
            'decimalSeparator' => ',',
            'files' => [
                ['role' => 'price', 'pattern' => 'tarif_*.csv', 'sheet' => null, 'layout' => 'wide', 'key' => 'Référence'],
                ['role' => 'features', 'pattern' => 'carac_*.csv', 'sheet' => null, 'layout' => 'long', 'key' => 'Référence', 'nameColumn' => 'Caractéristique', 'valueColumn' => 'Valeur', 'keep' => null],
            ],
            'dictionaries' => ['families' => [], 'attributeValues' => [], 'units' => [], 'references' => [], 'features' => $features],
            'instruction' => '',
            'profile' => [
                'version' => 2,
                'columns' => [
                    'REF' => ['field' => 'reference'],
                    'Désignation' => ['field' => 'title'],
                    'Famille' => ['field' => 'category'],
                    'Prix achat HT' => ['field' => 'price'],
                ],
                'rules' => [],
            ],
        ]);
    }

    /**
     * @return array{keep: bool, featureId: ?int, names: array<string, string>, separator: ?string, values: array<string, array<string, string>>, templateIds: list<int>, origin: string}
     */
    private static function entry(bool $keep = true, array $names = [], array $values = [], ?int $featureId = null, string $origin = 'ai', array $templateIds = []): array
    {
        return ['keep' => $keep, 'featureId' => $featureId, 'names' => $names, 'separator' => $keep ? '|' : null, 'values' => $values, 'templateIds' => $templateIds, 'origin' => $origin];
    }

    /**
     * @param list<string>|array<string, int> $values       values in order of frequency, or value => articles
     * @param list<string>                    $combinations
     */
    private static function source(string $name, int $articles, array $values, array $combinations = []): SourceFeature
    {
        $counted = [];

        foreach ($values as $key => $value) {
            \is_int($value) ? $counted[(string) $key] = $value : $counted[$value] = 1;
        }

        return new SourceFeature($name, $articles, $counted, $combinations);
    }

    /**
     * @param list<array{id: int, title: string, values?: list<string>, templateIds?: list<int>}> $features
     */
    private static function shop(array $features = [], array $templates = []): ShopSnapshot
    {
        $id = 1000;

        return new ShopSnapshot([], [], array_map(static fn (array $feature): array => [
            'id' => $feature['id'],
            'title' => $feature['title'],
            'values' => array_map(static fn (string $title): array => ['id' => ++$id, 'title' => $title], $feature['values'] ?? []),
            'templateIds' => $feature['templateIds'] ?? [],
        ], $features), [], $templates);
    }

    /**
     * @param list<array{index: int, keep?: bool, matched?: int, names?: array<string, string>, templates?: list<int>, certainty?: float|int, reason?: string}> $answers
     *
     * @return array<string, mixed>
     */
    private static function decision(array $answers): array
    {
        return ['features' => array_map(static fn (array $answer): array => [
            'index' => $answer['index'],
            'keep' => $answer['keep'] ?? true,
            'matchedFeatureId' => $answer['matched'] ?? 0,
            'names' => self::translations($answer['names'] ?? []),
            'templateIds' => $answer['templates'] ?? [],
            'certainty' => $answer['certainty'] ?? 0.9,
            'reason' => $answer['reason'] ?? 'Useful to a shopper.',
        ], $answers)];
    }

    /**
     * @param list<array{index: int, names?: array<string, string>, values?: array<int, array<string, string>>}> $answers
     *
     * @return array<string, mixed>
     */
    private static function translation(array $answers): array
    {
        return ['features' => array_map(static fn (array $answer): array => [
            'index' => $answer['index'],
            'names' => self::translations($answer['names'] ?? []),
            'values' => array_map(static fn (int $valueIndex, array $texts): array => ['index' => $valueIndex, 'translations' => self::translations($texts)], array_keys($answer['values'] ?? []), $answer['values'] ?? []),
        ], $answers)];
    }

    /**
     * @param array<string, string> $texts
     *
     * @return list<array{locale: string, text: string}>
     */
    private static function translations(array $texts): array
    {
        $list = [];

        foreach ($texts as $locale => $text) {
            $list[] = ['locale' => $locale, 'text' => $text];
        }

        return $list;
    }
}
