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

namespace CatalogAssistant\Tests\Integration\Sheet\Review;

use CatalogAssistant\Model\WritingItem;
use CatalogAssistant\Model\WritingRun;
use CatalogAssistant\Sheet\SheetStateRepository;
use CatalogAssistant\Sheet\SheetStatus;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CatalogAssistant\Tests\Unit\Supplier\SupplierModelDefinitionTest;
use Propel\Runtime\Propel;
use Psr\Log\AbstractLogger;
use Thelia\Model\Brand;
use Thelia\Model\Category;
use Thelia\Model\Feature;
use Thelia\Model\FeatureAv;
use Thelia\Model\FeatureProduct;
use Thelia\Model\Lang;
use Thelia\Model\LangQuery;
use Thelia\Model\Product;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\Template;

/**
 * A shop that writes in French and also in German, supplier models, and sheets with the products they stand for.
 */
trait ReviewFixtures
{
    private function useFrenchAndGerman(): void
    {
        LangQuery::create()->update(['ByDefault' => 0]);
        LangQuery::create()->filterByLocale('fr_FR')->update(['ByDefault' => 1, 'Active' => 1]);
        LangQuery::create()->filterByLocale('de_DE')->update(['Active' => 1]);
        Lang::resetDefaultLanguageCache();
        Lang::resetActiveLangsCache();
    }

    private function forgetTheLanguages(): void
    {
        Lang::resetDefaultLanguageCache();
        Lang::resetActiveLangsCache();
    }

    private function supplierModel(string $name): int
    {
        $data = array_replace(SupplierModelDefinitionTest::example(), ['name' => $name]);

        return (int) (new SupplierModelRepository())->save(SupplierModelDefinition::fromArray($data))->id;
    }

    private function newCategory(string $title, int $parent = 0, string $locale = 'fr_FR'): int
    {
        $category = (new Category())->setParent($parent)->setVisible(1)->setPosition(1)->setLocale($locale)->setTitle($title);
        $category->save();

        return $category->getId();
    }

    private function newBrand(string $title, string $locale = 'fr_FR'): int
    {
        $brand = (new Brand())->setVisible(1)->setLocale($locale)->setTitle($title);
        $brand->save();

        return $brand->getId();
    }

    private function newTemplate(string $name, string $locale = 'fr_FR'): int
    {
        $template = (new Template())->setLocale($locale)->setName($name);
        $template->save();

        return $template->getId();
    }

    /**
     * @param array{templateId?: int, visible?: bool, title?: string, germanTitle?: string, description?: string, chapo?: string, categoryId?: int, brandId?: int, reasons?: array<string, string>, variants?: int} $with
     */
    private function sheet(int $modelId, string $reference, SheetStatus $status = SheetStatus::Imported, array $with = []): int
    {
        $product = (new Product())->setRef($reference)->setVisible(($with['visible'] ?? false) ? 1 : 0)->setPosition(1);

        if (isset($with['templateId'])) {
            $product->setTemplateId($with['templateId']);
        }

        if (isset($with['brandId'])) {
            $product->setBrandId($with['brandId']);
        }

        if (isset($with['title']) || isset($with['description']) || isset($with['chapo'])) {
            $product->setLocale('fr_FR')->setTitle($with['title'] ?? $reference)->setDescription($with['description'] ?? '')->setChapo($with['chapo'] ?? '');
        }

        if (isset($with['germanTitle'])) {
            $product->setLocale('de_DE')->setTitle($with['germanTitle']);
        }

        $product->save();

        if (isset($with['categoryId'])) {
            $product->setDefaultCategory($with['categoryId']);
        }

        for ($index = 0; $index < ($with['variants'] ?? 0); ++$index) {
            (new ProductSaleElements())->setProductId($product->getId())->setRef($reference.'-'.$index)->setQuantity(1)->save();
        }

        (new SheetStateRepository())->set($product->getId(), $status, $with['reasons'] ?? null, $modelId);

        return $product->getId();
    }

    /**
     * @return array{id: int, valueId: int}
     */
    private function feature(string $title, string $value): array
    {
        $feature = (new Feature())->setPosition(1)->setLocale('fr_FR')->setTitle($title);
        $feature->save();
        $held = (new FeatureAv())->setFeatureId($feature->getId())->setPosition(1)->setLocale('fr_FR')->setTitle($value);
        $held->save();

        return ['id' => $feature->getId(), 'valueId' => $held->getId()];
    }

    private function attachFeature(int $productId, int $featureId, int $valueId): void
    {
        (new FeatureProduct())->setProductId($productId)->setFeatureId($featureId)->setFeatureAvId($valueId)->setIsFreeText(false)->setPosition(1)->save();
    }

    private function writingReason(int $modelId, int $productId, ?string $reason): void
    {
        $run = (new WritingRun())->setSupplierModelId($modelId)->setLocales('[]')->setStatus('done');
        $run->save();
        (new WritingItem())->setRunId($run->getId())->setProductId($productId)->setStatus('to_review')->setLocalesDone('[]')->setReason($reason)->save();
    }

    /**
     * The SQL statements a callable runs.
     *
     * @return list<string>
     */
    private function statementsDuring(callable $run): array
    {
        $connection = Propel::getConnection('TheliaMain');
        $logger = $connection->getLogger();
        $recorder = new class extends AbstractLogger {
            /** @var list<string> */
            public array $lines = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->lines[] = (string) $message;
            }
        };
        $connection->setLogger($recorder);
        $connection->useDebug(true);

        try {
            $run();
        } finally {
            $connection->useDebug(false);
            $connection->setLogger($logger);
        }

        return $recorder->lines;
    }
}
