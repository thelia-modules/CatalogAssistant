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

namespace CatalogAssistant\Admin\Presenter;

use CatalogAssistant\Model\SheetStateQuery;
use CatalogAssistant\Sheet\Review\SheetReviewQuery;
use CatalogAssistant\Writing\ShopLanguages;
use Propel\Runtime\Propel;
use Thelia\Model\ProductQuery;

/**
 * The values a correction can take, for the forms of the review: brands and templates by title, categories by path. A title is in
 * the language asked for, else in the default language of the shop, else in any other language, else the identifier.
 */
final readonly class ReviewChoices
{
    public const MAXIMUM_CATEGORIES = 2000;

    public function __construct(
        private ShopLanguages $languages,
        private SheetReviewQuery $query,
        private int $maximumCategories = self::MAXIMUM_CATEGORIES,
    ) {
    }

    /**
     * @return list<array{id: int, title: string}>
     */
    public function brands(string $locale): array
    {
        return $this->titled('SELECT b.`id`, i.`locale`, i.`title` AS `title` FROM `brand` b INNER JOIN `brand_i18n` i ON i.`id` = b.`id` ORDER BY i.`locale`', $locale);
    }

    /**
     * @return list<array{id: int, title: string}>
     */
    public function templates(string $locale): array
    {
        return $this->titled('SELECT t.`id`, i.`locale`, i.`name` AS `title` FROM `template` t INNER JOIN `template_i18n` i ON i.`id` = t.`id` ORDER BY i.`locale`', $locale);
    }

    /**
     * Every category by its path ("Parent > Child"), so that two categories with the same title stay apart. Null when the
     * shop holds more categories than a list can offer: nothing is cut, the merchant types the identifier instead.
     *
     * @return list<array{id: int, title: string}>|null
     */
    public function categories(string $locale): ?array
    {
        $statement = Propel::getConnection()->query('SELECT `id` FROM `category` LIMIT '.($this->maximumCategories + 1));
        $ids = array_map('intval', $statement->fetchAll(\PDO::FETCH_COLUMN));

        if (\count($ids) > $this->maximumCategories) {
            return null;
        }

        $paths = $this->query->categoryPathsOf($ids, $locale);
        $choices = [];

        foreach ($ids as $id) {
            $path = $paths[$id] ?? '';
            $choices[] = ['id' => $id, 'title' => '' === trim($path) ? '#'.$id : $path];
        }

        usort($choices, static fn (array $left, array $right): int => [mb_strtolower($left['title']), $left['id']] <=> [mb_strtolower($right['title']), $right['id']]);

        return $choices;
    }

    public function productReference(int $productId): string
    {
        return (string) ProductQuery::create()->findPk($productId)?->getRef();
    }

    public function templateTitle(int $templateId, string $locale): ?string
    {
        foreach ($this->templates($locale) as $choice) {
            if ($choice['id'] === $templateId) {
                return $choice['title'];
            }
        }

        return null;
    }

    public function isSheetOfModel(int $productId, int $supplierModelId): bool
    {
        return SheetStateQuery::create()->filterByProductId($productId)->filterBySupplierModelId($supplierModelId)->exists();
    }

    /**
     * @return list<array{id: int, title: string}>
     */
    private function titled(string $sql, string $locale): array
    {
        $default = $this->languages->defaultLocale();
        $statement = Propel::getConnection()->prepare($sql);
        $statement->execute();
        $byId = [];

        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $byId[(int) $row['id']][(string) $row['locale']] = (string) $row['title'];
        }

        $choices = [];

        foreach ($byId as $id => $titles) {
            $title = '';

            foreach ([$titles[$locale] ?? '', $titles[$default] ?? '', ...array_values($titles)] as $candidate) {
                if ('' !== $candidate) {
                    $title = $candidate;

                    break;
                }
            }

            $choices[] = ['id' => $id, 'title' => '' === $title ? '#'.$id : $title];
        }

        usort($choices, static fn (array $left, array $right): int => [mb_strtolower($left['title']), $left['id']] <=> [mb_strtolower($right['title']), $right['id']]);

        return $choices;
    }
}
