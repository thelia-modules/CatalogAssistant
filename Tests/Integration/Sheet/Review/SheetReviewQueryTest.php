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

use CatalogAssistant\Sheet\Review\SheetReviewFilter;
use CatalogAssistant\Sheet\Review\SheetReviewQuery;
use CatalogAssistant\Sheet\SheetStatus;
use CatalogAssistant\Writing\ShopLanguages;
use Thelia\Model\FeatureAv;
use Thelia\Test\IntegrationTestCase;

final class SheetReviewQueryTest extends IntegrationTestCase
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

    private function query(): SheetReviewQuery
    {
        return new SheetReviewQuery(new ShopLanguages());
    }

    public function testAFeatureOfSeveralValuesIsJoinedAndFlaggedMultiple(): void
    {
        $model = $this->supplierModel('Review multiple');
        $feature = $this->feature('Matière', 'Fibre');
        $glass = (new FeatureAv())->setFeatureId($feature['id'])->setPosition(2)->setLocale('fr_FR')->setTitle('Verre');
        $glass->save();
        $single = $this->feature('Couleur', 'Noir');
        $product = $this->sheet($model, 'MU-1', SheetStatus::Imported, ['title' => 'Casque']);
        $this->attachFeature($product, $feature['id'], $feature['valueId']);
        $this->attachFeature($product, $feature['id'], $glass->getId());
        $this->attachFeature($product, $single['id'], $single['valueId']);

        $row = $this->query()->page(new SheetReviewFilter($model, 0, null, 'fr_FR'), 1)->rows[0];

        self::assertSame([
            ['featureId' => $feature['id'], 'title' => 'Matière', 'value' => 'Fibre, Verre', 'multiple' => true],
            ['featureId' => $single['id'], 'title' => 'Couleur', 'value' => 'Noir', 'multiple' => false],
        ], $row->features);
    }

    public function testThePathsOfSeveralCategoriesComeFromOneQueryAndKeepHomonymsApart(): void
    {
        $helmets = $this->newCategory('Casques');
        $gloves = $this->newCategory('Gants');
        $jetOfHelmets = $this->newCategory('Jet', $helmets);
        $jetOfGloves = $this->newCategory('Jet', $gloves);

        $paths = $this->query()->categoryPathsOf([$jetOfHelmets, $jetOfGloves, $helmets], 'fr_FR');

        $expected = [$jetOfHelmets => 'Casques > Jet', $jetOfGloves => 'Gants > Jet', $helmets => 'Casques'];
        ksort($expected);
        ksort($paths);

        self::assertSame($expected, $paths);
        self::assertSame([], $this->query()->categoryPathsOf([], 'fr_FR'));
    }

    public function testHundredAndTwentySheetsMakeThreePagesOfFifty(): void
    {
        $model = $this->supplierModel('Review pages');
        $template = $this->newTemplate('Casques');

        for ($index = 1; $index <= 120; ++$index) {
            $this->sheet($model, \sprintf('PG-%03d', $index), SheetStatus::Imported, ['templateId' => $template, 'title' => 'Sheet '.$index]);
        }

        $filter = new SheetReviewFilter($model, $template, null, 'fr_FR');
        $first = $this->query()->page($filter, 1);
        $second = $this->query()->page($filter, 2);
        $third = $this->query()->page($filter, 3);

        self::assertSame([120, 3], [$first->total, $first->lastPage]);
        self::assertSame([50, 50, 20], [\count($first->rows), \count($second->rows), \count($third->rows)]);
        self::assertSame(['PG-001', 'PG-050', 'PG-051', 'PG-100', 'PG-101', 'PG-120'], [$first->rows[0]->reference, $first->rows[49]->reference, $second->rows[0]->reference, $second->rows[49]->reference, $third->rows[0]->reference, $third->rows[19]->reference]);
        self::assertSame(3, $this->query()->page($filter, 9)->page, 'a page past the end is the last one');
        self::assertSame(1, $this->query()->page($filter, 0)->page);
    }

    public function testTheTabsCountTheSheetsStillToHandleByTemplateWithoutTemplateLast(): void
    {
        $model = $this->supplierModel('Review tabs');
        $other = $this->supplierModel('Review tabs other');
        $helmets = $this->newTemplate('Casques');
        $gloves = $this->newTemplate('Gants');
        $this->sheet($model, 'T-1', SheetStatus::Imported, ['templateId' => $gloves]);
        $this->sheet($model, 'T-2', SheetStatus::ToReview, ['templateId' => $gloves]);
        $this->sheet($model, 'T-3', SheetStatus::Validated, ['templateId' => $gloves]);
        $this->sheet($model, 'T-4', SheetStatus::Online, ['templateId' => $gloves]);
        $this->sheet($model, 'T-4b', SheetStatus::Online, ['templateId' => $gloves]);
        $this->sheet($model, 'T-5', SheetStatus::ToReview, ['templateId' => $helmets]);
        $this->sheet($model, 'T-6', SheetStatus::Imported);
        $this->sheet($model, 'T-7', SheetStatus::ToReview);
        $this->sheet($model, 'T-8', SheetStatus::ToReview);
        $this->sheet($other, 'T-9', SheetStatus::ToReview, ['templateId' => $helmets]);

        $tabs = $this->query()->templates($model);

        self::assertSame(
            [[$helmets, 'Casques', 1, 1], [$gloves, 'Gants', 3, 1], [0, '', 3, 2]],
            array_map(static fn ($tab): array => [$tab->templateId, $tab->title, $tab->count, $tab->toReview], $tabs),
            'the online sheet and the sheet of another model are not counted',
        );
    }

    public function testATemplateWithoutTitleInTheLocaleTakesTheDefaultLanguage(): void
    {
        $model = $this->supplierModel('Review tab locale');
        $template = $this->newTemplate('Casques');
        $this->sheet($model, 'L-1', SheetStatus::Imported, ['templateId' => $template]);

        self::assertSame('Casques', $this->query()->templates($model, 'de_DE')[0]->title);
        self::assertSame('Casques', $this->query()->templates($model)[0]->title);
    }

    public function testAPageHoldsTheTitlesTheTextsTheFeaturesAndTheReasonsOfItsSheets(): void
    {
        $model = $this->supplierModel('Review rows');
        $template = $this->newTemplate('Casques');
        $helmets = $this->newCategory('Casques');
        $jet = $this->newCategory('Jet', $helmets);
        $brand = $this->newBrand('Marque A');
        $feature = $this->feature('Matière', 'Fibre');
        $long = '<p>'.str_repeat('Casque jet en fibre. ', 30).'</p><script>alert(1)</script>';
        $product = $this->sheet($model, 'CA-100', SheetStatus::ToReview, [
            'templateId' => $template,
            'title' => 'Casque Jet',
            'description' => $long,
            'categoryId' => $jet,
            'brandId' => $brand,
            'variants' => 3,
            'reasons' => ['category' => 'Category below the certainty threshold'],
        ]);
        $this->attachFeature($product, $feature['id'], $feature['valueId']);
        $this->writingReason($model, $product, 'The AI could not get the text right');

        $row = $this->query()->page(new SheetReviewFilter($model, $template, null, 'fr_FR'), 1)->rows[0];

        self::assertSame($product, $row->productId);
        self::assertSame('CA-100', $row->reference);
        self::assertSame('Casque Jet', $row->title);
        self::assertSame('Casques > Jet', $row->categoryTitle);
        self::assertSame($jet, $row->categoryId);
        self::assertSame(['Marque A', $brand], [$row->brandTitle, $row->brandId]);
        self::assertSame($template, $row->templateId);
        self::assertSame([['featureId' => $feature['id'], 'title' => 'Matière', 'value' => 'Fibre', 'multiple' => false]], $row->features);
        self::assertSame(SheetStatus::ToReview, $row->status);
        self::assertSame(['category' => 'Category below the certainty threshold', 'writing' => 'The AI could not get the text right'], $row->reasons);
        self::assertFalse($row->visible);
        self::assertSame(3, $row->variantCount);
        self::assertSame(280, mb_strlen($row->excerpt));
        self::assertStringEndsWith('…', $row->excerpt);
        self::assertStringStartsWith('Casque jet en fibre. Casque jet', $row->excerpt);
        self::assertStringNotContainsString('<', $row->excerpt.$row->description);
        self::assertStringContainsString('alert(1)', $row->description, 'the tags go, the text of a script stays as plain text');
        self::assertGreaterThan(280, mb_strlen($row->description));
    }

    public function testTheTitlesFallBackToTheDefaultLanguageOfTheShop(): void
    {
        $model = $this->supplierModel('Review fallback');
        $brand = $this->newBrand('Marque A');
        $category = $this->newCategory('Casques');
        $this->sheet($model, 'FB-1', SheetStatus::Imported, ['title' => 'Casque', 'germanTitle' => 'Helm', 'brandId' => $brand, 'categoryId' => $category]);
        $this->sheet($model, 'FB-2', SheetStatus::Imported, ['title' => 'Gant', 'brandId' => $brand, 'categoryId' => $category]);

        $rows = $this->query()->page(new SheetReviewFilter($model, -1, null, 'de_DE'), 1)->rows;

        self::assertSame(['Helm', 'Gant'], [$rows[0]->title, $rows[1]->title]);
        self::assertSame(['Marque A', 'Casques'], [$rows[0]->brandTitle, $rows[0]->categoryTitle], 'no German title: the French one');
    }

    public function testTheStatusOfTheFilterNarrowsThePageAndOnlineSheetsAreHiddenByDefault(): void
    {
        $model = $this->supplierModel('Review status');
        $this->sheet($model, 'S-1', SheetStatus::Imported);
        $this->sheet($model, 'S-2', SheetStatus::ToReview);
        $this->sheet($model, 'S-3', SheetStatus::Validated);
        $this->sheet($model, 'S-4', SheetStatus::Online);

        self::assertSame(['S-1', 'S-2', 'S-3'], array_map(static fn ($row): string => $row->reference, $this->query()->page(new SheetReviewFilter($model, 0, null, 'fr_FR'), 1)->rows));
        self::assertSame(['S-2'], array_map(static fn ($row): string => $row->reference, $this->query()->page(new SheetReviewFilter($model, 0, SheetStatus::ToReview, 'fr_FR'), 1)->rows));
        self::assertSame(1, $this->query()->page(new SheetReviewFilter($model, 0, SheetStatus::Online, 'fr_FR'), 1)->total);
    }

    public function testAnEmptyFilterGivesAnEmptyFirstPage(): void
    {
        $page = $this->query()->page(new SheetReviewFilter($this->supplierModel('Review empty'), 0, null, 'fr_FR'), 4);

        self::assertSame([[], 0, 1, 1], [$page->rows, $page->total, $page->page, $page->lastPage]);
    }

    public function testAPageOfFiftySheetsIsReadInAFewQueriesWhateverTheSheets(): void
    {
        $model = $this->supplierModel('Review queries');
        $template = $this->newTemplate('Casques');
        $helmets = $this->newCategory('Casques');
        $feature = $this->feature('Matière', 'Fibre');
        $brand = $this->newBrand('Marque A');

        for ($index = 1; $index <= 50; ++$index) {
            $product = $this->sheet($model, \sprintf('Q-%03d', $index), SheetStatus::ToReview, [
                'templateId' => $template,
                'title' => 'Sheet '.$index,
                'description' => '<p>Text '.$index.'</p>',
                'categoryId' => $this->newCategory('Child '.$index, $helmets),
                'brandId' => $brand,
                'variants' => 2,
                'reasons' => ['category' => 'Below the threshold'],
            ]);
            $this->attachFeature($product, $feature['id'], $feature['valueId']);
            $this->writingReason($model, $product, 'Reason '.$index);
        }

        $filter = new SheetReviewFilter($model, $template, null, 'de_DE');
        $page = null;
        $statements = $this->statementsDuring(function () use ($filter, &$page): void {
            $page = $this->query()->page($filter, 1);
        });

        self::assertCount(50, $page->rows);
        self::assertSame('Casques > Child 1', $page->rows[0]->categoryTitle);
        self::assertLessThanOrEqual(8, \count($statements), implode("\n", $statements));
    }
}
