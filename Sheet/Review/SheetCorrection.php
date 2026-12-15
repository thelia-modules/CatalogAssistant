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

use CatalogAssistant\Model\SheetStateQuery;
use CatalogAssistant\Sheet\SheetStateRepository;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CatalogAssistant\Writing\ShopLanguages;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Propel;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Event\Feature\FeatureAvCreateEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Domain\Catalog\Product\DTO\ProductFeatureDTO;
use Thelia\Domain\Catalog\Product\DTO\ProductUpdateDTO;
use Thelia\Domain\Catalog\Product\ProductFacade;
use Thelia\Model\AttributeTemplateQuery;
use Thelia\Model\BrandQuery;
use Thelia\Model\CategoryQuery;
use Thelia\Model\FeatureAvI18nQuery;
use Thelia\Model\FeatureAvQuery;
use Thelia\Model\FeatureI18nQuery;
use Thelia\Model\FeatureProductQuery;
use Thelia\Model\FeatureQuery;
use Thelia\Model\FeatureTemplateQuery;
use Thelia\Model\Map\ProductTableMap;
use Thelia\Model\Product;
use Thelia\Model\ProductI18nQuery;
use Thelia\Model\ProductQuery;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Model\TemplateQuery;

/**
 * Corrections a merchant makes on a sheet while reviewing it: category, brand, template, value of a feature. Each one
 * goes through the services and events of the core, never straight to the tables: the import then sees the value in the
 * database differ from the one it wrote (see the guard of manual edits) and leaves it alone. The reason that flagged
 * the corrected field is removed from the sheet; its state does not change.
 *
 * A product the module does not handle (no supplier model on its sheet), or that belongs to another model than the one
 * given, is refused with an \InvalidArgumentException.
 */
