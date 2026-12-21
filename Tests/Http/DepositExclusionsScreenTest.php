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

use CatalogAssistant\Admin\Presenter\CategoryChoices;
use CatalogAssistant\Analysis\CategoryPaths;
use CatalogAssistant\Deposit\DepositRepository;
use CatalogAssistant\Model\AnalysisRunQuery;
use CatalogAssistant\Model\Map\AnalysisRunTableMap;
use CatalogAssistant\Model\Map\DepositTableMap;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CatalogAssistant\Tests\Ai\ScriptedGateway;
use Symfony\Component\DomCrawler\Crawler;
use Thelia\Core\Security\AccessManager;
use Thelia\Model\Category;
use Thelia\Model\CategoryQuery;
use Thelia\Model\Lang;

/**
 * The categories a merchant keeps out of the analysis of a new supplier: chosen on the page of the deposit, kept on the
 * deposit, given to the analysis by the worker, and taken over by the model the analysis creates.
 */
final class DepositExclusionsScreenTest extends DepositScreenTestCase
{
    private const UNKNOWN = "Référence;Désignation;Famille;Taille;Prix achat;Marque\nHJ-1-S;Casque jet ABS 1;CASQUES JET;S;40,50;ACME\nHJ-1-M;Casque jet ABS 1;CASQUES JET;M;41,50;ACME\nHJ-2-M;Casque jet ABS 2;CASQUES JET;M;42,50;ACME\n";

    protected function setUp(): void
    {
        parent::setUp();

        $this->loginAs($this->factory->admin());
        $this->createTheShop();
    }

    public function testThePageOffersTheCategoriesOfTheShopAsATreeAndCallsNoAi(): void
    {
        $id = $this->depositFiles(['tarif.csv' => self::UNKNOWN]);

        $page = $this->get('/admin/catalog-assistant/deposit/'.$id);

        self::assertResponseIsSuccessful();
        $choices = $this->choices($page);
        self::assertContains('Casques zz', array_keys($choices));
        self::assertContains('Jet zz', array_keys($choices));
        self::assertContains('Promotions zz', array_keys($choices));
        self::assertSame([], array_filter($choices), 'nothing is checked on a deposit that was never analysed');
        self::assertGreaterThan($this->indent($page, 'Casques zz'), $this->indent($page, 'Jet zz'), 'a category sits under its parent');
        self::assertSame([], $this->gateway->script->requests);
    }

    public function testTwoCategoriesOfTheSameNameAreOneChoiceThatSaysWhatItCovers(): void
    {
        $gloves = CategoryQuery::create()->useCategoryI18nQuery()->filterByTitle('Gants zz')->endUse()->findOne();
        $this->category($gloves->getId(), 'Jet zz');
        $id = $this->depositFiles(['tarif.csv' => self::UNKNOWN]);

        $page = $this->get('/admin/catalog-assistant/deposit/'.$id);
        $names = array_map('mb_strtolower', array_keys($this->choices($page)));
        self::assertSame(1, \count(array_keys($names, 'jet zz', true)), 'one box for the name, not one per branch');
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-deposit-exclusions-shared"]'), 'the box says that it covers several categories');
        self::assertStringContainsString('Casques zz > Jet zz, Gants zz > Jet zz', (string) $page->filter('label[for$="-'.array_search('jet zz', $names, true).'"]')->attr('title'));

        $this->post('/admin/catalog-assistant/deposit/'.$id.'/analyse', ['_token' => $this->token(), 'exclusions_sent' => '1', 'exclusions' => ['Jet zz']]);
        DepositTableMap::clearInstancePool();
        $kept = (new DepositRepository())->find($id)->categoryExclusions;

        self::assertSame(['Jet zz'], $kept);
        self::assertTrue(CategoryPaths::isExcluded('Casques zz > Jet zz', $kept));
        self::assertTrue(CategoryPaths::isExcluded('Gants zz > Jet zz', $kept), 'the name keeps out every category that carries it');

        AnalysisRunQuery::create()->update(['Status' => 'failed', 'Error' => 'x', 'RetryLater' => false]);
        AnalysisRunTableMap::clearInstancePool();
        $page = $this->get('/admin/catalog-assistant/deposit/'.$id);
        self::assertSame(['Jet zz' => 1], array_count_values(array_keys(array_filter($this->choices($page)))), 'what was kept is shown once, checked');
    }

