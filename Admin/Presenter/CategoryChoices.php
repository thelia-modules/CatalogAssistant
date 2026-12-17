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

use CatalogAssistant\Referential\ShopReferential;
use CsvImporter\Mapping\CategoryPath;
use Thelia\Model\Lang;

/**
 * The categories of the shop a merchant can keep out of the analysis, offered as a tree, and what a form sent back
 * checked. An exclusion is the name of a category: it keeps out every category of that name, and everything below.
 * Categories that share a name are one choice, offered once with the paths it covers.
 */
final readonly class CategoryChoices
{
    public const MAXIMUM_EXCLUSIONS = 100;

    public function __construct(private ShopReferential $shop)
    {
    }

    /**
     * Every name of the shop's categories in the order of the first path that carries it, then the names already
     * excluded that no category of the shop carries (a category renamed or removed since): they stay offered, so that
     * saving the form does not drop them. A name that several categories carry is offered once, with all their paths.
     *
     * @param list<string> $excluded
     *
     * @return list<array{name: string, path: string, paths: list<string>, depth: int, selected: bool, known: bool}>
     */
    public function offer(array $excluded): array
    {
        $checked = array_flip(array_map(self::key(...), $excluded));
        $choices = [];
        $at = [];

        foreach ($this->shop->categoryTree(Lang::getDefaultLanguage()->getLocale()) as $category) {
            $levels = CategoryPath::split($category['path']);

            if ([] === $levels) {
                continue;
            }

            $name = $levels[array_key_last($levels)];
            $key = self::key($name);

            if (isset($at[$key])) {
                $choices[$at[$key]]['paths'][] = $category['path'];

                continue;
            }

            $at[$key] = \count($choices);
            $choices[] = ['name' => $name, 'path' => $category['path'], 'paths' => [$category['path']], 'depth' => \count($levels) - 1, 'selected' => isset($checked[$key]), 'known' => true];
        }

        foreach ($excluded as $name) {
            if (!isset($at[self::key($name)])) {
                $at[self::key($name)] = \count($choices);
                $choices[] = ['name' => $name, 'path' => $name, 'paths' => [$name], 'depth' => 0, 'selected' => true, 'known' => false];
            }
        }

        return $choices;
    }

    /**
     * The names a form sent back, as the shop writes them: only a category of the shop, or a name the model already
     * holds, is taken; the others are dropped, and a name sent twice counts once.
     *
     * @param list<string> $held names already excluded, which stay valid whatever the shop holds
     *
     * @return list<string>
     *
     * @throws TooManyExclusions when more than MAXIMUM_EXCLUSIONS names are checked
     */
    public function chosen(mixed $posted, array $held = []): array
    {
        if (!\is_array($posted)) {
            return [];
        }

        $known = [];

        foreach ($this->offer($held) as $choice) {
            $known[self::key($choice['name'])] ??= $choice['name'];
        }

        $names = [];

        foreach ($posted as $name) {
            $key = \is_string($name) ? self::key($name) : '';

            if ('' !== $key && isset($known[$key])) {
                $names[$key] = $known[$key];
            }
        }

        if (\count($names) > self::MAXIMUM_EXCLUSIONS) {
            throw new TooManyExclusions(self::MAXIMUM_EXCLUSIONS);
        }

        return array_values($names);
    }

    private static function key(string $name): string
    {
        return mb_strtolower(trim($name));
    }
}
