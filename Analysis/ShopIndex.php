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

namespace CatalogAssistant\Analysis;

use CatalogAssistant\Referential\ShopSnapshot;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * The shop as the analysis looks things up in it: a category by its path, an attribute by its name, the values it
 * holds. The categories the merchant excluded are not there: they are never proposed.
 */
#[Exclude]
final readonly class ShopIndex
{
    /** @var array<string, string> key of a path => path, excluded categories left out */
    private array $categories;

    /** @var array<string, array{title: string, values: list<string>}> */
    private array $attributes;

    /**
     * @param list<string> $exclusions
     */
    public function __construct(public ShopSnapshot $snapshot, public array $exclusions = [])
    {
        $categories = [];

        foreach ($snapshot->categories as $category) {
            if (!CategoryPaths::isExcluded($category['path'], $exclusions)) {
                $categories[CategoryPaths::key($category['path'])] = $category['path'];
            }
        }

        $attributes = [];

        foreach ($snapshot->attributes as $attribute) {
            $attributes[mb_strtolower(trim($attribute['title']))] = [
                'title' => $attribute['title'],
                'values' => array_map(static fn (array $value): string => $value['title'], $attribute['values']),
            ];
        }

        $this->categories = $categories;
        $this->attributes = $attributes;
    }

    /**
     * The path as the shop writes it, when the shop has this category and the merchant did not exclude it.
     */
    public function category(string $path): ?string
    {
        return $this->categories[CategoryPaths::key($path)] ?? null;
    }

    /**
     * True when the shop holds this category, excluded or not.
     */
    public function holds(string $path): bool
    {
        $key = CategoryPaths::key($path);

        foreach ($this->snapshot->categories as $category) {
            if (CategoryPaths::key($category['path']) === $key) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{title: string, values: list<string>}|null
     */
    public function attribute(string $name): ?array
    {
        return $this->attributes[mb_strtolower(trim($name))] ?? null;
    }

    /**
     * The shop as text for the AI, bounded; the excluded categories are not in it.
     */
    public function render(): string
    {
        $lines = ['Categories of the shop (full path):'];

        foreach (\array_slice(array_values($this->categories), 0, AnalysisBounds::REFERENTIAL_CATEGORIES) as $path) {
            $lines[] = '- '.$path;
        }

        $lines[] = 'Attributes of the shop (name: values):';

        foreach (\array_slice(array_values($this->attributes), 0, AnalysisBounds::REFERENTIAL_ATTRIBUTES) as $attribute) {
            $lines[] = \sprintf('- %s: %s', $attribute['title'], implode(' | ', \array_slice($attribute['values'], 0, AnalysisBounds::REFERENTIAL_ATTRIBUTE_VALUES)));
        }

        $lines[] = 'Features of the shop:';

        foreach (\array_slice($this->snapshot->features, 0, AnalysisBounds::REFERENTIAL_FEATURES) as $feature) {
            $lines[] = '- '.$feature['title'];
        }

        $lines[] = 'Brands of the shop:';

        foreach (\array_slice($this->snapshot->brands, 0, AnalysisBounds::REFERENTIAL_BRANDS) as $brand) {
            $lines[] = '- '.$brand['title'];
        }

        return implode("\n", $lines);
    }
}