final readonly class SheetCorrection
{
    private const FILE_COPY_SUFFIX = ' (as in the file)';

    public function __construct(
        private ProductFacade $products,
        private SheetStateRepository $sheets,
        private SupplierModelRepository $models,
        private ShopLanguages $languages,
        private EventDispatcherInterface $dispatcher,
    ) {
    }

    public function category(int $productId, int $categoryId, ?int $supplierModelId = null): void
    {
        $product = $this->owned($productId, $supplierModelId);

        if ($categoryId <= 0 || null === CategoryQuery::create()->findPk($categoryId)) {
            throw new \InvalidArgumentException(\sprintf('The category %d does not exist', $categoryId));
        }

        $this->updateProduct($product, $categoryId, $product->getBrandId());
        $this->dropReasons($productId, 'category');
    }

    public function brand(int $productId, ?int $brandId, ?int $supplierModelId = null): void
    {
        $product = $this->owned($productId, $supplierModelId);

        if (null !== $brandId && null === BrandQuery::create()->findPk($brandId)) {
            throw new \InvalidArgumentException(\sprintf('The brand %d does not exist', $brandId));
        }

        $this->updateProduct($product, $product->getDefaultCategoryId(), $brandId);
        $this->dropReasons($productId, 'brand');
    }

    /**
     * The core removes from the product what the new template does not hold: the values of the features that are not
     * in it, and the combinations that use an attribute that is not in it (the only combination of a product is kept,
     * without its attribute values). templateImpact() tells how many, to warn before this runs. A null template takes the product out of any template.
     */
    public function template(int $productId, ?int $templateId, ?int $supplierModelId = null): void
    {
        $this->owned($productId, $supplierModelId);

        if (null !== $templateId && 0 !== $templateId && null === TemplateQuery::create()->findPk($templateId)) {
            throw new \InvalidArgumentException(\sprintf('The template %d does not exist', $templateId));
        }

        $this->products->setTemplate($productId, $templateId);
        $this->dropReasons($productId, 'template');
    }

    /**
     * What changing the template of a product removes, as the core does it: the values of the features the new template
     * does not hold, and the combinations that use an attribute it does not hold. The core deletes such a combination,
     * except when it is the only one of the product: it is then kept, without its attribute values. A template that does
     * not exist is refused like template() does.
     *
     * @return array{featureValues: int, variants: int}
     */
    public function templateImpact(int $productId, ?int $templateId): array
    {
        $product = ProductQuery::create()->findPk($productId);

        if (null === $product) {
            throw new \InvalidArgumentException(\sprintf('The product %d does not exist', $productId));
        }

        $currentId = $product->getTemplateId();
        $nextId = null === $templateId || $templateId <= 0 ? null : $templateId;

        if (null !== $nextId && null === TemplateQuery::create()->findPk($nextId)) {
            throw new \InvalidArgumentException(\sprintf('The template %d does not exist', $nextId));
        }

        $lostFeatures = array_diff($this->featuresOf($currentId), $this->featuresOf($nextId));
        $lostAttributes = array_diff($this->attributesOf($currentId), $this->attributesOf($nextId));

        return [
            'featureValues' => [] === $lostFeatures ? 0 : FeatureProductQuery::create()->filterByProductId($productId)->filterByFeatureId($lostFeatures, Criteria::IN)->count(),
            'variants' => [] === $lostAttributes ? 0 : ProductSaleElementsQuery::create()
                ->filterByProductId($productId)
                ->useAttributeCombinationQuery()->filterByAttributeId($lostAttributes, Criteria::IN)->endUse()
                ->distinct()
                ->count(),
        ];
    }

    /**
     * Sets the value of a feature of the product, in a language. The title is looked for among the values of the feature
     * (without regard to case); a title that is not there becomes a new value of the feature. An empty value removes the
     * feature from the product. A correction replaces what the product had, so a feature the product holds several values
     * of is refused (SeveralValuesException): the merchant corrects it in the product sheet.
     */
    public function featureValue(int $productId, int $featureId, string $value, string $locale, ?int $supplierModelId = null): void
    {
        $this->owned($productId, $supplierModelId);

        if (null === FeatureQuery::create()->findPk($featureId)) {
            throw new \InvalidArgumentException(\sprintf('The feature %d does not exist', $featureId));
        }

        if (FeatureProductQuery::create()->filterByProductId($productId)->filterByFeatureId($featureId)->count() > 1) {
            throw SeveralValuesException::of($productId, $featureId);
        }

        $value = trim($value);
        $connection = Propel::getWriteConnection(ProductTableMap::DATABASE_NAME);
        $connection->beginTransaction();

        try {
            $this->products->deleteFeatureValue($productId, $featureId);

            if ('' !== $value) {
                $this->products->setFeatureValue($productId, new ProductFeatureDTO($featureId, $this->valueOf($featureId, $value, $locale), false, $locale));
            }

            $connection->commit();
        } catch (\Throwable $exception) {
            $connection->rollBack();

            throw $exception;
        }

        $this->dropReasons($productId, 'feature', $featureId);
    }

    private function owned(int $productId, ?int $supplierModelId): Product
    {
        $state = SheetStateQuery::create()->findOneByProductId($productId);
        $product = ProductQuery::create()->findPk($productId);

        if (null === $product || null === $state || null === $state->getSupplierModelId() || (null !== $supplierModelId && $state->getSupplierModelId() !== $supplierModelId)) {
            throw new \InvalidArgumentException(\sprintf('The product %d is not a sheet of this supplier model', $productId));
        }

        return $product;
    }

    /**
     * The product facade saves the texts of one language along with the category and the brand: the stored ones of that
     * language are given back, so that nothing is erased. The visibility is the product's own.
     */
    private function updateProduct(Product $product, int $categoryId, ?int $brandId): void
    {
        $default = $this->languages->defaultLocale();
        $stored = ProductI18nQuery::create()->filterById($product->getId())->filterByLocale($default)->findOne()
            ?? ProductI18nQuery::create()->filterById($product->getId())->orderByLocale()->findOne();

        $this->products->update($product->getId(), new ProductUpdateDTO(
            ref: $product->getRef(),
            title: (string) $stored?->getTitle(),
            locale: $stored?->getLocale() ?? $default,
            defaultCategoryId: $categoryId,
            visible: (bool) $product->getVisible(),
            virtual: (bool) $product->getVirtual(),
            chapo: $stored?->getChapo(),
            description: $stored?->getDescription(),
            postscriptum: $stored?->getPostscriptum(),
            brandId: $brandId,
        ));
    }

    private function valueOf(int $featureId, string $title, string $locale): int
    {
        foreach (FeatureAvQuery::create()->filterByFeatureId($featureId)->find() as $value) {
            $held = FeatureAvI18nQuery::create()->filterById($value->getId())->filterByLocale($locale)->findOne();

            if (null !== $held && 0 === strcasecmp((string) $held->getTitle(), $title)) {
                return $value->getId();
            }
        }

        $event = (new FeatureAvCreateEvent())->setFeatureId($featureId)->setLocale($locale)->setTitle($title);
        $this->dispatcher->dispatch($event, TheliaEvents::FEATURE_AV_CREATE);

        return (int) $event->getFeatureAv()?->getId();
    }

    /**
     * @return list<int>
     */
    private function featuresOf(?int $templateId): array
    {
        return null === $templateId ? [] : array_map('intval', FeatureTemplateQuery::create()->filterByTemplateId($templateId)->select('FeatureId')->find()->getData());
    }

    /**
     * @return list<int>
     */
    private function attributesOf(?int $templateId): array
    {
        return null === $templateId ? [] : array_map('intval', AttributeTemplateQuery::create()->filterByTemplateId($templateId)->select('AttributeId')->find()->getData());
    }

    /**
     * The reasons are kept by the name of the field, or by the column of the file that holds it (with its copy "as in the
     * file" made to find a value rewritten by the model): the columns of the model that point at the corrected field go.
     */
    private function dropReasons(int $productId, string $field, ?int $featureId = null): void
    {
        $reasons = $this->sheets->reasonsOf($productId);

        if ([] === $reasons) {
            return;
        }

        $modelId = SheetStateQuery::create()->findOneByProductId($productId)?->getSupplierModelId();
        $columns = null === $modelId ? [] : ($this->models->find($modelId)?->profile['columns'] ?? []);
        $names = null === $featureId ? [] : array_map('mb_strtolower', array_map('strval', FeatureI18nQuery::create()->filterById($featureId)->select('Title')->find()->getData()));
        $drop = [$field];

        foreach ($columns as $header => $target) {
            if (!\is_array($target) || ($target['field'] ?? null) !== $field) {
                continue;
            }

            if (null !== $featureId && !\in_array(mb_strtolower((string) ($target['name'] ?? '')), $names, true)) {
                continue;
            }

            $drop[] = (string) $header;
            $drop[] = $header.self::FILE_COPY_SUFFIX;
        }

        $remaining = array_diff_key($reasons, array_flip($drop));

        if (\count($remaining) !== \count($reasons)) {
            $status = $this->sheets->statusOf($productId);
            $this->sheets->set($productId, $status, [] === $remaining ? null : $remaining);
        }
    }
}
