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

namespace CatalogAssistant\Tests\Integration\Referential;

use CatalogAssistant\Referential\ShopReferential;
use Thelia\Model\Attribute;
use Thelia\Model\AttributeAv;
use Thelia\Model\Brand;
use Thelia\Model\Category;
use Thelia\Model\Feature;
use Thelia\Model\FeatureAv;
use Thelia\Model\FeatureTemplate;
use Thelia\Model\Lang;
use Thelia\Model\Template;
use Thelia\Test\IntegrationTestCase;

final class ShopReferentialTest extends IntegrationTestCase
{
    private string $default;

    protected function setUp(): void
    {
        parent::setUp();

        $this->default = Lang::getDefaultLanguage()->getLocale();
    }

    public function testACategoryCarriesItsFullPathInTheLocale(): void
    {
        $parent = $this->category(0, [$this->default => 'Helmets zz']);
        $child = $this->category($parent->getId(), [$this->default => 'Jet zz'], false);
        $grandChild = $this->category($child->getId(), [$this->default => 'Visors zz']);

        $categories = $this->byId((new ShopReferential())->snapshot($this->default)->categories);

        self::assertSame(['id' => $parent->getId(), 'path' => 'Helmets zz', 'parentId' => 0, 'visible' => true], $categories[$parent->getId()]);
        self::assertSame(['id' => $child->getId(), 'path' => 'Helmets zz > Jet zz', 'parentId' => $parent->getId(), 'visible' => false], $categories[$child->getId()]);
        self::assertSame('Helmets zz > Jet zz > Visors zz', $categories[$grandChild->getId()]['path']);
    }

    public function testATitleMissingInTheLocaleFallsBackOnTheDefaultLanguage(): void
    {
        $parent = $this->category(0, [$this->default => 'Gloves zz', 'de_DE' => 'Handschuhe zz']);
        $child = $this->category($parent->getId(), [$this->default => 'Summer zz']);

        $categories = $this->byId((new ShopReferential())->snapshot('de_DE')->categories);

        self::assertSame('Handschuhe zz', $categories[$parent->getId()]['path']);
        self::assertSame('Handschuhe zz > Summer zz', $categories[$child->getId()]['path']);
    }

    public function testAnAttributeCarriesItsValuesAndFallsBackOnTheDefaultLanguage(): void
    {
        $attribute = new Attribute();
        $attribute->setPosition(1)->setLocale($this->default)->setTitle('Size zz')->setLocale('de_DE')->setTitle('Groesse zz')->save();
        $small = $this->attributeValue($attribute, [$this->default => 'Small zz']);
        $large = $this->attributeValue($attribute, [$this->default => 'Large zz', 'de_DE' => 'Gross zz']);

        $german = $this->byId((new ShopReferential())->snapshot('de_DE')->attributes)[$attribute->getId()];

        self::assertSame('Groesse zz', $german['title']);
        self::assertSame([['id' => $large->getId(), 'title' => 'Gross zz'], ['id' => $small->getId(), 'title' => 'Small zz']], $german['values']);

        $default = $this->byId((new ShopReferential())->snapshot($this->default)->attributes)[$attribute->getId()];

        self::assertSame('Size zz', $default['title']);
        self::assertSame([['id' => $large->getId(), 'title' => 'Large zz'], ['id' => $small->getId(), 'title' => 'Small zz']], $default['values']);
    }

    public function testAFeatureCarriesItsValuesAndItsTemplates(): void
    {
        $template = new Template();
        $template->setLocale($this->default)->setName('Helmet template zz')->save();
        $otherTemplate = new Template();
        $otherTemplate->setLocale($this->default)->setName('Glove template zz')->save();

        $feature = new Feature();
        $feature->setPosition(1)->setLocale($this->default)->setTitle('Shell zz')->save();
        $value = new FeatureAv();
        $value->setFeatureId($feature->getId())->setPosition(1)->setLocale($this->default)->setTitle('ABS zz')->save();

        foreach ([$otherTemplate, $template] as $position => $linked) {
            (new FeatureTemplate())->setFeatureId($feature->getId())->setTemplateId($linked->getId())->setPosition($position + 1)->save();
        }

        $unlinked = new Feature();
        $unlinked->setPosition(2)->setLocale($this->default)->setTitle('Lining zz')->save();

        $snapshot = (new ShopReferential())->snapshot($this->default);
        $features = $this->byId($snapshot->features);

        self::assertSame(['id' => $feature->getId(), 'title' => 'Shell zz', 'values' => [['id' => $value->getId(), 'title' => 'ABS zz']], 'templateIds' => [min($template->getId(), $otherTemplate->getId()), max($template->getId(), $otherTemplate->getId())]], $features[$feature->getId()]);
        self::assertSame([], $features[$unlinked->getId()]['templateIds']);
        self::assertSame([], $features[$unlinked->getId()]['values']);
        self::assertContains(['id' => $template->getId(), 'name' => 'Helmet template zz'], $snapshot->templates);
    }

    public function testBrandsAreListedWithTheirTitle(): void
    {
        $brand = new Brand();
        $brand->setVisible(1)->setPosition(1)->setLocale($this->default)->setTitle('Acme zz')->save();

        self::assertContains(['id' => $brand->getId(), 'title' => 'Acme zz'], (new ShopReferential())->snapshot($this->default)->brands);
    }

    public function testTheSnapshotReadsTheTablesOnceWhateverTheNumberOfValues(): void
    {
        $feature = new Feature();
        $feature->setPosition(1)->setLocale($this->default)->setTitle('Many zz')->save();

        foreach (range(1, 40) as $index) {
            (new FeatureAv())->setFeatureId($feature->getId())->setPosition($index)->setLocale($this->default)->setTitle('Value zz '.$index)->save();
        }

        $connection = \Propel\Runtime\Propel::getConnection();
        $connection->useDebug(true);
        $before = $connection->getQueryCount();
        (new ShopReferential())->snapshot($this->default);
        $after = $connection->getQueryCount();
        $connection->useDebug(false);

        self::assertLessThanOrEqual(15, $after - $before);
    }

    /**
     * @param array<string, string> $titles locale => title
     */
    private function category(int $parentId, array $titles, bool $visible = true): Category
    {
        $category = new Category();
        $category->setParent($parentId)->setVisible($visible ? 1 : 0)->setPosition(1);

        foreach ($titles as $locale => $title) {
            $category->setLocale($locale)->setTitle($title);
        }

        $category->save();

        return $category;
    }

    /**
     * @param array<string, string> $titles locale => title
     */
    private function attributeValue(Attribute $attribute, array $titles): AttributeAv
    {
        $value = new AttributeAv();
        $value->setAttributeId($attribute->getId())->setPosition(1);

        foreach ($titles as $locale => $title) {
            $value->setLocale($locale)->setTitle($title);
        }

        $value->save();

        return $value;
    }

    /**
     * @param list<array<string, mixed>> $items
     *
     * @return array<int, array<string, mixed>>
     */
    private function byId(array $items): array
    {
        $indexed = [];

        foreach ($items as $item) {
            $indexed[$item['id']] = $item;
        }

        return $indexed;
    }
}
