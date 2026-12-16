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

namespace CatalogAssistant\Tests\Http;

use CatalogAssistant\Admin\Presenter\ReviewChoices;
use CatalogAssistant\Model\Map\SheetStateTableMap;
use CatalogAssistant\Sheet\SheetStatus;
use CatalogAssistant\Tests\Integration\Sheet\Review\ReviewFixtures;
use PHPUnit\Framework\Attributes\DataProvider;
use Propel\Runtime\Propel;
use Symfony\Component\DomCrawler\Crawler;
use Thelia\Core\Security\AccessManager;
use Thelia\Model\Attribute;
use Thelia\Model\AttributeAv;
use Thelia\Model\AttributeCombination;
use Thelia\Model\AttributeTemplate;
use Thelia\Model\FeatureAv;
use Thelia\Model\FeatureTemplate;
use Thelia\Model\Map\ProductTableMap;
use Thelia\Model\ProductSaleElements;
use Thelia\Test\WebIntegrationTestCase;

final class ReviewScreenTest extends WebIntegrationTestCase
{
    use ModelScreenSupport;
    use ReviewFixtures;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useFrenchAndGerman();
        $this->startScreens();
    }

    protected function tearDown(): void
    {
        $this->stopScreens();
        $this->forgetTheLanguages();

        parent::tearDown();
    }

    public function testHundredAndTwentySheetsMakeThreePagesAndTheTabsCountThem(): void
    {
        $model = $this->supplierModel('Review pages');
        $template = $this->newTemplate('Casques');

        for ($index = 1; $index <= 120; ++$index) {
            $this->sheet($model, \sprintf('PG-%03d', $index), SheetStatus::Imported, ['templateId' => $template, 'title' => 'Sheet '.$index]);
        }

        $this->sheet($model, 'NT-1', SheetStatus::ToReview);
        $this->sheet($model, 'NT-2', SheetStatus::Imported);
        $this->loginAs($this->adminWith([AccessManager::VIEW]));
        $before = $this->stateCounts();

        $page = $this->get($this->url($model, ['template' => $template]));

        self::assertResponseIsSuccessful();
        $tabs = $page->filter('[data-testid="catalog-assistant-review-tab"]');
        self::assertCount(2, $tabs);
        self::assertSame([(string) $template, '0'], $tabs->each(static fn (Crawler $tab): string => (string) $tab->attr('data-template-id')), 'the sheets without template come last');
        self::assertSame('120', trim($tabs->eq(0)->filter('[data-testid="catalog-assistant-review-tab-count"]')->text()));
        self::assertStringContainsString('Casques', $tabs->eq(0)->text());
        self::assertSame(['2', '1'], [trim($tabs->eq(1)->filter('[data-testid="catalog-assistant-review-tab-count"]')->text()), trim($tabs->eq(1)->filter('[data-testid="catalog-assistant-review-tab-to-review"]')->text())]);
        self::assertSame(1, $tabs->filter('.active')->count());
        self::assertCount(50, $page->filter('[data-testid="catalog-assistant-review-row"]'));
        self::assertSame('PG-001', trim($page->filter('[data-testid="catalog-assistant-review-reference"]')->first()->text()));
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-review-pagination"] a.page-link[href*="page=3"]'), 'the last page is one click away');

        $third = $this->get($this->url($model, ['template' => $template, 'page' => 3]));
        self::assertCount(20, $third->filter('[data-testid="catalog-assistant-review-row"]'));
        self::assertSame('PG-101', trim($third->filter('[data-testid="catalog-assistant-review-reference"]')->first()->text()));
        self::assertCount(1, $third->filter('[data-testid="catalog-assistant-review-pagination"] li.active'));

        self::assertCount(20, $this->get($this->url($model, ['template' => $template, 'page' => 99]))->filter('[data-testid="catalog-assistant-review-row"]'), 'a page past the end is the last one');
        self::assertSame('PG-001', trim($this->get($this->url($model, ['template' => $template, 'page' => -4]))->filter('[data-testid="catalog-assistant-review-reference"]')->first()->text()));
        self::assertSame('PG-001', trim($this->get($this->url($model, ['template' => $template, 'page' => 'abc']))->filter('[data-testid="catalog-assistant-review-reference"]')->first()->text()));
        self::assertSame('PG-001', trim($this->get($this->url($model, ['template' => $template, 'page' => ['x']]))->filter('[data-testid="catalog-assistant-review-reference"]')->first()->text()), 'a list where a number is expected is ignored');

        $other = $this->get($this->url($model, ['template' => 0]));
        self::assertSame(['NT-1', 'NT-2'], $other->filter('[data-testid="catalog-assistant-review-reference"]')->each(static fn (Crawler $cell): string => trim($cell->text())));
        $unknown = $this->get($this->url($model, ['template' => 987654]));
        self::assertCount(50, $unknown->filter('[data-testid="catalog-assistant-review-row"]'), 'an unknown template falls back to the first tab');
        self::assertSame($before, $this->stateCounts(), 'showing the pages writes nothing');
    }

    public function testTheStatusFilterIsAClosedList(): void
    {
        $model = $this->supplierModel('Review status');
        $this->sheet($model, 'S-1', SheetStatus::Imported);
        $this->sheet($model, 'S-2', SheetStatus::ToReview);
        $this->sheet($model, 'S-3', SheetStatus::Validated);
        $this->sheet($model, 'S-4', SheetStatus::Online);
        $this->loginAs($this->adminWith([AccessManager::VIEW]));

        $references = fn (array $query): array => $this->get($this->url($model, ['template' => 0] + $query))->filter('[data-testid="catalog-assistant-review-reference"]')->each(static fn (Crawler $cell): string => trim($cell->text()));

        self::assertSame(['S-1', 'S-2', 'S-3'], $references([]), 'the sheets still to handle');
        self::assertSame(['S-2'], $references(['status' => 'to_review']));
        self::assertSame(['S-3'], $references(['status' => 'validated']));
        self::assertSame(['S-1', 'S-2', 'S-3'], $references(['status' => 'online']), 'online is not in the list');
        self::assertSame(['S-1', 'S-2', 'S-3'], $references(['status' => '<script>']));
        self::assertSame(['S-1', 'S-2', 'S-3'], $references(['status' => ['to_review']]), 'a list is ignored');
        self::assertResponseIsSuccessful();
    }

    public function testARowHoldsWhatTheReviewerNeedsWithTheReasonsInEvidenceAndTranslated(): void
    {
        $model = $this->supplierModel('Review row');
        $template = $this->newTemplate('Casques');
        $helmets = $this->newCategory('Casques');
        $jet = $this->newCategory('Jet', $helmets);
        $brand = $this->newBrand('Marque A');
        $feature = $this->feature('Matière', 'Fibre');
        $long = '<p>'.str_repeat('Casque jet en fibre. ', 30).'</p>';
        $product = $this->sheet($model, 'CA-100', SheetStatus::ToReview, [
            'templateId' => $template,
            'title' => 'Casque Jet',
            'description' => $long,
            'categoryId' => $jet,
            'brandId' => $brand,
            'variants' => 3,
            'reasons' => ['category' => 'no category', '*' => 'manually edited', '#parent-reference' => 'Parent not sure'],
        ]);
        $this->attachFeature($product, $feature['id'], $feature['valueId']);
        $this->sheet($model, 'CA-200', SheetStatus::Imported, ['templateId' => $template, 'title' => 'Casque calme']);
        $this->loginAs($this->adminWith([AccessManager::VIEW]));

        $page = $this->get($this->url($model, ['template' => $template]));

        $row = $page->filter(\sprintf('[data-testid="catalog-assistant-review-row"][data-product-id="%d"]', $product));
        $text = static fn (string $name): string => trim(preg_replace('/\s+/', ' ', $row->filter('[data-testid="catalog-assistant-review-'.$name.'"]')->text()) ?? '');
        self::assertSame('to_review', $row->attr('data-status'));
        self::assertStringContainsString('table-warning', (string) $row->attr('class'));
        self::assertSame(['CA-100', 'Casque Jet', 'Casques > Jet', 'Marque A', '3'], [$text('reference'), $text('title'), $text('category'), $text('brand'), $text('variants')]);
        self::assertSame(['Matière : Fibre'], $row->filter('[data-testid="catalog-assistant-review-feature"]')->each(static fn (Crawler $pill): string => trim($pill->text())));
        self::assertSame(280, mb_strlen($text('excerpt')));
        self::assertStringEndsWith('…', $text('excerpt'));
        self::assertGreaterThan(560, mb_strlen($text('description')), 'the whole description is behind the excerpt, in the same row');
        self::assertCount(1, $row->filter('details[data-testid="catalog-assistant-review-text"] summary + div'));

        $french = require \dirname(__DIR__, 2).'/I18n/backOffice/default-twig/fr_FR.php';
        $reasons = $row->filter('[data-testid="catalog-assistant-review-reason"]')->each(static fn (Crawler $reason): string => trim(preg_replace('/\s+/', ' ', $reason->text()) ?? ''));
        self::assertCount(3, $reasons);
        self::assertContains('Catégorie : '.$french['no category'], $reasons);
        self::assertContains('Toutes les lignes : '.$french['manually edited'], $reasons);
        self::assertContains('Référence parente : Parent not sure', $reasons, 'a reason that is not a known key is shown as it is');
        $calm = $page->filter('[data-testid="catalog-assistant-review-row"][data-status="imported"]');
        self::assertCount(0, $calm->filter('[data-testid="catalog-assistant-review-reasons"]'));
        self::assertStringNotContainsString('table-warning', (string) $calm->attr('class'));
    }

    public function testEveryTextOfASheetIsShownAsTextNeverAsMarkup(): void
    {
        $model = $this->supplierModel('Review escape');
        $template = $this->newTemplate('<u>Gabarit</u>');
        $category = $this->newCategory('<i>Cat</i>');
        $brand = $this->newBrand('<b>Marque</b>');
        $feature = $this->feature('<s>Matière</s>', '<img src=x onerror=alert(1)>');
        $product = $this->sheet($model, '<b>REF</b>', SheetStatus::ToReview, [
            'templateId' => $template,
            'title' => '<script>alert("title")</script>',
            'description' => '<p>Visible</p><script>alert("description")</script>',
            'categoryId' => $category,
            'brandId' => $brand,
            'reasons' => ['<em>Famille</em>' => '<script>alert("reason")</script>'],
        ]);
        $this->attachFeature($product, $feature['id'], $feature['valueId']);
        $this->loginAs($this->publisher());

        $this->get($this->url($model, ['template' => $template]));

        self::assertResponseIsSuccessful();
        $html = (string) $this->client->getResponse()->getContent();
        foreach (['<script>alert("title")', '<script>alert("reason")', '<img src=x', '<b>REF', '<b>Marque', '<i>Cat', '<s>Matière', '<u>Gabarit', '<em>Famille'] as $markup) {
            self::assertStringNotContainsString($markup, $html, $markup);
        }
        self::assertStringContainsString('&lt;script&gt;alert(&quot;title&quot;)&lt;/script&gt;', $html);
        self::assertStringContainsString('&lt;em&gt;Famille&lt;/em&gt;', $html);
        self::assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $html);
        self::assertStringNotContainsString('<script>alert', $html, 'the tags of a description are removed, the rest is text');
    }

    public function testAdministratorsWithoutThePublishRightGetAReadOnlyPage(): void
    {
        $model = $this->supplierModel('Review read only');
        $template = $this->newTemplate('Casques');
        $feature = $this->feature('Matière', 'Fibre');
        $product = $this->sheet($model, 'RO-1', SheetStatus::ToReview, ['templateId' => $template, 'title' => 'Casque']);
        $this->attachFeature($product, $feature['id'], $feature['valueId']);

        foreach ([
            'view only' => $this->adminWith([AccessManager::VIEW]),
            'every right of the module, not the publish resource' => $this->adminWith([AccessManager::VIEW, AccessManager::CREATE, AccessManager::UPDATE, AccessManager::DELETE]),
            'the resource with the view access only' => $this->adminWith([AccessManager::VIEW], [AccessManager::VIEW]),
        ] as $case => $admin) {
            $this->loginAs($admin);

            $page = $this->get($this->url($model, ['template' => $template]));

            self::assertResponseIsSuccessful($case);
            self::assertCount(1, $page->filter('[data-testid="catalog-assistant-review-row"]'), $case);
            self::assertCount(0, $page->filter('[data-testid="catalog-assistant-review-page"] form'), $case);
            self::assertCount(0, $page->filter('[data-testid="catalog-assistant-review-page"] button'), $case);
            self::assertCount(0, $page->filter('[data-testid="catalog-assistant-review-page"] input'), $case);
            self::assertCount(0, $page->filter('[data-testid="catalog-assistant-review-actions"]'), $case);
            self::assertCount(0, $page->filter('[data-testid^="catalog-assistant-review-correct"]'), $case);
            self::assertStringNotContainsString('/review/validate', (string) $this->client->getResponse()->getContent(), $case);
            self::assertStringNotContainsString('/review/publish', (string) $this->client->getResponse()->getContent(), $case);
        }
    }

    public function testAnAdministratorWhoMayPublishGetsTheActionsAndACorrectionFormPerRow(): void
    {
        $model = $this->supplierModel('Review actions');
        $template = $this->newTemplate('Casques');
        $feature = $this->feature('Matière', 'Fibre');
        $product = $this->sheet($model, 'AC-1', SheetStatus::ToReview, ['templateId' => $template, 'title' => 'Casque']);
        $validated = $this->sheet($model, 'AC-2', SheetStatus::Validated, ['templateId' => $template, 'title' => 'Casque validé']);
        $this->attachFeature($product, $feature['id'], $feature['valueId']);
        $this->newBrand('Marque A');
        $this->loginAs($this->publisher());

        $page = $this->get($this->url($model, ['template' => $template]));

        foreach (['validate-all', 'publish-tab', 'publish-all'] as $button) {
            self::assertCount(1, $page->filter('button[data-testid="catalog-assistant-review-'.$button.'"]'), $button);
        }

        self::assertCount(1, $page->filter('form[data-testid="catalog-assistant-review-validate-form"][action$="/admin/catalog-assistant/model/'.$model.'/review/validate"]'));
        self::assertCount(1, $page->filter('form[data-testid="catalog-assistant-review-validate-all-dialog-form"][action$="/review/validate-all"] input[name="template"][value="'.$template.'"]'));
        self::assertCount(1, $page->filter('form[data-testid="catalog-assistant-review-publish-tab-dialog-form"][action$="/review/publish"] input[name="template"][value="'.$template.'"]'));
        self::assertCount(1, $page->filter('form[data-testid="catalog-assistant-review-publish-all-dialog-form"] input[name="template"][value="all"]'));
        self::assertCount(1, $page->filter(\sprintf('input[data-testid="catalog-assistant-review-select"][value="%d"]', $product)), 'a sheet to review can be ticked');
        self::assertCount(0, $page->filter(\sprintf('input[data-testid="catalog-assistant-review-select"][value="%d"]', $validated)), 'a validated sheet is not to be ticked');
        $correct = $page->filter(\sprintf('[data-testid="catalog-assistant-review-correct-%d"]', $product));
        self::assertCount(1, $correct->filter(\sprintf('form[action$="/review/%d/correct"] input[name="field"][value="category"]', $product)));
        self::assertCount(1, $correct->filter('input[name="field"][value="brand"]'));
        self::assertCount(1, $correct->filter('input[name="field"][value="template"]'));
        self::assertCount(1, $correct->filter(\sprintf('input[name="field"][value="feature"] + input[name="feature_id"][value="%d"]', $feature['id'])));
        self::assertCount(0, $correct->filter('input[name="confirm"]'), 'the confirmation of a change of template comes on its own page, with the numbers');
        self::assertCount(1, $page->filter('datalist#catalog-assistant-review-brands option'));
        self::assertCount(1, $page->filter(\sprintf('datalist#catalog-assistant-review-templates option[value="%d"]', $template)));
    }

    public function testTheCorrectionFormSaysWhatCategoryBrandAndTemplateTheSheetHasNowNotOnlyTheirIdentifiers(): void
    {
        $model = $this->supplierModel('Review names');
        $helmets = $this->newCategory('Casques');
        $jet = $this->newCategory('Jet', $helmets);
        $brand = $this->newBrand('Marque A');
        $template = $this->newTemplate('Gabarit casque');
        $named = $this->sheet($model, 'NM-1', SheetStatus::ToReview, ['templateId' => $template, 'title' => 'Casque', 'categoryId' => $jet, 'brandId' => $brand]);
        $other = $this->newCategory('Helmets', 0, 'en_US');
        $otherBrand = $this->newBrand('Acme', 'en_US');
        $otherTemplate = $this->newTemplate('Helmet template', 'en_US');
        $foreign = $this->sheet($model, 'NM-2', SheetStatus::ToReview, ['templateId' => $otherTemplate, 'title' => 'Helmet', 'categoryId' => $other, 'brandId' => $otherBrand]);
        $bare = $this->sheet($model, 'NM-3', SheetStatus::ToReview, ['title' => 'Bare']);
        $this->loginAs($this->publisher());

        $now = function (int $templateId, int $productId, string $field) use ($model): string {
            $page = $this->get($this->url($model, ['template' => $templateId]));

            return trim(preg_replace('/\s+/u', ' ', $page->filter(\sprintf('[data-testid="catalog-assistant-review-correct-%s-%d"] [data-testid="catalog-assistant-review-current-%s"]', $field, $productId, $field))->text()) ?? '');
        };

        self::assertSame('Actuellement : Casques > Jet', $now($template, $named, 'category'));
        self::assertSame('Actuellement : Marque A', $now($template, $named, 'brand'));
        self::assertSame('Actuellement : Gabarit casque', $now($template, $named, 'template'));
        self::assertSame('Actuellement : Helmets', $now($otherTemplate, $foreign, 'category'), 'a title only written in another language is shown');
        self::assertSame('Actuellement : Acme', $now($otherTemplate, $foreign, 'brand'));
        self::assertSame('Actuellement : Helmet template', $now($otherTemplate, $foreign, 'template'));
        self::assertSame('Actuellement : Aucune catégorie', $now(0, $bare, 'category'));
        self::assertSame('Actuellement : Aucun', $now(0, $bare, 'brand'));
        self::assertSame('Actuellement : Sans gabarit', $now(0, $bare, 'template'));

        $options = array_column($this->get($this->url($model, ['template' => $otherTemplate]))->filter('datalist#catalog-assistant-review-brands option')->each(static fn (Crawler $option): array => [(string) $option->attr('value'), trim($option->text())]), 1, 0);
        self::assertSame('Acme', $options[(string) $otherBrand], 'the list of brands names a brand written in another language too');
    }

    public function testEveryFormAndDialogOfTheReviewCarriesTheTabTheStatusAndThePageToComeBackTo(): void
    {
        $model = $this->supplierModel('Review return');
        $first = $this->newTemplate('Casques');
        $second = $this->newTemplate('Gants');

        for ($index = 1; $index <= 55; ++$index) {
            $this->sheet($model, \sprintf('RT-%03d', $index), SheetStatus::Imported, ['templateId' => $second]);
        }

        $this->sheet($model, 'RT-OTHER', SheetStatus::Imported, ['templateId' => $first]);
        $this->loginAs($this->publisher());

        $page = $this->get($this->url($model, ['template' => $second, 'status' => 'imported', 'page' => 2]));

        self::assertResponseIsSuccessful();

        foreach (['validate-all', 'publish-tab', 'publish-all'] as $dialog) {
            $form = $page->filter(\sprintf('form[data-testid="catalog-assistant-review-%s-dialog-form"]', $dialog));
            self::assertCount(1, $form, $dialog);
            self::assertSame([(string) $second], $form->filter('input[name="return_template"]')->extract(['value']), $dialog);
            self::assertSame(['imported'], $form->filter('input[name="return_status"]')->extract(['value']), $dialog);
            self::assertSame(['2'], $form->filter('input[name="return_page"]')->extract(['value']), $dialog);
        }

        $forms = $page->filter('[data-testid="catalog-assistant-review-validate-form"], [data-testid="catalog-assistant-review-page"] details form');
        self::assertGreaterThan(1, $forms->count());

        foreach ($forms as $node) {
            $form = new Crawler($node);
            self::assertCount(1, $form->filter('input[name="return_template"]'));
            self::assertCount(1, $form->filter('input[name="return_status"]'));
            self::assertCount(1, $form->filter('input[name="return_page"]'));
        }
    }

    public function testEachDialogSendsTheReaderBackToTheTabTheStateAndThePageTheyLeft(): void
    {
        $this->loginAs($this->publisher());

        foreach (['validate-all', 'publish-tab', 'publish-all'] as $dialog) {
            $model = $this->supplierModel('Review dialogs back '.$dialog);
            $template = $this->newTemplate('Casques '.$dialog);
            $this->sheet($model, 'DB-1-'.$dialog, SheetStatus::Imported, ['templateId' => $template]);
            $this->sheet($model, 'DB-2-'.$dialog, SheetStatus::Imported, ['templateId' => $template]);
            $page = $this->get($this->url($model, ['template' => $template, 'status' => 'imported']));
            $form = $page->filter(\sprintf('form[data-testid="catalog-assistant-review-%s-dialog-form"]', $dialog))->form();

            $this->client->submit($form);

            self::assertResponseRedirects($this->url($model, ['template' => $template, 'status' => 'imported']), null, $dialog);
            $this->client->followRedirect();
        }
    }

    public function testTheSelectionBarIsHiddenByTheMechanismTheControllerSwitches(): void
    {
        $model = $this->supplierModel('Review bar');
        $this->sheet($model, 'BAR-1', SheetStatus::Imported);
        $this->loginAs($this->publisher());

        $page = $this->get($this->url($model));

        $bar = $page->filter('[data-testid="catalog-assistant-review-selection"]');
        self::assertCount(1, $bar);
        self::assertNotNull($bar->attr('hidden'), 'hidden by default, the attribute the controller removes');
        self::assertStringNotContainsString('d-flex', (string) $bar->attr('class'), 'a display utility would win over the hidden attribute');
        self::assertCount(1, $bar->filter('.d-flex [data-bo-bulk-select-target="count"]'), 'the layout lives on an inner element');
    }

    public function testTheTableOfTheReviewForcesNoMinimumWidthAndHasFixedColumns(): void
    {
        $model = $this->supplierModel('Review width');
        $this->sheet($model, 'WI-1', SheetStatus::Imported, ['title' => 'Casque', 'description' => str_repeat('Long text ', 80)]);
        $this->loginAs($this->publisher());

        $page = $this->get($this->url($model));

        self::assertStringNotContainsString('min-width', (string) $this->client->getResponse()->getContent());
        self::assertStringContainsString('table-layout: fixed', (string) $this->client->getResponse()->getContent(), 'the long texts cannot widen the table');
        self::assertCount(1, $page->filter('table.catalog-assistant-review-table'));
        self::assertCount(1, $page->filter('summary.catalog-assistant-review-excerpt[data-testid="catalog-assistant-review-excerpt"]'));
        self::assertStringContainsString('-webkit-line-clamp: 2', (string) $this->client->getResponse()->getContent(), 'the folded excerpt is cut by CSS');
    }

    public function testAnUnknownModelIsNotFoundOnEveryRoute(): void
    {
        $this->loginAs($this->publisher());

        $this->get('/admin/catalog-assistant/model/987654/review');
        self::assertResponseStatusCodeSame(404);

        foreach (['validate', 'validate-all', 'publish', '1/correct'] as $action) {
            $this->post('/admin/catalog-assistant/model/987654/review/'.$action, ['template' => '0', 'confirm' => '1']);
            self::assertResponseStatusCodeSame(404, $action);
        }
    }

    public function testAModelWithoutSheetsSaysSo(): void
    {
        $model = $this->supplierModel('Review empty');
        $this->loginAs($this->adminWith([AccessManager::VIEW]));

        $page = $this->get($this->url($model));

        self::assertResponseIsSuccessful();
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-review-empty"]'));
        self::assertCount(0, $page->filter('[data-testid="catalog-assistant-review-table"]'));
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}> the last segment of the route, the fields it takes
     */
    public static function writes(): iterable
    {
        yield 'validate' => ['validate', ['product_ids' => ['@product']]];
        yield 'validate all' => ['validate-all', ['template' => '@template']];
        yield 'correct' => ['@product/correct', ['field' => 'category', 'value' => '@category']];
        yield 'publish' => ['publish', ['template' => 'all', 'confirm' => '1']];
    }

    /**
     * @param array<string, mixed> $form
     */
    #[DataProvider('writes')]
    public function testEveryWriteNeedsThePublishRightAndTheTokenAndChangesNothingWithoutThem(string $route, array $form): void
    {
        $model = $this->supplierModel('Review writes');
        $template = $this->newTemplate('Casques');
        $oldCategory = $this->newCategory('Old');
        $newCategory = $this->newCategory('New');
        $product = $this->sheet($model, 'W-1', SheetStatus::Imported, ['templateId' => $template, 'categoryId' => $oldCategory]);
        $ready = $this->sheet($model, 'W-2', SheetStatus::Validated, ['templateId' => $template, 'categoryId' => $oldCategory]);
        $url = '/admin/catalog-assistant/model/'.$model.'/review/'.str_replace('@product', (string) $product, $route);
        $form = json_decode(str_replace(['"@product"', '"@template"', '"@category"'], [(string) $product, '"'.$template.'"', '"'.$newCategory.'"'], json_encode($form, \JSON_THROW_ON_ERROR)), true, 8, \JSON_THROW_ON_ERROR);
        $snapshot = fn (): array => [$this->stateCounts(), $this->row('SELECT GROUP_CONCAT(CONCAT(p.`id`, ":", p.`visible`, ":", COALESCE(pc.`category_id`, 0)) ORDER BY p.`id`) AS `all` FROM `product` p LEFT JOIN `product_category` pc ON pc.`product_id` = p.`id` AND pc.`default_category` = 1 WHERE p.`id` IN (?, ?)', [$product, $ready])];
        $before = $snapshot();

        $this->post($url, $form, false);
        self::assertResponseRedirects();
        self::assertStringContainsString('/admin/login', (string) $this->client->getResponse()->headers->get('Location'), 'nobody is logged in');
        self::assertSame($before, $snapshot(), 'not logged in');

        foreach ([
            'no access at all' => $this->factory->restrictedAdmin([]),
            'view only' => $this->adminWith([AccessManager::VIEW]),
            'view and create' => $this->adminWith([AccessManager::VIEW, AccessManager::CREATE]),
            'every right of the module, not the publish resource' => $this->adminWith([AccessManager::VIEW, AccessManager::CREATE, AccessManager::UPDATE, AccessManager::DELETE]),
            'the resource with the view access only' => $this->adminWith([AccessManager::VIEW, AccessManager::UPDATE], [AccessManager::VIEW]),
        ] as $case => $admin) {
            $this->loginAs($admin);

            $this->post($url, ['_token' => 'forged'] + $form);
            self::assertResponseStatusCodeSame(403, $case);
            $this->post($url, $form);
            self::assertResponseStatusCodeSame(403, $case.', with a valid token');
            self::assertSame($before, $snapshot(), $case);
        }

        $this->loginAs($this->publisher());
        $token = $this->token();

        $this->post($url, $form, false);
        self::assertResponseRedirects();
        self::assertSame($before, $snapshot(), 'no token');
        self::assertSame(['error: Le jeton de sécurité n\'est pas valide : rechargez la page et recommencez'], $this->flashes());

        $this->post($url, ['_token' => 'forged'] + $form);
        self::assertResponseRedirects();
        self::assertSame($before, $snapshot(), 'a forged token');
        $this->flashes();

        $this->client->request('POST', $url.'?_token='.$token, $form);
        self::assertResponseRedirects();
        self::assertSame($before, $snapshot(), 'a token in the query is ignored');
    }

    public function testTheTickedSheetsAreValidatedAndOnlyThose(): void
    {
        $model = $this->supplierModel('Review validate');
        $other = $this->supplierModel('Review validate other');
        $first = $this->sheet($model, 'V-1', SheetStatus::Imported);
        $second = $this->sheet($model, 'V-2', SheetStatus::ToReview);
        $third = $this->sheet($model, 'V-3', SheetStatus::Imported);
        $kept = $this->sheet($model, 'V-4', SheetStatus::Imported);
        $foreign = $this->sheet($other, 'V-5', SheetStatus::Imported);
        $this->loginAs($this->publisher());

        $this->post($this->action($model, 'validate'), ['product_ids' => [(string) $first, (string) $second, (string) $third, (string) $foreign, 'abc', '-3', '0', '1e3']]);

        self::assertResponseRedirects($this->url($model));
        self::assertSame(['validated', 'validated', 'validated', 'imported', 'imported'], array_map($this->stateOf(...), [$first, $second, $third, $kept, $foreign]), 'the sheet of another model is left alone, so are the unticked ones');
        self::assertSame(['success: 3 fiches validées'], $this->flashes());

        $this->post($this->action($model, 'validate'), ['product_ids' => 'not-a-list']);
        self::assertResponseRedirects();
        self::assertSame(['warning: Cochez les fiches à valider'], $this->flashes());

        $this->post($this->action($model, 'validate'));
        self::assertSame(['warning: Cochez les fiches à valider'], $this->flashes());
    }

    public function testValidateAllTakesTheImportedSheetsOfTheTabAndLeavesTheOnesToReview(): void
    {
        $model = $this->supplierModel('Review validate all');
        $template = $this->newTemplate('Casques');
        $elsewhere = $this->newTemplate('Gants');

        for ($index = 1; $index <= 50; ++$index) {
            $this->sheet($model, \sprintf('VA-%03d', $index), $index <= 3 ? SheetStatus::ToReview : SheetStatus::Imported, ['templateId' => $template]);
        }

        $untouched = $this->sheet($model, 'VA-OTHER', SheetStatus::Imported, ['templateId' => $elsewhere]);
        $this->loginAs($this->publisher());

        $this->post($this->action($model, 'validate-all'), ['template' => (string) $template, 'return_template' => (string) $template, 'return_page' => '2', 'return_status' => 'imported']);

        self::assertResponseRedirects($this->url($model, ['template' => $template, 'status' => 'imported', 'page' => 2]));
        self::assertSame(['imported' => 1, 'to_review' => 3, 'validated' => 47], $this->stateCounts($model));
        self::assertSame('imported', $this->stateOf($untouched), 'another tab is not touched');
        self::assertSame(['success: 47 fiches validées. Les fiches à vérifier le restent tant que vous ne les cochez pas.'], $this->flashes());

        $this->post($this->action($model, 'validate-all'), ['template' => (string) $elsewhere, 'status' => 'to_review']);
        self::assertSame('imported', $this->stateOf($untouched), 'the filter on the sheets to review validates nothing');
        self::assertSame(['success: 0 fiches validées. Les fiches à vérifier le restent tant que vous ne les cochez pas.'], $this->flashes());

        $this->post($this->action($model, 'validate-all'), ['template' => 'x']);
        self::assertSame(['error: Choisissez l\'onglet à valider'], $this->flashes());
        self::assertSame('imported', $this->stateOf($untouched));
    }

    public function testTheCorrectionsOfCategoryBrandAndFeatureAreSavedAndTheirReasonsGo(): void
    {
        $model = $this->supplierModel('Review correct');
        $template = $this->newTemplate('Casques');
        $old = $this->newCategory('Old');
        $new = $this->newCategory('New');
        $brand = $this->newBrand('Marque A');
        $feature = $this->feature('Matière', 'Fibre');
        $product = $this->sheet($model, 'CO-1', SheetStatus::ToReview, ['templateId' => $template, 'title' => 'Casque', 'categoryId' => $old, 'reasons' => ['category' => 'Unsure category', 'brand' => 'Unsure brand', 'Taille' => 'Unsure size']]);
        $this->attachFeature($product, $feature['id'], $feature['valueId']);
        $this->loginAs($this->publisher());
        $url = $this->action($model, $product.'/correct');

        $this->post($url, ['field' => 'category', 'value' => (string) $new, 'return_template' => (string) $template]);
        self::assertResponseRedirects($this->url($model, ['template' => $template]));
        self::assertSame(['success: La correction est enregistrée'], $this->flashes());
        self::assertSame($new, (int) $this->row('SELECT `category_id` AS `value` FROM `product_category` WHERE `product_id` = ? AND `default_category` = 1', [$product])['value']);
        self::assertSame(['brand' => 'Unsure brand', 'Taille' => 'Unsure size'], $this->reasonsOf($product), 'the reason of the field is gone, not the others');

        $this->post($url, ['field' => 'brand', 'value' => (string) $brand]);
        $this->flashes();
        self::assertSame($brand, (int) $this->row('SELECT `brand_id` AS `value` FROM `product` WHERE `id` = ?', [$product])['value']);

        $this->post($url, ['field' => 'brand', 'value' => '']);
        $this->flashes();
        self::assertNull($this->row('SELECT `brand_id` AS `value` FROM `product` WHERE `id` = ?', [$product])['value'], 'an empty brand removes it');

        $this->post($url, ['field' => 'feature', 'feature_id' => (string) $feature['id'], 'value' => 'Carbone']);
        $this->flashes();
        self::assertSame('Carbone', $this->row('SELECT i.`title` AS `value` FROM `feature_product` fp INNER JOIN `feature_av_i18n` i ON i.`id` = fp.`feature_av_id` AND i.`locale` = "fr_FR" WHERE fp.`product_id` = ?', [$product])['value']);

        $this->post($url, ['field' => 'feature', 'feature_id' => (string) $feature['id'], 'value' => '']);
        $this->flashes();
        self::assertSame(0, (int) $this->row('SELECT COUNT(*) AS `value` FROM `feature_product` WHERE `product_id` = ?', [$product])['value'], 'an empty value removes the feature');
        self::assertSame('to_review', $this->stateOf($product), 'a correction does not validate the sheet');
    }

    public function testAnInvalidCorrectionIsRefusedWithItsMessageAndChangesNothing(): void
    {
        $model = $this->supplierModel('Review invalid');
        $other = $this->supplierModel('Review invalid other');
        $old = $this->newCategory('Old');
        $product = $this->sheet($model, 'IN-1', SheetStatus::ToReview, ['categoryId' => $old, 'reasons' => ['category' => 'Unsure']]);
        $foreign = $this->sheet($other, 'IN-2', SheetStatus::ToReview, ['categoryId' => $old]);
        $before = $this->row('SELECT GROUP_CONCAT(`category_id`) AS `value` FROM `product_category` WHERE `default_category` = 1 AND `product_id` IN (?, ?)', [$product, $foreign])['value'];
        $new = $this->newCategory('New');
        $this->loginAs($this->publisher());
        $url = $this->action($model, $product.'/correct');
        $unchanged = fn (): bool => $before === $this->row('SELECT GROUP_CONCAT(`category_id`) AS `value` FROM `product_category` WHERE `default_category` = 1 AND `product_id` IN (?, ?)', [$product, $foreign])['value'] && ['category' => 'Unsure'] === $this->reasonsOf($product);

        foreach ([
            'a category that does not exist' => [['field' => 'category', 'value' => '987654'], 'error: La valeur ne correspond à rien dans la boutique'],
            'a value that is not a number' => [['field' => 'category', 'value' => 'abc'], 'error: La valeur ne correspond à rien dans la boutique'],
            'an empty category' => [['field' => 'category', 'value' => ''], 'error: La valeur ne correspond à rien dans la boutique'],
            'a list for a value' => [['field' => 'category', 'value' => [(string) $new]], 'error: La valeur ne correspond à rien dans la boutique'],
            'a field that is not known' => [['field' => 'title', 'value' => 'x'], 'error: Cette correction n\'existe pas'],
            'a feature without its number' => [['field' => 'feature', 'value' => 'x'], 'error: La valeur ne correspond à rien dans la boutique'],
            'a feature that does not exist' => [['field' => 'feature', 'feature_id' => '987654', 'value' => 'x'], 'error: La valeur ne correspond à rien dans la boutique'],
        ] as $case => [$form, $message]) {
            $this->post($url, $form);
            self::assertResponseRedirects();
            self::assertSame([$message], $this->flashes(), $case);
            self::assertTrue($unchanged(), $case);
        }

        $this->post($this->action($model, $foreign.'/correct'), ['field' => 'category', 'value' => (string) $new]);
        self::assertResponseStatusCodeSame(404, 'the sheet of another model');
        $this->post($this->action($model, '987654/correct'), ['field' => 'category', 'value' => (string) $new]);
        self::assertResponseStatusCodeSame(404, 'a product that is nowhere');
        self::assertTrue($unchanged());
    }

    public function testAChangeOfTemplateShowsWhatItRemovesAndWritesOnlyOnceTheNumbersAreConfirmed(): void
    {
        $model = $this->supplierModel('Review template');
        $feature = $this->feature('Matière', 'Fibre');
        $colour = $this->feature('Couleur', 'Noir');
        $attribute = (new Attribute())->setPosition(1)->setLocale('fr_FR')->setTitle('Taille');
        $attribute->save();
        $size = (new AttributeAv())->setAttributeId($attribute->getId())->setPosition(1)->setLocale('fr_FR')->setTitle('M');
        $size->save();
        $first = $this->newTemplate('Casques');
        $second = $this->newTemplate('Gants');
        (new FeatureTemplate())->setTemplateId($first)->setFeatureId($feature['id'])->setPosition(1)->save();
        (new FeatureTemplate())->setTemplateId($first)->setFeatureId($colour['id'])->setPosition(2)->save();
        (new AttributeTemplate())->setTemplateId($first)->setAttributeId($attribute->getId())->setPosition(1)->save();
        $product = $this->sheet($model, 'TP-1', SheetStatus::ToReview, ['title' => 'Casque', 'templateId' => $first, 'categoryId' => $this->newCategory('Casques'), 'reasons' => ['template' => 'Unsure template']]);
        $this->attachFeature($product, $feature['id'], $feature['valueId']);
        $this->attachFeature($product, $colour['id'], $colour['valueId']);
        (new ProductSaleElements())->setProductId($product)->setRef('TP-1')->setQuantity(1)->setPromo(0)->setNewness(0)->setWeight(0)->setIsDefault(1)->save();
        $variant = (new ProductSaleElements())->setProductId($product)->setRef('TP-1-M')->setQuantity(1)->setPromo(0)->setNewness(0)->setWeight(0)->setIsDefault(0);
        $variant->save();
        (new AttributeCombination())->setAttributeId($attribute->getId())->setAttributeAvId($size->getId())->setProductSaleElementsId($variant->getId())->save();
        $this->loginAs($this->publisher());
        $url = $this->action($model, $product.'/correct');
        $template = fn (): int => (int) $this->row('SELECT `template_id` AS `value` FROM `product` WHERE `id` = ?', [$product])['value'];
        $held = fn (): array => [(int) $this->row('SELECT COUNT(*) AS `value` FROM `feature_product` WHERE `product_id` = ?', [$product])['value'], (int) $this->row('SELECT COUNT(*) AS `value` FROM `product_sale_elements` WHERE `product_id` = ?', [$product])['value']];

        $moved = fn (): array => [$template(), $held(), $this->reasonsOf($product)];
        $untouched = [$first, [2, 2], ['template' => 'Unsure template']];

        $page = $this->post($url, ['field' => 'template', 'value' => (string) $second, 'return_template' => (string) $first]);

        self::assertResponseIsSuccessful();
        self::assertSame($untouched, $moved(), 'the first submission writes nothing');
        $impact = $page->filter('[data-testid="catalog-assistant-review-impact"]');
        self::assertSame(['2', '1'], [$impact->attr('data-feature-values'), $impact->attr('data-variants')]);
        self::assertStringContainsString('2 valeurs de caractéristiques et 1 déclinaisons', $impact->text());
        self::assertStringContainsString('prix et stocks de ces déclinaisons compris', $impact->text());
        $confirmation = $page->filter('[data-testid="catalog-assistant-review-confirm-template-form"]');
        self::assertStringEndsWith($product.'/correct', (string) $confirmation->attr('action'));
        self::assertSame([(string) $second, '1', '2', '1', (string) $first], [
            $confirmation->filter('input[name="value"]')->attr('value'),
            $confirmation->filter('input[name="confirm"]')->attr('value'),
            $confirmation->filter('input[name="expected_values"]')->attr('value'),
            $confirmation->filter('input[name="expected_variants"]')->attr('value'),
            $confirmation->filter('input[name="return_template"]')->attr('value'),
        ]);
        self::assertCount(1, $confirmation->filter('input[name="_token"]'));

        $again = $this->post($url, ['field' => 'template', 'value' => (string) $second, 'confirm' => '1']);
        self::assertResponseIsSuccessful();
        self::assertSame($untouched, $moved(), 'a confirmation sent at once, with no numbers shown, writes nothing');
        self::assertCount(1, $again->filter('[data-testid="catalog-assistant-review-impact"]'));

        $stale = $this->post($url, ['field' => 'template', 'value' => (string) $second, 'confirm' => '1', 'expected_values' => '2', 'expected_variants' => '0']);
        self::assertResponseIsSuccessful();
        self::assertSame($untouched, $moved(), 'numbers that are not the ones of the product now write nothing, the page is shown again');
        self::assertSame('1', $stale->filter('input[name="expected_variants"]')->attr('value'));

        $this->post($url, ['field' => 'template', 'value' => (string) $second, 'expected_values' => '2', 'expected_variants' => '1']);
        self::assertResponseIsSuccessful();
        self::assertSame($untouched, $moved(), 'the numbers without the confirmation write nothing');

        $this->post($url, ['field' => 'template', 'value' => (string) $second, 'confirm' => '1', 'expected_values' => '2', 'expected_variants' => '1', 'return_template' => (string) $first]);

        self::assertResponseRedirects($this->url($model, ['template' => $first]));
        self::assertSame(['success: La correction est enregistrée'], $this->flashes());
        self::assertSame([$second, [0, 1], []], $moved(), 'once the numbers are confirmed the core moves the template and removes what the new one does not hold');

        $this->post($url, ['field' => 'template', 'value' => '']);
        self::assertResponseRedirects();
        $this->flashes();
        self::assertSame(0, $template(), 'a change that removes nothing is written at once');

        $this->post($url, ['field' => 'template', 'value' => '987654', 'confirm' => '1', 'expected_values' => '0', 'expected_variants' => '0']);
        self::assertSame(['error: La valeur ne correspond à rien dans la boutique'], $this->flashes());
        $this->post($url, ['field' => 'template', 'value' => 'abc']);
        self::assertSame(['error: La valeur ne correspond à rien dans la boutique'], $this->flashes());
    }

    public function testTheConfirmationOfATemplateChangeNeedsThePublishRightAndTheToken(): void
    {
        $model = $this->supplierModel('Review template guard');
        $feature = $this->feature('Matière', 'Fibre');
        $first = $this->newTemplate('Casques');
        $second = $this->newTemplate('Gants');
        (new FeatureTemplate())->setTemplateId($first)->setFeatureId($feature['id'])->setPosition(1)->save();
        $product = $this->sheet($model, 'TG-1', SheetStatus::ToReview, ['templateId' => $first]);
        $this->attachFeature($product, $feature['id'], $feature['valueId']);
        $url = $this->action($model, $product.'/correct');
        $form = ['field' => 'template', 'value' => (string) $second, 'confirm' => '1', 'expected_values' => '1', 'expected_variants' => '0'];

        $this->loginAs($this->adminWith([AccessManager::VIEW, AccessManager::UPDATE]));
        $this->post($url, $form);
        self::assertResponseStatusCodeSame(403, 'no publish right, no confirmation page and no write');

        $this->loginAs($this->publisher());
        $this->post($url, $form, false);
        self::assertResponseRedirects();
        self::assertSame(['error: Le jeton de sécurité n\'est pas valide : rechargez la page et recommencez'], $this->flashes());
        self::assertSame($first, (int) $this->row('SELECT `template_id` AS `value` FROM `product` WHERE `id` = ?', [$product])['value']);
    }

    public function testAFeatureOfSeveralValuesIsNotCorrectedInPlaceAndTheServerRefusesToo(): void
    {
        $model = $this->supplierModel('Review several values');
        $material = $this->feature('Matière', 'Fibre');
        $glass = (new FeatureAv())->setFeatureId($material['id'])->setPosition(2)->setLocale('fr_FR')->setTitle('Verre');
        $glass->save();
        $colour = $this->feature('Couleur', 'Noir');
        $product = $this->sheet($model, 'SV-1', SheetStatus::ToReview, ['title' => 'Casque', 'categoryId' => $this->newCategory('Casques')]);
        $this->attachFeature($product, $material['id'], $material['valueId']);
        $this->attachFeature($product, $material['id'], $glass->getId());
        $this->attachFeature($product, $colour['id'], $colour['valueId']);
        $this->loginAs($this->publisher());

        $page = $this->get($this->url($model));

        $several = $page->filter(\sprintf('[data-testid="catalog-assistant-review-correct-feature-%d-%d"]', $product, $material['id']));
        self::assertCount(1, $several);
        self::assertSame('1', $several->attr('data-multiple'));
        self::assertCount(1, $several->filter('input[disabled]'));
        self::assertCount(0, $several->filter('input[name="field"], button[type="submit"]'), 'nothing to submit');
        self::assertStringContainsString('Plusieurs valeurs : à corriger dans la fiche', $several->text());
        self::assertCount(1, $page->filter(\sprintf('form[data-testid="catalog-assistant-review-correct-feature-%d-%d"] input[name="field"][value="feature"]', $product, $colour['id'])), 'a feature of one value is still corrected in place');

        $this->post($this->action($model, $product.'/correct'), ['field' => 'feature', 'feature_id' => (string) $material['id'], 'value' => 'Carbone']);

        self::assertResponseRedirects();
        self::assertSame(['error: Cette caractéristique a plusieurs valeurs : à corriger dans la fiche produit'], $this->flashes());
        self::assertSame(2, (int) $this->row('SELECT COUNT(*) AS `value` FROM `feature_product` WHERE `product_id` = ? AND `feature_id` = ?', [$product, $material['id']])['value']);
    }

    public function testTheCategoryChoicesAreByPathAndTheListGivesWayToTheIdentifierWhenTheShopHoldsTooMany(): void
    {
        $model = $this->supplierModel('Review category paths');
        $helmets = $this->newCategory('Casques');
        $gloves = $this->newCategory('Gants');
        $jetOfHelmets = $this->newCategory('Jet', $helmets);
        $jetOfGloves = $this->newCategory('Jet', $gloves);
        $this->sheet($model, 'CP-1', SheetStatus::ToReview, ['title' => 'Casque', 'categoryId' => $jetOfHelmets]);
        $this->loginAs($this->publisher());

        $page = $this->get($this->url($model));

        $options = $page->filter('datalist#catalog-assistant-review-categories option');
        $labels = array_column($options->each(static fn (Crawler $option): array => [(string) $option->attr('value'), trim($option->text())]), 1, 0);
        self::assertSame('Casques > Jet', $labels[(string) $jetOfHelmets]);
        self::assertSame('Gants > Jet', $labels[(string) $jetOfGloves]);
        self::assertCount(0, $page->filter('[data-testid="catalog-assistant-review-categories-too-many"]'));

        Propel::getConnection()->exec('INSERT INTO `category` (`parent`, `visible`, `position`, `created_at`, `updated_at`) VALUES '.implode(',', array_fill(0, ReviewChoices::MAXIMUM_CATEGORIES + 1, '(0, 1, 1, NOW(), NOW())')));

        $page = $this->get($this->url($model));

        self::assertCount(0, $page->filter('datalist#catalog-assistant-review-categories'), 'no list that would stop at some point without saying so');
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-review-categories-too-many"]'));
        self::assertStringContainsString('2000', $page->filter('[data-testid="catalog-assistant-review-categories-too-many"]')->text());
        self::assertCount(1, $page->filter(\sprintf('[data-testid="catalog-assistant-review-correct-category-%d"] input[name="value"]', $page->filter('tr[data-testid="catalog-assistant-review-row"]')->attr('data-product-id'))), 'the identifier can still be typed');
    }

    public function testTheValidatedSheetsOfATabOrOfEveryTabGoOnlineAfterTheConfirmation(): void
    {
        $model = $this->supplierModel('Review publish');
        $template = $this->newTemplate('Casques');
        $elsewhere = $this->newTemplate('Gants');
        $hidden = [
            $this->sheet($model, 'PU-1', SheetStatus::Validated, ['templateId' => $template]),
            $this->sheet($model, 'PU-2', SheetStatus::Validated, ['templateId' => $template]),
            $this->sheet($model, 'PU-3', SheetStatus::Validated, ['templateId' => $template]),
        ];
        $visible = [
            $this->sheet($model, 'PU-4', SheetStatus::Validated, ['templateId' => $template, 'visible' => true]),
            $this->sheet($model, 'PU-5', SheetStatus::Validated, ['templateId' => $template, 'visible' => true]),
        ];
        $imported = $this->sheet($model, 'PU-6', SheetStatus::Imported, ['templateId' => $template]);
        $toReview = $this->sheet($model, 'PU-7', SheetStatus::ToReview, ['templateId' => $template]);
        $gloves = $this->sheet($model, 'PU-8', SheetStatus::Validated, ['templateId' => $elsewhere]);
        $this->loginAs($this->publisher());
        $visibleOf = fn (int $id): int => (int) $this->row('SELECT `visible` AS `value` FROM `product` WHERE `id` = ?', [$id])['value'];

        $this->post($this->action($model, 'publish'), ['template' => (string) $template]);
        self::assertResponseRedirects();
        self::assertSame(['error: Confirmez que les fiches validées passent en ligne'], $this->flashes());
        self::assertSame([0, 0, 0], array_map($visibleOf, $hidden), 'nothing goes online without the confirmation');

        $this->post($this->action($model, 'publish'), ['template' => 'nonsense', 'confirm' => '1']);
        self::assertSame(['error: Choisissez ce qu\'il faut mettre en ligne'], $this->flashes());

        $this->post($this->action($model, 'publish'), ['template' => (string) $template, 'confirm' => '1', 'return_template' => (string) $template]);

        self::assertResponseRedirects($this->url($model, ['template' => $template]));
        self::assertSame(['success: 3 fiches rendues visibles, 2 l\'étaient déjà'], $this->flashes());
        self::assertSame([1, 1, 1, 1, 1], array_map($visibleOf, [...$hidden, ...$visible]));
        self::assertSame(['online', 'online', 'online', 'online', 'online', 'imported', 'to_review', 'validated'], array_map($this->stateOf(...), [...$hidden, ...$visible, $imported, $toReview, $gloves]));
        self::assertSame([0, 0, 0], array_map($visibleOf, [$imported, $toReview, $gloves]), 'the sheets that are not validated, and the other tab, stay offline');

        $this->post($this->action($model, 'publish'), ['template' => 'all', 'confirm' => '1']);
        self::assertSame(['success: 1 fiches rendues visibles, 0 l\'étaient déjà'], $this->flashes());
        self::assertSame(1, $visibleOf($gloves));

        $this->post($this->action($model, 'publish'), ['template' => 'all', 'confirm' => '1']);
        self::assertSame(['warning: Aucune fiche validée à mettre en ligne'], $this->flashes());
    }

    public function testFiveHundredSheetsOfATemplateAreReviewedAndPutOnlineWithoutOpeningASheet(): void
    {
        $model = $this->supplierModel('Review volume');
        $template = $this->newTemplate('Casques');

        for ($index = 1; $index <= 500; ++$index) {
            $this->sheet($model, \sprintf('VOL-%03d', $index), $index <= 12 ? SheetStatus::ToReview : SheetStatus::Imported, ['templateId' => $template, 'title' => 'Sheet '.$index]);
        }

        $this->loginAs($this->publisher());

        $tab = $this->get($this->url($model, ['template' => $template]));
        self::assertSame('500', trim($tab->filter('[data-testid="catalog-assistant-review-tab-count"]')->text()));
        self::assertSame('12', trim($tab->filter('[data-testid="catalog-assistant-review-tab-to-review"]')->text()));

        $pages = 0;

        for ($number = 1; $number <= 10; ++$number) {
            $page = $this->get($this->url($model, ['template' => $template, 'page' => $number]));
            self::assertCount(50, $page->filter('[data-testid="catalog-assistant-review-row"]'), 'page '.$number);
            ++$pages;
        }

        self::assertSame(10, $pages);
        self::assertSame(488, $this->validateAllOf($model, $template));
        self::assertSame(['to_review' => 12, 'validated' => 488], $this->stateCounts($model));

        $this->post($this->action($model, 'validate'), ['product_ids' => array_map(strval(...), $this->idsOf($model, SheetStatus::ToReview))]);
        $this->flashes();
        self::assertSame(['validated' => 500], $this->stateCounts($model));

        $this->post($this->action($model, 'publish'), ['template' => (string) $template, 'confirm' => '1']);

        self::assertSame(['success: 500 fiches rendues visibles, 0 l\'étaient déjà'], $this->flashes());
        self::assertSame(500, (int) $this->row('SELECT COUNT(*) AS `value` FROM `product` p INNER JOIN `catalog_assistant_sheet_state` s ON s.`product_id` = p.`id` WHERE s.`supplier_model_id` = ? AND p.`visible` = 1', [$model])['value']);
        self::assertSame(['online' => 500], $this->stateCounts($model));
    }

    private function validateAllOf(int $model, int $template): int
    {
        $this->post($this->action($model, 'validate-all'), ['template' => (string) $template]);
        $flashes = $this->flashes();
        self::assertCount(1, $flashes);
        self::assertSame(1, preg_match('/^success: (\d+) fiches validées/', $flashes[0], $matches), $flashes[0]);

        return (int) $matches[1];
    }

    /**
     * @return list<int>
     */
    private function idsOf(int $model, SheetStatus $status): array
    {
        return array_map(static fn (array $row): int => (int) $row['product_id'], $this->rows('SELECT `product_id` FROM `catalog_assistant_sheet_state` WHERE `supplier_model_id` = ? AND `state` = ?', [$model, $status->value]));
    }

    /**
     * @param array<string, mixed> $query
     */
    private function url(int $modelId, array $query = []): string
    {
        return '/admin/catalog-assistant/model/'.$modelId.'/review'.([] === $query ? '' : '?'.http_build_query($query));
    }

    private function action(int $modelId, string $action): string
    {
        return '/admin/catalog-assistant/model/'.$modelId.'/review/'.$action;
    }

    /**
     * @param list<int|string> $values
     *
     * @return list<array<string, mixed>>
     */
    private function rows(string $sql, array $values = []): array
    {
        SheetStateTableMap::clearInstancePool();
        ProductTableMap::clearInstancePool();
        $statement = Propel::getConnection()->prepare($sql);
        $statement->execute($values);

        return $statement->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * @param list<int|string> $values
     *
     * @return array<string, mixed>
     */
    private function row(string $sql, array $values = []): array
    {
        return $this->rows($sql, $values)[0] ?? ['value' => null, 'all' => null];
    }

    private function stateOf(int $productId): ?string
    {
        $state = $this->row('SELECT `state` AS `value` FROM `catalog_assistant_sheet_state` WHERE `product_id` = ?', [$productId])['value'];

        return null === $state ? null : (string) $state;
    }

    /**
     * @return array<string, string>
     */
    private function reasonsOf(int $productId): array
    {
        $json = $this->row('SELECT `reasons` AS `value` FROM `catalog_assistant_sheet_state` WHERE `product_id` = ?', [$productId])['value'];

        return null === $json ? [] : json_decode((string) $json, true, 8, \JSON_THROW_ON_ERROR);
    }

    /**
     * The sheets by state, of a model or of the whole table.
     *
     * @return array<string, int>
     */
    private function stateCounts(?int $model = null): array
    {
        $counts = [];

        foreach ($this->rows('SELECT `state`, COUNT(*) AS `total` FROM `catalog_assistant_sheet_state`'.(null === $model ? '' : ' WHERE `supplier_model_id` = '.$model).' GROUP BY `state` ORDER BY `state`') as $row) {
            $counts[(string) $row['state']] = (int) $row['total'];
        }

        ksort($counts);

        return $counts;
    }
}
