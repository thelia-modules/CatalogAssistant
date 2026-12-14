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

namespace CatalogAssistant\Tests\Integration\Writing;

use CatalogAssistant\Fingerprint\FingerprintRepository;
use CatalogAssistant\Model\FingerprintQuery;
use CatalogAssistant\Writing\ProductTextWriter;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Domain\Catalog\Product\ProductFacade;
use Thelia\Model\Category;
use Thelia\Model\Map\ProductI18nTableMap;
use Thelia\Model\Product;
use Thelia\Model\ProductI18nQuery;
use Thelia\Model\ProductQuery;
use Thelia\Test\IntegrationTestCase;

/**
 * The texts, the search engine texts and the fingerprints of a write go together. The test commits for real, so that
 * the rollback of the writer is the real one, and cleans up what it writes.
 */
final class ProductTextWriterAtomicityTest extends IntegrationTestCase
{
    protected bool $useTransaction = false;

    private ?int $productId = null;
    private ?int $categoryId = null;
    private ?\Closure $failure = null;

    protected function tearDown(): void
    {
        if (null !== $this->failure) {
            static::getContainer()->get('event_dispatcher')->removeListener(TheliaEvents::PRODUCT_UPDATE_SEO, $this->failure);
        }

        if (null !== $this->productId) {
            static::getContainer()->get(ProductFacade::class)->delete($this->productId);
        }

        if (null !== $this->categoryId) {
            \Thelia\Model\CategoryQuery::create()->filterById($this->categoryId)->delete();
        }

        parent::tearDown();
    }

    private function product(): int
    {
        $category = (new Category())->setParent(0)->setVisible(1)->setPosition(1)->setLocale('fr_FR')->setTitle('Atomic writing tests');
        $category->save();
        $this->categoryId = $category->getId();

        $product = (new Product())->setRef('ATOMIC-'.uniqid())->setVisible(0)->setPosition(1)->setLocale('fr_FR')->setTitle('Before');
        $product->save();
        $product->setDefaultCategory($this->categoryId);

        return $this->productId = $product->getId();
    }

    public function testAFailureOfTheSearchEngineTextsLeavesNeitherTheTextsNorTheFingerprintsWritten(): void
    {
        $productId = $this->product();
        $this->failure = static function (): never {
            throw new \RuntimeException('the search engine texts cannot be saved');
        };
        static::getContainer()->get('event_dispatcher')->addListener(TheliaEvents::PRODUCT_UPDATE_SEO, $this->failure, 1000);
        $writer = new ProductTextWriter(static::getContainer()->get(ProductFacade::class), new FingerprintRepository());

        try {
            $writer->write($productId, 'fr_FR', ['title' => 'After', 'description' => '<p>After</p>', 'meta_title' => 'Meta after', 'meta_description' => 'Meta description after']);
            self::fail('The failure was swallowed');
        } catch (\RuntimeException $exception) {
            self::assertSame('the search engine texts cannot be saved', $exception->getMessage());
        }

        ProductI18nTableMap::clearInstancePool();
        $stored = ProductI18nQuery::create()->filterById($productId)->filterByLocale('fr_FR')->findOne();
        self::assertSame('Before', $stored->getTitle(), 'the title is back to what it was');
        self::assertNotSame('<p>After</p>', $stored->getDescription());
        self::assertSame(0, FingerprintQuery::create()->filterByProductId($productId)->count(), 'no fingerprint for a text that was taken back');
        self::assertNotNull(ProductQuery::create()->findPk($productId));
    }
}
