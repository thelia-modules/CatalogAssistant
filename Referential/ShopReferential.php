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

namespace CatalogAssistant\Referential;

use Propel\Runtime\ActiveQuery\ModelCriteria;
use Thelia\Model\AttributeAvI18nQuery;
use Thelia\Model\AttributeAvQuery;
use Thelia\Model\AttributeI18nQuery;
use Thelia\Model\AttributeQuery;
use Thelia\Model\BrandI18nQuery;
use Thelia\Model\BrandQuery;
use Thelia\Model\CategoryI18nQuery;
use Thelia\Model\CategoryQuery;
use Thelia\Model\FeatureAvI18nQuery;
use Thelia\Model\FeatureAvQuery;
use Thelia\Model\FeatureI18nQuery;
use Thelia\Model\FeatureQuery;
use Thelia\Model\FeatureTemplateQuery;
use Thelia\Model\Lang;
use Thelia\Model\TemplateI18nQuery;
use Thelia\Model\TemplateQuery;

/**
 * Reads what the shop holds today, to match a supplier file against it. One query per table, never one per row.
 */
final readonly class ShopReferential
{
    private const CATEGORY_PATH_SEPARATOR = ' > ';
    private const MAXIMUM_CATEGORY_DEPTH = 50;

    public function snapshot(string $locale): ShopSnapshot
    {
        $fallback = Lang::getDefaultLanguage()->getLocale();

        return new ShopSnapshot(
            $this->categories($locale, $fallback),
            $this->attributes($locale, $fallback),
            $this->features($locale, $fallback),
            $this->brands($locale, $fallback),
            $this->templates($locale, $fallback),
        );
    }

    /**
     * The categories alone, for a screen that lets the merchant choose some: one query for the titles, one for the rows.
     *
     * @return list<array{id: int, path: string, parentId: int, visible: bool}>
     */
    public function categoryTree(string $locale): array
    {
        return $this->categories($locale, Lang::getDefaultLanguage()->getLocale());
    }

    /**
     * @return list<array{id: int, path: string, parentId: int, visible: bool}>
     */
    private function categories(string $locale, string $fallback): array
    {
        $titles = $this->titles(CategoryI18nQuery::create(), 'Title', $locale, $fallback);
        $rows = CategoryQuery::create()->select(['Id', 'Parent', 'Visible'])->find()->toArray();

        $parents = [];

        foreach ($rows as $row) {
            $parents[(int) $row['Id']] = (int) $row['Parent'];
        }

        $categories = [];

        foreach ($rows as $row) {
            $id = (int) $row['Id'];
            $names = [];
            $current = $id;

            for ($depth = 0; 0 !== $current && isset($parents[$current]) && $depth < self::MAXIMUM_CATEGORY_DEPTH; ++$depth) {
                array_unshift($names, $titles[$current] ?? '');
                $current = $parents[$current];
            }

            $categories[] = ['id' => $id, 'path' => implode(self::CATEGORY_PATH_SEPARATOR, $names), 'parentId' => (int) $row['Parent'], 'visible' => (bool) $row['Visible']];
        }

        usort($categories, static fn (array $left, array $right): int => [$left['path'], $left['id']] <=> [$right['path'], $right['id']]);

        return $categories;
    }

    /**
     * @return list<array{id: int, title: string, values: list<array{id: int, title: string}>}>
     */
    private function attributes(string $locale, string $fallback): array
    {
        $values = $this->valuesByOwner(AttributeAvQuery::create()->select(['Id', 'AttributeId'])->find()->toArray(), 'AttributeId', $this->titles(AttributeAvI18nQuery::create(), 'Title', $locale, $fallback));
        $titles = $this->titles(AttributeI18nQuery::create(), 'Title', $locale, $fallback);
        $attributes = [];

        foreach (AttributeQuery::create()->select(['Id'])->find()->toArray() as $id) {
            $attributes[] = ['id' => (int) $id, 'title' => $titles[(int) $id] ?? '', 'values' => $values[(int) $id] ?? []];
        }

        return $this->sortedByTitle($attributes);
    }

    /**
     * @return list<array{id: int, title: string, values: list<array{id: int, title: string}>, templateIds: list<int>}>
     */
    private function features(string $locale, string $fallback): array
    {
        $values = $this->valuesByOwner(FeatureAvQuery::create()->select(['Id', 'FeatureId'])->find()->toArray(), 'FeatureId', $this->titles(FeatureAvI18nQuery::create(), 'Title', $locale, $fallback));
        $titles = $this->titles(FeatureI18nQuery::create(), 'Title', $locale, $fallback);
        $templates = [];

        foreach (FeatureTemplateQuery::create()->select(['FeatureId', 'TemplateId'])->orderByTemplateId()->find()->toArray() as $link) {
            $templates[(int) $link['FeatureId']][] = (int) $link['TemplateId'];
        }

        $features = [];

        foreach (FeatureQuery::create()->select(['Id'])->find()->toArray() as $id) {
            $features[] = ['id' => (int) $id, 'title' => $titles[(int) $id] ?? '', 'values' => $values[(int) $id] ?? [], 'templateIds' => $templates[(int) $id] ?? []];
        }

        return $this->sortedByTitle($features);
    }

    /**
     * @return list<array{id: int, title: string}>
     */
    private function brands(string $locale, string $fallback): array
    {
        $titles = $this->titles(BrandI18nQuery::create(), 'Title', $locale, $fallback);
        $brands = [];

        foreach (BrandQuery::create()->select(['Id'])->find()->toArray() as $id) {
            $brands[] = ['id' => (int) $id, 'title' => $titles[(int) $id] ?? ''];
        }

        return $this->sortedByTitle($brands);
    }

    /**
     * @return list<array{id: int, name: string}>
     */
    private function templates(string $locale, string $fallback): array
    {
        $names = $this->titles(TemplateI18nQuery::create(), 'Name', $locale, $fallback);
        $templates = [];

        foreach (TemplateQuery::create()->select(['Id'])->find()->toArray() as $id) {
            $templates[] = ['id' => (int) $id, 'name' => $names[(int) $id] ?? ''];
        }

        usort($templates, static fn (array $left, array $right): int => [$left['name'], $left['id']] <=> [$right['name'], $right['id']]);

        return $templates;
    }

    /**
     * The text of each row in the locale, in the default language of the shop when the locale has none.
     *
     * @return array<int, string>
     */
    private function titles(ModelCriteria $query, string $column, string $locale, string $fallback): array
    {
        $found = [];

        foreach ($query->filterByLocale([$locale, $fallback])->select(['Id', 'Locale', $column])->find()->toArray() as $row) {
            $text = trim((string) $row[$column]);

            if ('' !== $text) {
                $found[(int) $row['Id']][(string) $row['Locale']] = $text;
            }
        }

        $titles = [];

        foreach ($found as $id => $byLocale) {
            $titles[$id] = $byLocale[$locale] ?? $byLocale[$fallback];
        }

        return $titles;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param array<int, string>         $titles
     *
     * @return array<int, list<array{id: int, title: string}>>
     */
    private function valuesByOwner(array $rows, string $ownerColumn, array $titles): array
    {
        $values = [];

        foreach ($rows as $row) {
            $id = (int) $row['Id'];
            $values[(int) $row[$ownerColumn]][] = ['id' => $id, 'title' => $titles[$id] ?? ''];
        }

        foreach ($values as &$owned) {
            usort($owned, static fn (array $left, array $right): int => [$left['title'], $left['id']] <=> [$right['title'], $right['id']]);
        }

        return $values;
    }

    /**
     * @template T of array{id: int, title: string}
     *
     * @param list<T> $items
     *
     * @return list<T>
     */
    private function sortedByTitle(array $items): array
    {
        usort($items, static fn (array $left, array $right): int => [$left['title'], $left['id']] <=> [$right['title'], $right['id']]);

        return $items;
    }
}
