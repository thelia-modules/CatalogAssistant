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

namespace CatalogAssistant\Absence;

use CatalogAssistant\Sheet\Review\ReviewScope;
use CatalogAssistant\Sheet\SheetStatus;
use CatalogAssistant\Writing\ShopLanguages;
use Propel\Runtime\Propel;

/**
 * What the screen of the withdrawn products of a supplier model reads.
 */
final readonly class WithdrawnProducts
{
    public const PAGE_SIZE = 50;

    private const FROM = ' FROM `catalog_assistant_sheet_state` s INNER JOIN `product` p ON p.`id` = s.`product_id`';
    private const WITHDRAWN = ' WHERE s.`created_by_model_id` = ? AND s.`state` = ? AND p.`visible` = 0';

    public function __construct(private ShopLanguages $languages)
    {
    }

    /**
     * @return array{rows: list<array{productId: int, reference: string, title: string, withdrawnAt: ?\DateTimeImmutable}>, total: int, page: int, lastPage: int}
     */
    public function page(int $supplierModelId, int $page): array
    {
        $values = [$supplierModelId, SheetStatus::Withdrawn->value];
        $total = (int) $this->fetch('SELECT COUNT(*) AS `total`'.self::FROM.self::WITHDRAWN, $values)[0]['total'];
        $lastPage = max(1, (int) ceil($total / self::PAGE_SIZE));
        $page = min(max(1, $page), $lastPage);
        $found = $this->fetch(
            'SELECT p.`id`, p.`ref`, s.`withdrawn_at`'.self::FROM.self::WITHDRAWN
            .\sprintf(' ORDER BY s.`withdrawn_at` DESC, p.`ref` LIMIT %d OFFSET %d', self::PAGE_SIZE, ($page - 1) * self::PAGE_SIZE),
            $values,
        );
        $titles = $this->titles(array_map(static fn (array $row): int => (int) $row['id'], $found));

        return [
            'rows' => array_map(static fn (array $row): array => [
                'productId' => (int) $row['id'],
                'reference' => (string) $row['ref'],
                'title' => $titles[(int) $row['id']] ?? '',
                'withdrawnAt' => null === $row['withdrawn_at'] ? null : new \DateTimeImmutable((string) $row['withdrawn_at']),
            ], $found),
            'total' => $total,
            'page' => $page,
            'lastPage' => $lastPage,
        ];
    }

    public function count(int $supplierModelId): int
    {
        return (int) $this->fetch('SELECT COUNT(*) AS `total`'.self::FROM.self::WITHDRAWN, [$supplierModelId, SheetStatus::Withdrawn->value])[0]['total'];
    }

    /**
     * @param list<int> $productIds
     *
     * @return array<int, string> in the default language of the shop
     */
    private function titles(array $productIds): array
    {
        if ([] === $productIds) {
            return [];
        }

        $titles = [];

        foreach ($this->fetch('SELECT `id`, `title` FROM `product_i18n` WHERE `locale` = ? AND `id` IN ('.ReviewScope::placeholders($productIds).')', [$this->languages->defaultLocale(), ...$productIds]) as $row) {
            $titles[(int) $row['id']] = (string) $row['title'];
        }

        return $titles;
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
