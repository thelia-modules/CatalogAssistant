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

use CatalogAssistant\Listener\ManualEditGuard;
use CatalogAssistant\Sheet\Review\SeveralValuesException;
use CatalogAssistant\Sheet\Review\SheetCorrection;
use CatalogAssistant\Sheet\SheetStateRepository;
use CatalogAssistant\Sheet\SheetStatus;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CatalogAssistant\Tests\Unit\Supplier\SupplierModelDefinitionTest;
use CatalogAssistant\Writing\ShopLanguages;
use CsvImporter\Event\FieldWriteEvent;
use CsvImporter\Event\RowWrittenEvent;
use CsvImporter\Import\ImportMode;
use CsvImporter\Import\StoredValues;
use CsvImporter\Job\ImportJobRepository;
use CsvImporter\Mapping\ImportMapping;
use CsvImporter\Profile\ImportProfile;
use CsvImporter\Profile\ProfileRepository;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Domain\Catalog\Product\ProductFacade;
use Thelia\Model\Attribute;
use Thelia\Model\AttributeAv;
use Thelia\Model\AttributeCombination;
use Thelia\Model\AttributeTemplate;
use Thelia\Model\FeatureAv;
use Thelia\Model\FeatureAvI18nQuery;
use Thelia\Model\FeatureAvQuery;
use Thelia\Model\FeatureProductQuery;
use Thelia\Model\FeatureTemplate;
use Thelia\Model\Map\ProductTableMap;
use Thelia\Model\Product;
use Thelia\Model\ProductQuery;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Test\IntegrationTestCase;