    public function testMoreCategoriesThanAListHoldsAreRefusedNotCut(): void
    {
        $names = $this->manyCategories(CategoryChoices::MAXIMUM_EXCLUSIONS + 1);
        $id = $this->depositFiles(['tarif.csv' => self::UNKNOWN]);

        $this->post('/admin/catalog-assistant/deposit/'.$id.'/analyse', ['_token' => $this->token(), 'exclusions_sent' => '1', 'exclusions' => $names]);
        self::assertResponseRedirects('/admin/catalog-assistant/deposit/'.$id);

        self::assertStringContainsString('At most 100 categories can be kept out of the analysis', $this->client->followRedirect()->filter('[data-testid="bo-flash-error"]')->text());
        self::assertSame(0, AnalysisRunQuery::create()->count(), 'no analysis starts on a list that was cut');
        DepositTableMap::clearInstancePool();
        self::assertSame([], (new DepositRepository())->find($id)->categoryExclusions);

        $this->post('/admin/catalog-assistant/deposit/'.$id.'/analyse', ['_token' => $this->token(), 'exclusions_sent' => '1', 'exclusions' => \array_slice($names, 0, CategoryChoices::MAXIMUM_EXCLUSIONS)]);
        DepositTableMap::clearInstancePool();
        self::assertSame(\array_slice($names, 0, CategoryChoices::MAXIMUM_EXCLUSIONS), (new DepositRepository())->find($id)->categoryExclusions, 'the maximum itself is taken');
    }

    public function testTheChoiceIsKeptOnTheDepositAndReachesTheAnalysisAndTheModelItCreates(): void
    {
        $this->gateway->script = new ScriptedGateway($this->seriesAnswers());
        $id = $this->depositFiles(['tarif.csv' => self::UNKNOWN]);

        $this->post('/admin/catalog-assistant/deposit/'.$id.'/analyse', ['_token' => $this->token(), 'exclusions_sent' => '1', 'exclusions' => ['Promotions zz', 'promotions zz', 'Gants zz', 'Not a category zz']]);
        self::assertResponseRedirects('/admin/catalog-assistant/deposit/'.$id);

        DepositTableMap::clearInstancePool();
        self::assertSame(['Promotions zz', 'Gants zz'], (new DepositRepository())->find($id)->categoryExclusions, 'only the categories of the shop, once each');

        $page = $this->get('/admin/catalog-assistant/deposit/'.$id);
        self::assertSame([], $this->gateway->script->requests, 'the request calls no AI');

        $this->runQueuedAnalysis();

        $settings = array_map(static fn ($content): string => $content->content, $this->gateway->script->requests[0]->untrustedContents);
        self::assertStringContainsString('Promotions zz | Gants zz', implode("\n", $settings), 'the analysis is told what to keep out');

        $page = $this->get('/admin/catalog-assistant/deposit/'.$id);
        self::assertSame('done', $page->filter('[data-testid="catalog-assistant-deposit-analysis-status"]')->attr('data-status'));
        self::assertSame(['Gants zz' => true, 'Promotions zz' => true], array_filter($this->choices($page)), 'the page shows what was chosen');

        $link = (string) $page->filter('[data-testid="catalog-assistant-deposit-series-link"]')->attr('href');
        self::assertSame(1, preg_match('#/series/(\d+)$#', $link, $found));
        $this->answerThePurchasePrice((int) $found[1]);
        $this->post('/admin/catalog-assistant/series/'.$found[1].'/finish', ['_token' => $this->token(), 'accept_unanswered' => '1']);
        $model = (new SupplierModelRepository())->findByName('Tarif supplier');

        self::assertNotNull($model, 'finishing the series saved the model');
        self::assertSame(['Promotions zz', 'Gants zz'], $model->categoryExclusions, 'the model takes the exclusions over');
    }

    public function testAFormWithoutTheChoiceKeepsWhatTheDepositHolds(): void
    {
        $this->gateway->script = new ScriptedGateway([]);
        $id = $this->depositFiles(['tarif.csv' => self::UNKNOWN]);

        $this->post('/admin/catalog-assistant/deposit/'.$id.'/analyse', ['_token' => $this->token(), 'exclusions_sent' => '1', 'exclusions' => ['Promotions zz']]);
        AnalysisRunQuery::create()->update(['Status' => 'failed', 'Error' => 'x', 'RetryLater' => false]);
        AnalysisRunTableMap::clearInstancePool();

        $this->post('/admin/catalog-assistant/deposit/'.$id.'/analyse', ['_token' => $this->token()]);
        DepositTableMap::clearInstancePool();
        self::assertSame(['Promotions zz'], (new DepositRepository())->find($id)->categoryExclusions, 'a form that does not carry the choice changes nothing');

        AnalysisRunQuery::create()->update(['Status' => 'failed', 'Error' => 'x', 'RetryLater' => false]);
        AnalysisRunTableMap::clearInstancePool();
        $this->post('/admin/catalog-assistant/deposit/'.$id.'/analyse', ['_token' => $this->token(), 'exclusions_sent' => '1']);
        DepositTableMap::clearInstancePool();
        self::assertSame([], (new DepositRepository())->find($id)->categoryExclusions, 'a form that carries an empty choice clears it');
    }

