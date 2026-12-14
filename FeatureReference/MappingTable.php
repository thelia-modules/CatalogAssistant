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

namespace CatalogAssistant\FeatureReference;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * What the merchant decided about the names of some supplier features: the name in the default language of the
 * shop, and the name in the other languages the table has a column for.
 */
#[Exclude]
final readonly class MappingTable
{
    /**
     * @param array<string, array<string, string>> $rows lower-case supplier name => locale => name, the default locale always there
     */
    public function __construct(private array $rows, private string $defaultLocale)
    {
    }

    public function has(string $supplierName): bool
    {
        return isset($this->rows[self::key($supplierName)]);
    }

    /**
     * @param list<string> $locales the languages wanted; the others of the table are left out
     *
     * @return array<string, string>|null locale => name
     */
    public function namesOf(string $supplierName, array $locales): ?array
    {
        $names = $this->rows[self::key($supplierName)] ?? null;

        return null === $names ? null : array_intersect_key($names, array_flip($locales));
    }

    public function defaultLocale(): string
    {
        return $this->defaultLocale;
    }

    public function count(): int
    {
        return \count($this->rows);
    }

    public static function key(string $supplierName): string
    {
        return mb_strtolower(trim($supplierName));
    }
}
