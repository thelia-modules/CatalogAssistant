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

use CatalogAssistant\Admin\Presenter\ReviewChoices;
use CatalogAssistant\Sheet\Review\SheetReviewQuery;
use CatalogAssistant\Writing\ShopLanguages;
use Propel\Runtime\Propel;
use Thelia\Test\IntegrationTestCase;

final class ReviewChoicesTest extends IntegrationTestCase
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

    private function choices(?int $maximum = null): ReviewChoices
    {
        $languages = new ShopLanguages();

        return null === $maximum ? new ReviewChoices($languages, new SheetReviewQuery($languages)) : new ReviewChoices($languages, new SheetReviewQuery($languages), $maximum);
    }

    private function categoryCount(): int
    {
        return (int) Propel::getConnection()->query('SELECT COUNT(*) FROM `category`')->fetchColumn();
    }

    public function testCategoriesAreListedByTheirPathSoThatHomonymsStayApart(): void
    {
        $helmets = $this->newCategory('Casques');
        $gloves = $this->newCategory('Gants');
        $jetOfHelmets = $this->newCategory('Jet', $helmets);
        $jetOfGloves = $this->newCategory('Jet', $gloves);

        $titles = array_column($this->choices()->categories('fr_FR') ?? [], 'title', 'id');

        self::assertSame('Casques > Jet', $titles[$jetOfHelmets]);
        self::assertSame('Gants > Jet', $titles[$jetOfGloves]);
        self::assertSame('Casques', $titles[$helmets]);
    }

    public function testAShopWithMoreCategoriesThanTheLimitGetsNoListAtAll(): void
    {
        $this->newCategory('Casques');
        $this->newCategory('Gants');
        $count = $this->categoryCount();

        self::assertCount($count, $this->choices($count)->categories('fr_FR') ?? [], 'a list that holds them all is given whole');
        self::assertNull($this->choices($count - 1)->categories('fr_FR'), 'one category more than the limit: no list, nothing cut');
    }

    public function testACategoryWithoutTitleIsNamedByItsIdentifier(): void
    {
        $id = $this->newCategory('');

        $titles = array_column($this->choices()->categories('fr_FR') ?? [], 'title', 'id');

        self::assertSame('#'.$id, $titles[$id]);
    }
}
