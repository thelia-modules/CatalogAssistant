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

use CatalogAssistant\Analysis\Proposal;
use CatalogAssistant\Analysis\ProposalKind;
use CatalogAssistant\Analysis\SeriesRepository;
use CatalogAssistant\Model\AnalysisQuestionQuery;
use CatalogAssistant\Model\AnalysisSeriesQuery;
use CatalogAssistant\Model\DepositQuery;
use CatalogAssistant\Model\SupplierModelQuery;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CatalogAssistant\Tests\Ai\ScriptedGateway;
use Symfony\Component\DomCrawler\Crawler;
use Thelia\Core\Security\AccessManager;

final class SeriesScreensTest extends DepositScreenTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->loginAs($this->factory->admin());
        $this->createTheShop();
        $this->gateway->script = new ScriptedGateway([...$this->seriesAnswers(), ...$this->seriesAnswers()]);
    }

    public function testAnUnknownSeriesAndAQuestionOfAnotherSeriesAreNotFound(): void
    {
        $first = $this->analysedSeries();
        $second = ['series' => (new SeriesRepository())->create('Second supplier', 'en_US', null, null, [new Proposal(ProposalKind::Column, 'Other', 'Other', [], ['field' => 'ignore'], [], 0.5, 'Unclear', 1)])];
        $foreign = (int) AnalysisQuestionQuery::create()->filterBySeriesId($second['series'])->findOne()->getId();
        $before = $this->state($second['series']);
        $token = $this->token();

        $this->get('/admin/catalog-assistant/series/999999');
        self::assertResponseStatusCodeSame(404);

        foreach (['answer', 'accept-all', 'finish'] as $action) {
            $this->post('/admin/catalog-assistant/series/999999/'.$action, ['_token' => $token, 'question' => (string) $foreign]);
            self::assertResponseStatusCodeSame(404, $action);
        }

        $this->post('/admin/catalog-assistant/series/'.$first['series'].'/answer', ['_token' => $token, 'question' => (string) $foreign, 'answer' => ['accept' => '1', 'field' => 'ignore']]);
        self::assertResponseStatusCodeSame(404, 'the question belongs to the other series');

        $this->post('/admin/catalog-assistant/series/'.$first['series'].'/answer', ['_token' => $token, 'question' => '999999', 'answer' => ['accept' => '1']]);
        self::assertResponseStatusCodeSame(404);
        self::assertSame($before, $this->state($second['series']), 'nothing was written');
    }

    public function testEveryWriteOfTheSeriesIsGuarded(): void
    {
        $series = $this->analysedSeries()['series'];
        $question = (int) AnalysisQuestionQuery::create()->filterBySeriesId($series)->filterByKind('column')->findOne()->getId();
        $state = fn (): array => $this->state($series);

        $this->assertWriteIsGuarded('/admin/catalog-assistant/series/'.$series.'/answer', AccessManager::CREATE, ['question' => (string) $question, 'answer' => ['field' => 'ignore']], $state);
        $this->assertWriteIsGuarded('/admin/catalog-assistant/series/'.$series.'/accept-all', AccessManager::CREATE, [], $state);
        $this->assertWriteIsGuarded('/admin/catalog-assistant/series/'.$series.'/finish', AccessManager::CREATE, ['accept_unanswered' => '1'], $state);
    }

    public function testTheScreenShowsTheColumnsTheExamplesAndTheQuestions(): void
    {
        $series = $this->analysedSeries()['series'];
        $page = $this->get('/admin/catalog-assistant/series/'.$series);

        self::assertResponseIsSuccessful();
        self::assertSame('open', $page->filter('[data-testid="catalog-assistant-series-status"]')->attr('data-status'));
        self::assertSame('Tarif supplier', $page->filter('[data-testid="catalog-assistant-series-name"]')->text());
        self::assertCount(6, $page->filter('[data-testid="catalog-assistant-series-column"]'));
        self::assertSame(['S', 'M'], $page->filter('[data-testid="catalog-assistant-series-column"]')->eq(3)->filter('[data-testid="catalog-assistant-series-column-examples"] .badge')->each(static fn (Crawler $node): string => trim($node->text())));
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-series-accept-all"]'));
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-series-finish"]'));
        self::assertCount(0, $page->filter('[data-testid="catalog-assistant-series-no-question"]'));
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-series-question"][data-kind="grouping"] [data-testid="catalog-assistant-series-answer"]'));

        $this->loginAs($this->moduleAdmin([AccessManager::VIEW]));
        $page = $this->get('/admin/catalog-assistant/series/'.$series);

        self::assertResponseIsSuccessful();
        self::assertCount(0, $page->filter('[data-testid="catalog-assistant-series-accept-all"]'), 'reading is not answering');
        self::assertCount(0, $page->filter('[data-testid="catalog-assistant-series-finish"]'));
        self::assertCount(0, $page->filter('[data-testid="catalog-assistant-series-answer"]'));
    }

    public function testShowingTheSeriesCallsNoAiAndWritesNothing(): void
    {
        $series = $this->analysedSeries()['series'];
        $requests = \count($this->gateway->script->requests);
        $before = $this->state($series);

        $this->get('/admin/catalog-assistant/series/'.$series);
        $this->get('/admin/catalog-assistant/series/'.$series.'?_token='.$this->token().'&question=1');

        self::assertResponseIsSuccessful();
        self::assertSame($requests, \count($this->gateway->script->requests));
        self::assertSame($before, $this->state($series));
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
    }

    public function testAnAnswerIsWrittenInTheModelAndABadOneIsRefused(): void
    {
        $series = $this->analysedSeries()['series'];
        $seriesUri = '/admin/catalog-assistant/series/'.$series;
        $page = $this->get($seriesUri);
        $question = $page->filter('[data-testid="catalog-assistant-series-question"][data-kind="column"]')->first();
        $id = (string) $question->attr('data-question');
        $open = $page->filter('[data-testid="catalog-assistant-series-question"]')->count();

        $this->post($seriesUri.'/answer', ['_token' => $this->token(), 'question' => $id, 'answer' => ['field' => 'bogus']]);
        $this->client->followRedirect();
        self::assertStringContainsString('This answer cannot be used', $this->client->getCrawler()->filter('[data-testid="bo-flash-error"]')->text());
        self::assertCount($open, $this->client->getCrawler()->filter('[data-testid="catalog-assistant-series-question"]'), 'the question stays open');

        $this->post($seriesUri.'/answer', ['_token' => $this->token(), 'question' => $id, 'answer' => ['field' => 'ignore']]);
        $page = $this->client->followRedirect();
        self::assertStringContainsString('The answer is written in the model', $page->filter('[data-testid="bo-flash-success"]')->text());
        self::assertCount($open - 1, $page->filter('[data-testid="catalog-assistant-series-question"]'));
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-series-answered"]'));
        self::assertSame(1, $page->filter('[data-testid="catalog-assistant-series-column-target"] .text-muted')->count(), 'the column left out reads "Ignored"');

        $this->post($seriesUri.'/answer', ['_token' => $this->token(), 'question' => $id, 'answer' => ['field' => 'ignore']]);
        $this->client->followRedirect();
        self::assertStringContainsString('already answered', $this->client->getCrawler()->filter('[data-testid="bo-flash-error"]')->text());
    }

    public function testASeriesIsFinishedOnlyWhenEveryQuestionIsAnsweredOrTheBoxIsTicked(): void
    {
        ['deposit' => $deposit, 'series' => $series] = $this->analysedSeries();
        $seriesUri = '/admin/catalog-assistant/series/'.$series;
        $models = SupplierModelQuery::create()->count();

        $this->post($seriesUri.'/finish', ['_token' => $this->token()]);
        $this->client->followRedirect();
        self::assertStringContainsString('still open', $this->client->getCrawler()->filter('[data-testid="bo-flash-error"]')->text());
        self::assertSame($models, SupplierModelQuery::create()->count());

        $this->post($seriesUri.'/finish', ['_token' => $this->token(), 'accept_unanswered' => '1']);
        self::assertResponseRedirects('/admin/catalog-assistant/deposit/'.$deposit);
        $model = (new SupplierModelRepository())->findByName('Tarif supplier');
        self::assertNotNull($model, 'the model is saved with the proposed answers');
        self::assertSame($models + 1, SupplierModelQuery::create()->count());
        self::assertSame($model->id, DepositQuery::create()->findPk($deposit)->getSupplierModelId());
        self::assertSame('closed', AnalysisSeriesQuery::create()->findPk($series)->getStatus());

        $page = $this->get($seriesUri);
        self::assertSame('closed', $page->filter('[data-testid="catalog-assistant-series-status"]')->attr('data-status'));
        self::assertCount(0, $page->filter('[data-testid="catalog-assistant-series-finish"]'));

        $this->post($seriesUri.'/finish', ['_token' => $this->token(), 'accept_unanswered' => '1']);
        $this->client->followRedirect();
        self::assertStringContainsString('closed', $this->client->getCrawler()->filter('[data-testid="bo-flash-error"]')->text());
        self::assertSame($models + 1, SupplierModelQuery::create()->count(), 'a closed series saves nothing twice');
    }

    /**
     * @return array<string, mixed>
     */
    private function state(int $series): array
    {
        return [
            'series' => AnalysisSeriesQuery::create()->select(['Status', 'ProposedModel'])->findPk($series),
            'questions' => AnalysisQuestionQuery::create()->filterBySeriesId($series)->select(['Id', 'Status', 'GivenAnswer'])->orderById()->find()->toArray(),
            'models' => SupplierModelQuery::create()->count(),
        ];
    }
}
