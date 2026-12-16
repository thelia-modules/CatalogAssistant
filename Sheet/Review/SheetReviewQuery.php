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

namespace CatalogAssistant\Sheet\Review;

use CatalogAssistant\Ai\UntrustedText;
use CatalogAssistant\Sheet\SheetStatus;
use CatalogAssistant\Writing\ShopLanguages;
use Propel\Runtime\Propel;

/**
 * What the review screen reads: the tabs of a supplier model (one per product template) and one page of its sheets.
 * Everything a page shows is read by grouped queries, one per kind of data, whatever the number of sheets on the page:
 * a few thousand sheets are listed without a query per sheet.
 */
final readonly class SheetReviewQuery
{
    public const PAGE_SIZE = 50;
    public const EXCERPT_CHARACTERS = 280;

    private const CATEGORY_PATH_SEPARATOR = ' > ';

    /** A category tree is a few levels deep; the bound stops a loop in corrupted data */
    private const MAXIMUM_CATEGORY_DEPTH = 32;

    public function __construct(private ShopLanguages $languages)
    {
    }

    /**
     * The sheets still to be handled (imported, to review, validated) of a model, by product template: sorted by
     * title, the sheets without a template last.
     *
     * @param string|null $locale language of the titles; the default language of the shop when null
     *
     * @return list<TemplateTab>
     */
    public function templates(int $supplierModelId, ?string $locale = null): array
    {
        $locale ??= $this->languages->defaultLocale();
        $rows = $this->fetch(
            'SELECT COALESCE(p.`template_id`, 0) AS `template_id`, COUNT(*) AS `sheets`, SUM(CASE WHEN s.`state` = ? THEN 1 ELSE 0 END) AS `to_review`'
            .' FROM `catalog_assistant_sheet_state` s INNER JOIN `product` p ON p.`id` = s.`product_id`'
            .' WHERE s.`supplier_model_id` = ? AND s.`state` IN (?, ?, ?) GROUP BY COALESCE(p.`template_id`, 0)',
            [SheetStatus::ToReview->value, $supplierModelId, SheetStatus::Imported->value, SheetStatus::ToReview->value, SheetStatus::Validated->value],
        );

        $counts = [];

        foreach ($rows as $row) {
            $counts[(int) $row['template_id']] = [(int) $row['sheets'], (int) $row['to_review']];
        }

        $titles = [] === $counts ? [] : $this->templateTitles(array_keys($counts), $locale);
        $tabs = [];

        foreach ($counts as $templateId => [$count, $toReview]) {
            $tabs[] = new TemplateTab($templateId, 0 === $templateId ? '' : (self::firstFilled($titles[$templateId] ?? null) ?? (string) $templateId), $count, $toReview);
        }

        usort($tabs, static function (TemplateTab $left, TemplateTab $right): int {
            if (0 === $left->templateId || 0 === $right->templateId) {
                return (0 === $left->templateId) <=> (0 === $right->templateId);
            }

            return [mb_strtolower($left->title), $left->templateId] <=> [mb_strtolower($right->title), $right->templateId];
        });

        return $tabs;
    }

    public function page(SheetReviewFilter $filter, int $page, int $pageSize = self::PAGE_SIZE): SheetReviewPage
    {
        $pageSize = max(1, $pageSize);
        [$conditions, $values] = ReviewScope::conditions($filter);
        $from = ' FROM `catalog_assistant_sheet_state` s INNER JOIN `product` p ON p.`id` = s.`product_id`';

        $total = (int) $this->fetch('SELECT COUNT(*) AS `total`'.$from.' WHERE '.$conditions, $values)[0]['total'];
        $lastPage = max(1, (int) ceil($total / $pageSize));
        $page = min(max(1, $page), $lastPage);

        if (0 === $total) {
            return new SheetReviewPage([], 0, $page, $lastPage);
        }

        $default = $this->languages->defaultLocale();
        $locales = array_values(array_unique([$filter->locale, $default]));

        $sheets = $this->fetch(
            'SELECT s.`product_id`, s.`state`, s.`reasons`, p.`ref`, p.`visible`, p.`template_id`, p.`brand_id`, pc.`category_id`,'
            .' bi.`title` AS `brand_title`, bd.`title` AS `brand_default_title`,'
            .' (SELECT ba.`title` FROM `brand_i18n` ba WHERE ba.`id` = p.`brand_id` AND ba.`title` <> \'\' ORDER BY ba.`locale` LIMIT 1) AS `brand_any_title`'
            .$from
            .' LEFT JOIN `product_category` pc ON pc.`product_id` = p.`id` AND pc.`default_category` = 1'
            .' LEFT JOIN `brand_i18n` bi ON bi.`id` = p.`brand_id` AND bi.`locale` = ?'
            .' LEFT JOIN `brand_i18n` bd ON bd.`id` = p.`brand_id` AND bd.`locale` = ?'
            .' WHERE '.$conditions
            .\sprintf(' ORDER BY p.`ref`, s.`product_id` LIMIT %d OFFSET %d', $pageSize, ($page - 1) * $pageSize),
            [$filter->locale, $default, ...$values],
        );

        $unique = [];

        foreach ($sheets as $sheet) {
            $unique[(int) $sheet['product_id']] ??= $sheet;
        }

        $productIds = array_keys($unique);
        $texts = $this->texts($productIds, $filter->locale, $default);
        $features = $this->features($productIds, $locales, $filter->locale, $default);
        $writingReasons = $this->writingReasons($productIds);
        $variants = $this->variantCounts($productIds);
        $categoryIds = array_values(array_unique(array_map(static fn (array $sheet): int => (int) $sheet['category_id'], array_filter($unique, static fn (array $sheet): bool => null !== $sheet['category_id']))));
        $categories = [] === $categoryIds ? [] : $this->categoryPaths($categoryIds, $filter->locale, $default);

        $rows = [];

        foreach ($unique as $productId => $sheet) {
            $text = $texts[$productId] ?? ['title' => '', 'chapo' => '', 'description' => ''];
            $description = UntrustedText::plain('' !== $text['description'] ? $text['description'] : $text['chapo']);
            $categoryId = null === $sheet['category_id'] ? null : (int) $sheet['category_id'];
            $brandId = null === $sheet['brand_id'] || 0 === (int) $sheet['brand_id'] ? null : (int) $sheet['brand_id'];
            $reasons = null === $sheet['reasons'] ? [] : (array) json_decode((string) $sheet['reasons'], true, 8, \JSON_THROW_ON_ERROR);

            if (isset($writingReasons[$productId]) && !isset($reasons['writing'])) {
                $reasons['writing'] = $writingReasons[$productId];
            }

            $rows[] = new SheetReviewRow(
                $productId,
                (string) $sheet['ref'],
                $text['title'],
                self::excerpt($description),
                $description,
                $categoryId,
                null === $categoryId ? '' : ($categories[$categoryId] ?? ''),
                $brandId,
                (string) (self::firstFilled($sheet['brand_title'], $sheet['brand_default_title'], $sheet['brand_any_title']) ?? ''),
                (int) $sheet['template_id'],
                $features[$productId] ?? [],
                SheetStatus::from((string) $sheet['state']),
                array_map('strval', $reasons),
                1 === (int) $sheet['visible'],
                $variants[$productId] ?? 0,
            );
        }

        return new SheetReviewPage($rows, $total, $page, $lastPage);
    }

    /**
     * The path of each category, from the top of the tree: "Parent > Child", in the language asked for (the default
     * language of the shop for a title that has none in it).
     *
     * @param list<int> $categoryIds
     *
     * @return array<int, string> by category id
     */
    public function categoryPathsOf(array $categoryIds, string $locale): array
    {
        if ([] === $categoryIds) {
            return [];
        }

        $default = $this->languages->defaultLocale();

        return $this->categoryPaths($categoryIds, $locale, $default);
    }

    /**
     * @param list<int> $templateIds
     *
     * @return array<int, string>
     */
    private function templateTitles(array $templateIds, string $locale): array
    {
        $default = $this->languages->defaultLocale();
        $titles = [];

        foreach ($this->fetch(
            'SELECT `id`, `locale`, `name` FROM `template_i18n` WHERE `id` IN ('.ReviewScope::placeholders($templateIds).') ORDER BY `locale`',
            $templateIds,
        ) as $row) {
            $titles[(int) $row['id']][(string) $row['locale']] = (string) $row['name'];
        }

        return array_map(static fn (array $byLocale): string => self::firstFilled($byLocale[$locale] ?? null, $byLocale[$default] ?? null, ...array_values($byLocale)) ?? '', $titles);
    }

    /**
     * @param list<int> $productIds
     *
     * @return array<int, array{title: string, chapo: string, description: string}>
     */
    private function texts(array $productIds, string $locale, string $default): array
    {
        $byLocale = [];

        foreach ($this->fetch(
            'SELECT `id`, `locale`, `title`, `chapo`, `description` FROM `product_i18n` WHERE `locale` IN (?, ?) AND `id` IN ('.ReviewScope::placeholders($productIds).')',
            [$locale, $default, ...$productIds],
        ) as $row) {
            $byLocale[(int) $row['id']][(string) $row['locale']] = $row;
        }

        $texts = [];

        foreach ($byLocale as $productId => $rows) {
            foreach (['title', 'chapo', 'description'] as $field) {
                $texts[$productId][$field] = (string) (self::firstFilled($rows[$locale][$field] ?? null, $rows[$default][$field] ?? null) ?? '');
            }
        }

        return $texts;
    }

    /**
     * @param list<int>    $productIds
     * @param list<string> $locales
     *
     * @return array<int, list<array{featureId: int, title: string, value: string, multiple: bool}>>
     */
    private function features(array $productIds, array $locales, string $locale, string $default): array
    {
        $held = [];

        foreach ($this->fetch(
            'SELECT fp.`id`, fp.`product_id`, fp.`feature_id`, fp.`free_text_value`, fi.`locale` AS `feature_locale`, fi.`title` AS `feature_title`,'
            .' ai.`locale` AS `value_locale`, ai.`title` AS `value_title`'
            .' FROM `feature_product` fp'
            .' LEFT JOIN `feature_i18n` fi ON fi.`id` = fp.`feature_id` AND fi.`locale` IN ('.ReviewScope::placeholders($locales).')'
            .' LEFT JOIN `feature_av_i18n` ai ON ai.`id` = fp.`feature_av_id` AND ai.`locale` IN ('.ReviewScope::placeholders($locales).')'
            .' WHERE fp.`product_id` IN ('.ReviewScope::placeholders($productIds).') ORDER BY fp.`product_id`, fp.`position`, fp.`id`',
            [...$locales, ...$locales, ...$productIds],
        ) as $row) {
            $entry = &$held[(int) $row['product_id']][(int) $row['feature_id']][(int) $row['id']];
            $entry['titles'][(string) $row['feature_locale']] = $row['feature_title'];
            $entry['values'][(string) $row['value_locale']] = $row['value_title'];
            $entry['free'] = $row['free_text_value'];
            unset($entry);
        }

        $features = [];

        foreach ($held as $productId => $byFeature) {
            foreach ($byFeature as $featureId => $values) {
                $title = '';
                $shown = [];

                foreach ($values as $value) {
                    $title = (string) (self::firstFilled($value['titles'][$locale] ?? null, $value['titles'][$default] ?? null) ?? $title);
                    $text = self::firstFilled($value['values'][$locale] ?? null, $value['values'][$default] ?? null, $value['free']);

                    null === $text || $shown[] = $text;
                }

                $features[$productId][] = ['featureId' => $featureId, 'title' => $title, 'value' => implode(', ', $shown), 'multiple' => \count($values) > 1];
            }
        }

        return $features;
    }

    /**
     * The reason of the last writing item of each product, if that item has one.
     *
     * @param list<int> $productIds
     *
     * @return array<int, string>
     */
    private function writingReasons(array $productIds): array
    {
        $placeholders = ReviewScope::placeholders($productIds);
        $reasons = [];

        foreach ($this->fetch(
            'SELECT `product_id`, `reason` FROM `catalog_assistant_writing_item` WHERE `reason` IS NOT NULL AND `id` IN'
            .' (SELECT MAX(`id`) FROM `catalog_assistant_writing_item` WHERE `product_id` IN ('.$placeholders.') GROUP BY `product_id`)',
            $productIds,
        ) as $row) {
            $reasons[(int) $row['product_id']] = (string) $row['reason'];
        }

        return $reasons;
    }

    /**
     * @param list<int> $productIds
     *
     * @return array<int, int>
     */
    private function variantCounts(array $productIds): array
    {
        $counts = [];

        foreach ($this->fetch(
            'SELECT `product_id`, COUNT(*) AS `variants` FROM `product_sale_elements` WHERE `product_id` IN ('.ReviewScope::placeholders($productIds).') GROUP BY `product_id`',
            $productIds,
        ) as $row) {
            $counts[(int) $row['product_id']] = (int) $row['variants'];
        }

        return $counts;
    }

    /**
     * The path of each category, from the top of the tree: "Parent > Child". One recursive query reads the ancestors of
     * all the categories of the page.
     *
     * @param list<int> $categoryIds
     *
     * @return array<int, string>
     */
    private function categoryPaths(array $categoryIds, string $locale, string $default): array
    {
        $chains = [];

        foreach ($this->fetch(
            'WITH RECURSIVE `chain` (`leaf`, `id`, `parent`, `depth`) AS ('
            .' SELECT c.`id`, c.`id`, c.`parent`, 0 FROM `category` c WHERE c.`id` IN ('.ReviewScope::placeholders($categoryIds).')'
            .' UNION ALL'
            .' SELECT `chain`.`leaf`, c.`id`, c.`parent`, `chain`.`depth` + 1 FROM `category` c INNER JOIN `chain` ON c.`id` = `chain`.`parent` WHERE `chain`.`depth` < '.self::MAXIMUM_CATEGORY_DEPTH
            .') SELECT `chain`.`leaf`, `chain`.`id`, `chain`.`depth`, ci.`locale`, ci.`title`'
            .' FROM `chain` LEFT JOIN `category_i18n` ci ON ci.`id` = `chain`.`id` ORDER BY ci.`locale`',
            $categoryIds,
        ) as $row) {
            $link = &$chains[(int) $row['leaf']][(int) $row['depth']];
            $link['id'] = (int) $row['id'];
            $link['titles'][(string) $row['locale']] = $row['title'];
            unset($link);
        }

        $paths = [];

        foreach ($chains as $leaf => $links) {
            krsort($links);
            $paths[$leaf] = implode(self::CATEGORY_PATH_SEPARATOR, array_map(
                static fn (array $link): string => (string) (self::firstFilled($link['titles'][$locale] ?? null, $link['titles'][$default] ?? null, ...array_values($link['titles'] ?? [])) ?? '#'.$link['id']),
                $links,
            ));
        }

        return $paths;
    }

    private static function excerpt(string $description): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $description));

        return mb_strlen($text) <= self::EXCERPT_CHARACTERS ? $text : rtrim(mb_substr($text, 0, self::EXCERPT_CHARACTERS - 1)).'…';
    }

    private static function firstFilled(mixed ...$candidates): ?string
    {
        foreach ($candidates as $candidate) {
            if (null !== $candidate && '' !== $candidate) {
                return (string) $candidate;
            }
        }

        return null;
    }

    /**
     * @param list<int|string> $values
     *
     * @return list<array<string, mixed>>
     */
    private function fetch(string $sql, array $values): array
    {
        $statement = Propel::getConnection()->prepare($sql);
        $statement->execute($values);

        return $statement->fetchAll(\PDO::FETCH_ASSOC);
    }
}