    public function testARefusedLaunchChangesNothing(): void
    {
        $id = $this->depositFiles(['tarif.csv' => self::UNKNOWN]);
        $this->post('/admin/catalog-assistant/deposit/'.$id.'/analyse', ['_token' => $this->token(), 'exclusions_sent' => '1', 'exclusions' => ['Promotions zz']]);

        $this->post('/admin/catalog-assistant/deposit/'.$id.'/analyse', ['_token' => $this->token(), 'exclusions_sent' => '1', 'exclusions' => ['Gants zz']]);
        $this->client->followRedirect();

        self::assertStringContainsString('already waiting or running', $this->client->getCrawler()->filter('[data-testid="bo-flash-error"]')->text());
        DepositTableMap::clearInstancePool();
        self::assertSame(['Promotions zz'], (new DepositRepository())->find($id)->categoryExclusions, 'the analysis that waits keeps the choice it was asked with');
    }

    public function testADepositOfAKnownSupplierTakesNoChoice(): void
    {
        $model = $this->savedModel();
        $id = $this->depositFiles(['acme_tarif_1.csv' => "Référence;Désignation\nA-1;Casque\n"], (string) $model->id);

        $page = $this->get('/admin/catalog-assistant/deposit/'.$id);
        self::assertCount(0, $page->filter('[data-testid="catalog-assistant-deposit-exclusions"]'), 'the model holds its own exclusions');

        $this->post('/admin/catalog-assistant/deposit/'.$id.'/analyse', ['_token' => $this->token(), 'exclusions_sent' => '1', 'exclusions' => ['Promotions zz']]);
        DepositTableMap::clearInstancePool();
        self::assertSame([], (new DepositRepository())->find($id)->categoryExclusions);
    }

    public function testTheChoiceIsOfferedOnlyToWhoMayAnalyse(): void
    {
        $id = $this->depositFiles(['tarif.csv' => self::UNKNOWN]);

        $this->loginAs($this->moduleAdmin([AccessManager::VIEW]));
        $page = $this->get('/admin/catalog-assistant/deposit/'.$id);

        self::assertResponseIsSuccessful();
        self::assertCount(0, $page->filter('[data-testid="catalog-assistant-deposit-exclusions"]'));
    }

    public function testTheLaunchStaysGuarded(): void
    {
        $id = $this->depositFiles(['tarif.csv' => self::UNKNOWN]);
        $state = static fn (): array => [AnalysisRunQuery::create()->count(), DepositTableMap::clearInstancePool(), (new DepositRepository())->find($id)->categoryExclusions];

        $this->assertWriteIsGuarded('/admin/catalog-assistant/deposit/'.$id.'/analyse', AccessManager::CREATE, ['exclusions_sent' => '1', 'exclusions' => ['Promotions zz']], $state);
    }

    private function category(int $parent, string $title): void
    {
        (new Category())->setParent($parent)->setVisible(1)->setPosition(1)->setLocale(Lang::getDefaultLanguage()->getLocale())->setTitle($title)->save();
    }

    /**
     * @return list<string> the names of the categories created
     */
    private function manyCategories(int $count): array
    {
        $names = [];

        for ($number = 1; $number <= $count; ++$number) {
            $names[] = 'Many zz '.$number;
            $this->category(0, 'Many zz '.$number);
        }

        return $names;
    }

    /**
     * @return array<string, bool> category name => checked
     */
    private function choices(Crawler $page): array
    {
        $choices = [];

        foreach ($page->filter('[data-testid="catalog-assistant-deposit-exclusions-choice"]') as $input) {
            $choices[(string) $input->getAttribute('value')] = $input->hasAttribute('checked');
        }

        return $choices;
    }

    private function indent(Crawler $page, string $name): float
    {
        foreach ($page->filter('[data-testid="catalog-assistant-deposit-exclusions-choice"]') as $input) {
            if ($input->getAttribute('value') === $name) {
                self::assertSame(1, preg_match('/margin-left: ([\d.]+)rem/', (string) $input->parentNode?->getAttribute('style'), $found));

                return (float) $found[1];
            }
        }

        self::fail('no choice named '.$name);
    }
}
