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

namespace CatalogAssistant\Fingerprint;

use CatalogAssistant\Model\Fingerprint as FingerprintRow;
use CatalogAssistant\Model\FingerprintQuery;

/**
 * The fingerprint of every value the module had written, by product, combination, field, name and language.
 * A combination of 0, an empty name or an empty language stand for "none": the database then still guards uniqueness.
 */
final readonly class FingerprintRepository
{
    public function hashOf(?string $value): string
    {
        return hash('sha256', $value ?? '');
    }

    public function record(int $productId, ?int $productSaleElementsId, string $field, ?string $name, ?string $locale, ?string $value): void
    {
        $row = $this->query($productId, $productSaleElementsId, $field, $name, $locale)->findOne() ?? (new FingerprintRow())
            ->setProductId($productId)
            ->setProductSaleElementsId($productSaleElementsId ?? 0)
            ->setField($field)
            ->setName($name ?? '')
            ->setLocale($locale ?? '');

        $row->setFingerprint($this->hashOf($value))->setWrittenAt(new \DateTimeImmutable())->save();
    }

    public function find(int $productId, ?int $productSaleElementsId, string $field, ?string $name, ?string $locale): ?string
    {
        return $this->query($productId, $productSaleElementsId, $field, $name, $locale)->findOne()?->getFingerprint();
    }

    private function query(int $productId, ?int $productSaleElementsId, string $field, ?string $name, ?string $locale): FingerprintQuery
    {
        return FingerprintQuery::create()
            ->filterByProductId($productId)
            ->filterByProductSaleElementsId($productSaleElementsId ?? 0)
            ->filterByField($field)
            ->filterByName($name ?? '')
            ->filterByLocale($locale ?? '');
    }
}
