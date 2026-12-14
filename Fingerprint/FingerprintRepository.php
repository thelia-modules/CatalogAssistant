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
 * The fingerprint of every value the module had written, by product, combination, field, name and language, and who
 * wrote it: an import of a file, or the assistant. What the file last said for the field is kept next to it, to tell a
 * file that changed from a file that did not.
 * A combination of 0, an empty name or an empty language stand for "none": the database then still guards uniqueness.
 */
final readonly class FingerprintRepository
{
    public function hashOf(?string $value): string
    {
        return hash('sha256', $value ?? '');
    }

    /**
     * An import records the value it wrote as what the file says; the assistant keeps what the file last said.
     */
    public function record(int $productId, ?int $productSaleElementsId, string $field, ?string $name, ?string $locale, ?string $value, FingerprintOrigin $origin = FingerprintOrigin::Import): void
    {
        $row = $this->query($productId, $productSaleElementsId, $field, $name, $locale)->findOne() ?? (new FingerprintRow())
            ->setProductId($productId)
            ->setProductSaleElementsId($productSaleElementsId ?? 0)
            ->setField($field)
            ->setName($name ?? '')
            ->setLocale($locale ?? '');

        $row->setFingerprint($this->hashOf($value))->setOrigin($origin->value)->setWrittenAt(new \DateTimeImmutable());

        if (FingerprintOrigin::Import === $origin) {
            $row->setSourceFingerprint($this->hashOf($value));
        }

        $row->save();
    }

    public function find(int $productId, ?int $productSaleElementsId, string $field, ?string $name, ?string $locale): ?string
    {
        return $this->query($productId, $productSaleElementsId, $field, $name, $locale)->findOne()?->getFingerprint();
    }

    public function originOf(int $productId, ?int $productSaleElementsId, string $field, ?string $name, ?string $locale): ?FingerprintOrigin
    {
        $origin = $this->query($productId, $productSaleElementsId, $field, $name, $locale)->findOne()?->getOrigin();

        return null === $origin ? null : FingerprintOrigin::tryFrom($origin);
    }

    public function sourceOf(int $productId, ?int $productSaleElementsId, string $field, ?string $name, ?string $locale): ?string
    {
        return $this->query($productId, $productSaleElementsId, $field, $name, $locale)->findOne()?->getSourceFingerprint();
    }

    /**
     * Keeps what the file now says for a field the assistant wrote, so that the same file is not taken for a change twice.
     */
    public function noteSource(int $productId, ?int $productSaleElementsId, string $field, ?string $name, ?string $locale, ?string $value): void
    {
        $this->query($productId, $productSaleElementsId, $field, $name, $locale)->findOne()?->setSourceFingerprint($this->hashOf($value))->save();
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
