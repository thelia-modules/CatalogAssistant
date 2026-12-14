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
use CatalogAssistant\Writing\ProductTextWriter;
use Thelia\Domain\Catalog\Product\ProductFacade;
use Thelia\Model\ProductI18nQuery;
use Thelia\Model\ProductQuery;
use Thelia\Test\IntegrationTestCase;

final class ProductTextWriterTest extends IntegrationTestCase
{
    use CreatesCategorisedProducts;

    private function writer(): ProductTextWriter
    {
        return new ProductTextWriter(static::getContainer()->get(ProductFacade::class), new FingerprintRepository());
    }

    private function stored(int $productId, string $locale = 'fr_FR'): ?\Thelia\Model\ProductI18n
    {
        return ProductI18nQuery::create()->filterById($productId)->filterByLocale($locale)->findOne();
    }

    /**
     * @return array<string, string>
     */
    private function texts(string $suffix): array
    {
        return ['title' => 'Title '.$suffix, 'chapo' => 'Chapo '.$suffix, 'description' => '<p>Description '.$suffix.'</p>', 'meta_title' => 'Meta '.$suffix, 'meta_description' => 'Meta description '.$suffix];
    }

    public function testTheTextsOfAProductThatHasNoneAreWrittenAndTheirFingerprintsKept(): void
    {
        $product = $this->createCategorisedProduct('W-1');

        $result = $this->writer()->write($product, 'fr_FR', $this->texts('one'));

        self::assertSame(['title', 'chapo', 'description', 'meta_title', 'meta_description'], $result->written);
        self::assertSame([], $result->kept);
        $stored = $this->stored($product);
        self::assertSame(['Title one', 'Chapo one', '<p>Description one</p>', 'Meta one', 'Meta description one'], [$stored->getTitle(), $stored->getChapo(), $stored->getDescription(), $stored->getMetaTitle(), $stored->getMetaDescription()]);

        $fingerprints = new FingerprintRepository();
        self::assertSame($fingerprints->hashOf('<p>Description one</p>'), $fingerprints->find($product, null, 'description', null, 'fr_FR'));
    }

    public function testATextEditedByHandSinceTheLastWriteIsKeptAndTheOthersAreWritten(): void
    {
        $product = $this->createCategorisedProduct('W-2');
        $writer = $this->writer();
        $writer->write($product, 'fr_FR', $this->texts('one'));
        $this->stored($product)->setChapo('Chapo by hand')->save();

        $result = $writer->write($product, 'fr_FR', $this->texts('two'));

        self::assertSame(['chapo' => 'manually edited'], $result->kept);
        self::assertSame(['title', 'description', 'meta_title', 'meta_description'], $result->written);
        self::assertSame('Chapo by hand', $this->stored($product)->getChapo());
        self::assertSame('Title two', $this->stored($product)->getTitle());
    }

    public function testATextTheModuleNeverWroteIsKeptUnlessItIsTheTextOfTheFile(): void
    {
        $product = $this->createCategorisedProduct('W-3');
        $writer = $this->writer();
        $writer->write($product, 'fr_FR', ['title' => 'Typed']);
        \CatalogAssistant\Model\FingerprintQuery::create()->filterByProductId($product)->delete();

        $result = $writer->write($product, 'fr_FR', ['title' => 'New title'], ['title' => 'Other text of the file']);
        self::assertSame(['title' => 'manually edited'], $result->kept);
        self::assertSame('Typed', $this->stored($product)->getTitle());

        $result = $writer->write($product, 'fr_FR', ['title' => 'New title'], ['title' => 'Typed']);
        self::assertSame(['title'], $result->written);
        self::assertSame('New title', $this->stored($product)->getTitle());
    }

    public function testAnotherLanguageIsWrittenWithItsOwnFingerprints(): void
    {
        $product = $this->createCategorisedProduct('W-4');
        $writer = $this->writer();
        $writer->write($product, 'fr_FR', $this->texts('fr'));
        $writer->write($product, 'en_US', $this->texts('en'));
        $this->stored($product, 'fr_FR')->setTitle('Edited in French')->save();

        $result = $writer->write($product, 'en_US', $this->texts('en2'));

        self::assertSame([], $result->kept, 'editing the French title protects nothing in English');
        self::assertSame('Title en2', $this->stored($product, 'en_US')->getTitle());
    }

    public function testTheVisibilityTheTextsOfOtherFieldsAndTheKeywordsOfTheProductDoNotChange(): void
    {
        $product = $this->createCategorisedProduct('W-5', true);
        $this->writer()->write($product, 'fr_FR', ['title' => 'Before']);
        $stored = $this->stored($product);
        $stored->setPostscriptum('Postscriptum')->setMetaKeywords('keyword')->save();

        $this->writer()->write($product, 'fr_FR', $this->texts('after'));

        $stored = $this->stored($product);
        self::assertSame(['Postscriptum', 'keyword'], [$stored->getPostscriptum(), $stored->getMetaKeywords()]);
        self::assertSame(1, (int) ProductQuery::create()->findPk($product)->getVisible());
    }

    public function testAnEmptyTextIsNeverWritten(): void
    {
        $product = $this->createCategorisedProduct('W-6');
        $writer = $this->writer();
        $writer->write($product, 'fr_FR', $this->texts('one'));

        $result = $writer->write($product, 'fr_FR', ['title' => 'Only title', 'chapo' => '']);

        self::assertSame(['title'], $result->written);
        self::assertSame('Chapo one', $this->stored($product)->getChapo());
        self::assertSame('<p>Description one</p>', $this->stored($product)->getDescription());
    }

    public function testAProductWithoutACategoryKeepsItsTitleAndDescriptionsAndGetsItsSearchEngineTexts(): void
    {
        $product = (new \Thelia\Model\Product())->setRef('W-7')->setVisible(0)->setPosition(1)->setLocale('fr_FR')->setTitle('Already titled');
        $product->save();

        $result = $this->writer()->write($product->getId(), 'fr_FR', $this->texts('one'));

        self::assertSame(['title' => 'no category', 'chapo' => 'no category', 'description' => 'no category'], $result->kept);
        self::assertSame(['meta_title', 'meta_description'], $result->written);
        self::assertSame('Meta one', $this->stored($product->getId())->getMetaTitle());
        self::assertSame('Already titled', $this->stored($product->getId())->getTitle());
    }

    public function testTheSearchEngineTextsOfALanguageWithoutATitleAreKeptBecauseTheyCannotBeSavedAlone(): void
    {
        $product = $this->createCategorisedProduct('W-8');

        $result = $this->writer()->write($product, 'fr_FR', ['meta_title' => 'Meta', 'meta_description' => 'Meta description']);

        self::assertSame(['meta_title' => 'no title', 'meta_description' => 'no title'], $result->kept);
        self::assertSame([], $result->written);
        self::assertNull($this->stored($product));
    }

    public function testAProductThatIsGoneIsLeftAlone(): void
    {
        self::assertSame([], $this->writer()->write(999999999, 'fr_FR', $this->texts('x'))->written);
    }
}