final class SheetCorrectionTest extends IntegrationTestCase
{
    use ReviewFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useFrenchAndGerman();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $this->forgetTheLanguages();
    }

    private function correction(): SheetCorrection
    {
        $container = static::getContainer();

        return new SheetCorrection(
            $container->get(ProductFacade::class),
            new SheetStateRepository(),
            new SupplierModelRepository(),
            new ShopLanguages(),
            $container->get(EventDispatcherInterface::class),
        );
    }

    private function product(int $productId): Product
    {
        ProductTableMap::clearInstancePool();

        return ProductQuery::create()->findPk($productId);
    }

    public function testTheCategoryIsChangedThroughTheCoreAndItsReasonIsRemoved(): void
    {
        $model = $this->supplierModel('Correction category');
        $before = $this->newCategory('Casques');
        $after = $this->newCategory('Gants');
        $product = $this->sheet($model, 'C-1', SheetStatus::ToReview, [
            'title' => 'Casque',
            'description' => '<p>Texte</p>',
            'categoryId' => $before,
            'visible' => true,
            'reasons' => ['Famille' => 'Unsure family', 'Famille (as in the file)' => 'Unsure family', 'category' => 'Below the threshold', 'Taille' => 'Unsure size'],
        ]);

        $this->correction()->category($product, $after);

        $held = $this->product($product);
        self::assertSame($after, $held->getDefaultCategoryId());
        self::assertSame(['Casque', '<p>Texte</p>', 1], [$held->setLocale('fr_FR')->getTitle(), $held->getDescription(), $held->getVisible()], 'the texts and the visibility are given back as they were');
        self::assertSame(['Taille' => 'Unsure size'], (new SheetStateRepository())->reasonsOf($product));
        self::assertSame(SheetStatus::ToReview, (new SheetStateRepository())->statusOf($product), 'a correction does not validate');
    }

    public function testTheBrandIsChangedAndCanBeRemoved(): void
    {
        $model = $this->supplierModel('Correction brand');
        $first = $this->newBrand('Marque A');
        $second = $this->newBrand('Marque B');
        $product = $this->sheet($model, 'B-1', SheetStatus::ToReview, ['title' => 'Casque', 'categoryId' => $this->newCategory('Casques'), 'brandId' => $first, 'reasons' => ['Marque' => 'Unsure brand']]);

        $this->correction()->brand($product, $second);
        self::assertSame($second, $this->product($product)->getBrandId());
        self::assertSame([], (new SheetStateRepository())->reasonsOf($product));

        $this->correction()->brand($product, null);
        self::assertNull($this->product($product)->getBrandId());
    }

    public function testTheTemplateIsChangedAndTheImpactIsToldBeforehand(): void
    {
        $model = $this->supplierModel('Correction template');
        $feature = $this->feature('Matière', 'Fibre');
        $attribute = (new Attribute())->setPosition(1)->setLocale('fr_FR')->setTitle('Taille');
        $attribute->save();
        $size = (new AttributeAv())->setAttributeId($attribute->getId())->setPosition(1)->setLocale('fr_FR')->setTitle('M');
        $size->save();
        $first = $this->newTemplate('Casques');
        $second = $this->newTemplate('Gants');
        (new FeatureTemplate())->setTemplateId($first)->setFeatureId($feature['id'])->setPosition(1)->save();
        (new AttributeTemplate())->setTemplateId($first)->setAttributeId($attribute->getId())->setPosition(1)->save();
        $product = $this->sheet($model, 'TP-1', SheetStatus::ToReview, ['title' => 'Casque', 'templateId' => $first, 'categoryId' => $this->newCategory('Casques'), 'reasons' => ['template' => 'Unsure template', 'Taille' => 'Unsure size']]);
        $this->attachFeature($product, $feature['id'], $feature['valueId']);
        (new ProductSaleElements())->setProductId($product)->setRef('TP-1')->setQuantity(1)->setPromo(0)->setNewness(0)->setWeight(0)->setIsDefault(1)->save();
        $sizeVariant = (new ProductSaleElements())->setProductId($product)->setRef('TP-1-M')->setQuantity(1)->setPromo(0)->setNewness(0)->setWeight(0)->setIsDefault(0);
        $sizeVariant->save();
        (new AttributeCombination())->setAttributeId($attribute->getId())->setAttributeAvId($size->getId())->setProductSaleElementsId($sizeVariant->getId())->save();

        self::assertSame(['featureValues' => 1, 'variants' => 1], $this->correction()->templateImpact($product, $second));
        self::assertSame(['featureValues' => 0, 'variants' => 0], $this->correction()->templateImpact($product, $first));

        $this->correction()->template($product, $second);

        self::assertSame($second, $this->product($product)->getTemplateId());
        self::assertSame(0, FeatureProductQuery::create()->filterByProductId($product)->count(), 'the core removes the values of the features the new template does not hold');
        self::assertSame(0, ProductSaleElementsQuery::create()->filterByProductId($product)->filterByRef('TP-1-M')->count(), 'and the combinations that use an attribute it does not hold');
        self::assertSame(['Taille' => 'Unsure size'], (new SheetStateRepository())->reasonsOf($product));

        $this->correction()->template($product, null);
        self::assertNull($this->product($product)->getTemplateId());
    }

    public function testAFeatureValueIsSetFromAnExistingValueOrANewOne(): void
    {
        $model = $this->supplierModel('Correction feature');
        $feature = $this->feature('Couleur', 'Noir');
        $product = $this->sheet($model, 'F-1', SheetStatus::ToReview, ['title' => 'Casque', 'categoryId' => $this->newCategory('Casques'), 'reasons' => ['Couleur' => 'Unsure colour', 'Matière' => 'Unsure material']]);
        $this->attachFeature($product, $feature['id'], $feature['valueId']);
        $values = static fn (): int => FeatureAvI18nQuery::create()->filterById(FeatureAvQuery::create()->filterByFeatureId($feature['id'])->select('Id')->find()->getData())->count();

        $this->correction()->featureValue($product, $feature['id'], 'noir', 'fr_FR');
        $held = FeatureProductQuery::create()->filterByProductId($product)->find();
        self::assertSame([$feature['valueId']], array_values($held->toKeyValue('Id', 'FeatureAvId')), 'an existing value is reused whatever its case');
        self::assertSame(1, $values());

        $this->correction()->featureValue($product, $feature['id'], 'Rouge', 'fr_FR');
        $held = FeatureProductQuery::create()->filterByProductId($product)->find();
        self::assertCount(1, $held);
        self::assertSame('Rouge', FeatureAvI18nQuery::create()->filterById($held->getFirst()->getFeatureAvId())->filterByLocale('fr_FR')->findOne()->getTitle());
        self::assertSame(2, $values());
        self::assertSame(['Matière' => 'Unsure material'], (new SheetStateRepository())->reasonsOf($product), 'the reason of the column of this feature is removed, not the others');

        $this->correction()->featureValue($product, $feature['id'], '', 'fr_FR');
        self::assertSame(0, FeatureProductQuery::create()->filterByProductId($product)->count(), 'an empty value removes the feature');
    }

    public function testAFeatureTheProductHoldsSeveralValuesOfIsRefusedAndKeepsAllOfThem(): void
    {
        $model = $this->supplierModel('Correction several values');
        $feature = $this->feature('Matière', 'Fibre');
        $second = (new FeatureAv())->setFeatureId($feature['id'])->setPosition(2)->setLocale('fr_FR')->setTitle('Verre');
        $second->save();
        $product = $this->sheet($model, 'SV-1', SheetStatus::ToReview, ['title' => 'Casque', 'categoryId' => $this->newCategory('Casques'), 'reasons' => ['Matière' => 'Unsure material']]);
        $this->attachFeature($product, $feature['id'], $feature['valueId']);
        $this->attachFeature($product, $feature['id'], $second->getId());

        foreach (['Carbone', ''] as $value) {
            try {
                $this->correction()->featureValue($product, $feature['id'], $value, 'fr_FR');
                self::fail('A feature of several values was corrected in place');
            } catch (SeveralValuesException $refused) {
                self::assertInstanceOf(\InvalidArgumentException::class, $refused);
            }
        }

        self::assertSame([$feature['valueId'], $second->getId()], array_map('intval', FeatureProductQuery::create()->filterByProductId($product)->orderById()->select('FeatureAvId')->find()->getData()));
        self::assertSame(['Matière' => 'Unsure material'], (new SheetStateRepository())->reasonsOf($product), 'the reason stays');
    }

    public function testTheImpactOfATemplateThatDoesNotExistIsRefused(): void
    {
        $model = $this->supplierModel('Correction impact unknown');
        $product = $this->sheet($model, 'IU-1', SheetStatus::ToReview, ['title' => 'Casque']);

        $this->expectException(\InvalidArgumentException::class);

        $this->correction()->templateImpact($product, 999999999);
    }

    public function testAProductOfAnotherModelOrOfNoModelIsRefused(): void
    {
        $model = $this->supplierModel('Correction owner');
        $other = $this->supplierModel('Correction owner other');
        $category = $this->newCategory('Casques');
        $feature = $this->feature('Couleur', 'Noir');
        $product = $this->sheet($other, 'O-1', SheetStatus::ToReview, ['title' => 'Casque', 'categoryId' => $category]);
        $unhandled = ProductQuery::create()->findPk($this->createUnhandledProduct());
        $withoutModel = $this->createUnhandledProduct('LOST-MODEL');
        (new SheetStateRepository())->set($withoutModel, SheetStatus::Imported);
        $attempts = [
            'category of another model' => fn () => $this->correction()->category($product, $category, $model),
            'brand of another model' => fn () => $this->correction()->brand($product, null, $model),
            'template of another model' => fn () => $this->correction()->template($product, null, $model),
            'feature of another model' => fn () => $this->correction()->featureValue($product, $feature['id'], 'Rouge', 'fr_FR', $model),
            'category of a product of no model' => fn () => $this->correction()->category($unhandled->getId(), $category),
            'category of a sheet that lost its model' => fn () => $this->correction()->category($withoutModel, $category),
            'unknown product' => fn () => $this->correction()->category(999999999, $category),
            'unknown category' => fn () => $this->correction()->category($product, 999999999, $other),
            'unknown brand' => fn () => $this->correction()->brand($product, 999999999, $other),
            'unknown template' => fn () => $this->correction()->template($product, 999999999, $other),
            'unknown feature' => fn () => $this->correction()->featureValue($product, 999999999, 'Rouge', 'fr_FR', $other),
        ];

        foreach ($attempts as $name => $attempt) {
            try {
                $attempt();
                self::fail($name.' was accepted');
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }

        self::assertSame($category, $this->product($product)->getDefaultCategoryId());
        $this->correction()->category($product, $category, $other);
    }

    private function createUnhandledProduct(string $reference = 'NO-MODEL'): int
    {
        $product = (new Product())->setRef($reference)->setVisible(0)->setPosition(1);
        $product->save();

        return $product->getId();
    }

    private function linkedModel(): int
    {
        $profile = (new ProfileRepository())->save(new ImportProfile(null, 'Catalog assistant: correction', ';', 'UTF-8', null, ImportMapping::fromJson('{"REF":{"field":"reference"}}')))->id;

        return (int) (new SupplierModelRepository())->save(SupplierModelDefinition::fromArray(array_replace(SupplierModelDefinitionTest::example(), ['name' => 'Correction guard']))->withProfileId($profile))->id;
    }

    /**
     * @param list<array{field: string, name: ?string, locale: ?string, value: ?string}> $fields
     */
    private function rowWritten(int $productId, int $modelId, array $fields): void
    {
        $profileId = (new SupplierModelRepository())->find($modelId)->profileId;
        static::getContainer()->get(EventDispatcherInterface::class)->dispatch(new RowWrittenEvent(1, $profileId, 2, $productId, $productId + 1000, false, [], $fields));
    }

    private function fieldWrite(int $modelId, int $productId, string $field, ?string $name, ?string $locale, ?string $stored, ?string $new): FieldWriteEvent
    {
        $profileId = (new SupplierModelRepository())->find($modelId)->profileId;
        $job = (new ImportJobRepository())->create($profileId, 'a.csv', 'a.csv', ImportMode::CreateOrUpdate, false, null)->getId();
        $event = new FieldWriteEvent($job, 2, false, $productId, null, $field, $name, $locale, $stored, $new);
        static::getContainer()->get(EventDispatcherInterface::class)->dispatch($event);

        return $event;
    }

    public function testACorrectedCategoryIsLeftAloneByTheNextImport(): void
    {
        $model = $this->linkedModel();
        $original = $this->newCategory('Casques');
        $corrected = $this->newCategory('Gants');
        $product = $this->sheet($model, 'G-1', SheetStatus::ToReview, ['title' => 'Casque', 'categoryId' => $original]);
        $this->rowWritten($product, $model, [['field' => 'category', 'name' => null, 'locale' => null, 'value' => (string) $original]]);
        $stored = new StoredValues();

        $untouched = $this->fieldWrite($model, $product, 'category', null, null, $stored->product($product, 'category'), (string) $corrected);
        self::assertFalse($untouched->isRefused(), 'what the import wrote itself is overwritten by a new file');

        $this->correction()->category($product, $corrected);
        $reimport = $this->fieldWrite($model, $product, 'category', null, null, $stored->product($product, 'category'), (string) $original);

        self::assertTrue($reimport->isRefused());
        self::assertSame(ManualEditGuard::REFUSAL, $reimport->refusalReason());
    }

    public function testACorrectedFeatureValueIsLeftAloneByTheNextImport(): void
    {
        $model = $this->linkedModel();
        $feature = $this->feature('Couleur', 'Noir');
        $product = $this->sheet($model, 'G-2', SheetStatus::ToReview, ['title' => 'Casque', 'categoryId' => $this->newCategory('Casques')]);
        $this->attachFeature($product, $feature['id'], $feature['valueId']);
        $this->rowWritten($product, $model, [['field' => 'feature', 'name' => 'Couleur', 'locale' => 'fr_FR', 'value' => 'Noir']]);
        $stored = new StoredValues();

        $this->correction()->featureValue($product, $feature['id'], 'Rouge', 'fr_FR');
        $reimport = $this->fieldWrite($model, $product, 'feature', 'Couleur', 'fr_FR', $stored->feature($product, $feature['id'], 'fr_FR'), 'Noir');

        self::assertTrue($reimport->isRefused());
        self::assertSame(ManualEditGuard::REFUSAL, $reimport->refusalReason());
    }
}
