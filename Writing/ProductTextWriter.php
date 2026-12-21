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

namespace CatalogAssistant\Writing;

use CatalogAssistant\Fingerprint\FingerprintOrigin;
use CatalogAssistant\Fingerprint\FingerprintRepository;
use CatalogAssistant\Listener\ManualEditGuard;
use Propel\Runtime\Propel;
use Thelia\Domain\Catalog\Product\DTO\ProductSeoDTO;
use Thelia\Domain\Catalog\Product\DTO\ProductUpdateDTO;
use Thelia\Domain\Catalog\Product\ProductFacade;
use Thelia\Model\Map\ProductTableMap;
use Thelia\Model\ProductI18nQuery;
use Thelia\Model\ProductQuery;

/**
 * Writes the texts of a sheet in one language through the product facade, and keeps the fingerprint of what it wrote,
 * marked as written by the assistant so that an import of the file leaves it alone. The texts, the search engine texts
 * and the fingerprints are saved together or not at all. A text edited by hand since the module wrote it is left
 * alone, as the import does. The visibility of the product never changes.
 */
final readonly class ProductTextWriter
{
    /** The product facade cannot save the title or the descriptions of a product that has no default category */
    public const NO_CATEGORY = 'no category';

    /** The search engine texts of a language are saved with the title of that language: there must be one */
    public const NO_TITLE = 'no title';

    public function __construct(
        private ProductFacade $products,
        private FingerprintRepository $fingerprints,
    ) {
    }

    /**
     * The texts a sheet holds in a language, by field; a missing text is absent, and so is one that holds nothing once
     * its HTML is gone (an empty paragraph), which the writer may fill.
     *
     * @return array<string, string>
     */
    public function current(int $productId, string $locale): array
    {
        $stored = ProductI18nQuery::create()->filterById($productId)->filterByLocale($locale)->findOne();

        if (null === $stored) {
            return [];
        }

        return array_filter([
            SheetTexts::TITLE => (string) $stored->getTitle(),
            SheetTexts::CHAPO => (string) $stored->getChapo(),
            SheetTexts::DESCRIPTION => (string) $stored->getDescription(),
            SheetTexts::META_TITLE => (string) $stored->getMetaTitle(),
            SheetTexts::META_DESCRIPTION => (string) $stored->getMetaDescription(),
        ], static fn (string $text): bool => !HtmlText::isBlank($text));
    }

    /**
     * The texts a sheet holds in a language that an import of the file wrote and nobody wrote since (title, short and
     * long descriptions), by field: the words of the merchant's own file, for a translation to keep its vocabulary.
     *
     * @return array<string, string>
     */
    public function importedTexts(int $productId, string $locale): array
    {
        $imported = [];

        foreach ($this->current($productId, $locale) as $field => $text) {
            if (\in_array($field, [SheetTexts::TITLE, SheetTexts::CHAPO, SheetTexts::DESCRIPTION], true) && FingerprintOrigin::Import === $this->fingerprints->originOf($productId, null, $field, null, $locale) && $this->untouched($productId, $locale, $field, $text)) {
                $imported[$field] = $text;
            }
        }

        return $imported;
    }

    /**
     * @param array<string, string> $texts       the new text of each field to write
     * @param array<string, string> $sourceTexts what the file says in this language, to tell a text of the file from a
     *                                           text typed by hand when the module never wrote the field
     * @param bool                  $translation a translation fills what is empty and what the module wrote: a text
     *                                           that an import wrote is never replaced, except the title below
     * @param bool                  $retitle     the module wrote the title of the default language: the title of the
     *                                           language, if an import wrote it and nobody changed it since, is replaced
     *                                           by the translation of that title, so that the two titles say the same
     */
    public function write(int $productId, string $locale, array $texts, array $sourceTexts = [], bool $translation = false, bool $retitle = false): TextWrite
    {
        $product = ProductQuery::create()->findPk($productId);

        if (null === $product) {
            return new TextWrite();
        }

        $stored = ProductI18nQuery::create()->filterById($productId)->filterByLocale($locale)->findOne();
        $current = $this->current($productId, $locale);
        $kept = [];
        $toWrite = [];
        $categorised = 0 !== $product->getDefaultCategoryId();

        foreach (SheetTexts::FIELDS as $field) {
            $text = $texts[$field] ?? '';

            if ('' === $text) {
                continue;
            }

            if (!$categorised && \in_array($field, [SheetTexts::TITLE, SheetTexts::CHAPO, SheetTexts::DESCRIPTION], true)) {
                $kept[$field] = self::NO_CATEGORY;

                continue;
            }

            if ($translation && isset($current[$field]) && FingerprintOrigin::Import === $this->fingerprints->originOf($productId, null, $field, null, $locale) && !($retitle && SheetTexts::TITLE === $field && $this->untouched($productId, $locale, $field, $current[$field]))) {
                continue;
            }

            if (!$this->mayOverwrite($productId, $locale, $field, $current[$field] ?? null, $sourceTexts[$field] ?? null)) {
                $kept[$field] = ManualEditGuard::REFUSAL;

                continue;
            }

            $toWrite[$field] = $text;
        }

        $hasTitle = '' !== ($toWrite[SheetTexts::TITLE] ?? $current[SheetTexts::TITLE] ?? '');

        foreach ([SheetTexts::META_TITLE, SheetTexts::META_DESCRIPTION] as $field) {
            if (!$hasTitle && isset($toWrite[$field])) {
                unset($toWrite[$field]);
                $kept[$field] = self::NO_TITLE;
            }
        }

        $changed = array_filter($toWrite, static fn (string $text, string $field): bool => ($current[$field] ?? null) !== $text, \ARRAY_FILTER_USE_BOTH);

        $connection = Propel::getWriteConnection(ProductTableMap::DATABASE_NAME);
        $connection->beginTransaction();

        try {
            if ([] !== array_intersect_key($changed, array_flip([SheetTexts::TITLE, SheetTexts::CHAPO, SheetTexts::DESCRIPTION]))) {
                $this->products->update($productId, new ProductUpdateDTO(
                    ref: $product->getRef(),
                    title: $toWrite[SheetTexts::TITLE] ?? ($current[SheetTexts::TITLE] ?? ''),
                    locale: $locale,
                    defaultCategoryId: $product->getDefaultCategoryId(),
                    visible: (bool) $product->getVisible(),
                    virtual: (bool) $product->getVirtual(),
                    chapo: $toWrite[SheetTexts::CHAPO] ?? ($current[SheetTexts::CHAPO] ?? $stored?->getChapo()),
                    description: $toWrite[SheetTexts::DESCRIPTION] ?? ($current[SheetTexts::DESCRIPTION] ?? $stored?->getDescription()),
                    postscriptum: $stored?->getPostscriptum(),
                    brandId: $product->getBrandId(),
                ));
            }

            if ([] !== array_intersect_key($changed, array_flip([SheetTexts::META_TITLE, SheetTexts::META_DESCRIPTION]))) {
                $this->products->updateSeo($productId, new ProductSeoDTO(
                    $locale,
                    $product->getRewrittenUrl($locale),
                    $toWrite[SheetTexts::META_TITLE] ?? ($current[SheetTexts::META_TITLE] ?? $stored?->getMetaTitle()),
                    $toWrite[SheetTexts::META_DESCRIPTION] ?? ($current[SheetTexts::META_DESCRIPTION] ?? $stored?->getMetaDescription()),
                    $stored?->getMetaKeywords(),
                ));
            }

            foreach ($toWrite as $field => $text) {
                $this->fingerprints->record($productId, null, $field, null, $locale, $text, FingerprintOrigin::Writing);
            }

            $connection->commit();
        } catch (\Throwable $exception) {
            $connection->rollBack();

            throw $exception;
        }

        return new TextWrite(array_keys($changed), $kept);
    }

    /**
     * True when the module wrote the text of a field and nobody changed it since.
     */
    public function isWrittenByTheModule(int $productId, string $locale, string $field): bool
    {
        $current = $this->current($productId, $locale)[$field] ?? null;

        return null !== $current
            && FingerprintOrigin::Writing === $this->fingerprints->originOf($productId, null, $field, null, $locale)
            && $this->untouched($productId, $locale, $field, $current);
    }

    private function untouched(int $productId, string $locale, string $field, string $current): bool
    {
        $fingerprint = $this->fingerprints->find($productId, null, $field, null, $locale);

        return null !== $fingerprint && hash_equals($fingerprint, $this->fingerprints->hashOf($current));
    }

    private function mayOverwrite(int $productId, string $locale, string $field, ?string $current, ?string $sourceText): bool
    {
        $fingerprint = $this->fingerprints->find($productId, null, $field, null, $locale);

        if (null !== $fingerprint) {
            return hash_equals($fingerprint, $this->fingerprints->hashOf($current));
        }

        return null === $current || '' === $current || $current === $sourceText;
    }
}
