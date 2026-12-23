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
use CatalogAssistant\Model\AnalysisRun;
use CatalogAssistant\Model\AnalysisRunQuery;
use CatalogAssistant\Model\AnalysisSeriesQuery;
use CatalogAssistant\Model\DepositQuery;
use CatalogAssistant\Model\SupplierModelQuery;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CatalogAssistant\Tests\Ai\ScriptedGateway;
use Propel\Runtime\ActiveQuery\Criteria;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Core\Security\AccessManager;
use Thelia\Model\LangQuery;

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
        self::assertStringContainsString('(French)', $page->filter('[data-testid="catalog-assistant-series-column"]')->eq(1)->filter('[data-testid="catalog-assistant-series-column-target"]')->text(), 'the language of a text column is named, not coded');
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-series-accept-all"]'));
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-series-finish"]'));
        self::assertCount(0, $page->filter('[data-testid="catalog-assistant-series-no-question"]'));
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-series-question"][data-state="current"][data-kind="column"] [data-testid="catalog-assistant-series-choice"]')->first(), 'the purchase price is asked first');
        self::assertCount(0, $page->filter('[data-state="current"] [data-testid="catalog-assistant-series-choice"][data-proposed="1"]'), 'with no proposed answer to take');
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-series-question"][data-kind="grouping"]'));

        $this->loginAs($this->moduleAdmin([AccessManager::VIEW]));
        $page = $this->get('/admin/catalog-assistant/series/'.$series);

        self::assertResponseIsSuccessful();
        self::assertCount(0, $page->filter('[data-testid="catalog-assistant-series-accept-all"]'), 'reading is not answering');
        self::assertCount(0, $page->filter('[data-testid="catalog-assistant-series-finish"]'));
        self::assertCount(0, $page->filter('[data-testid="catalog-assistant-series-answer"]'));
        self::assertCount(0, $page->filter('[data-testid="catalog-assistant-series-choice"]'), 'no button of answer for a reader');
        self::assertCount(1, $page->filter('[data-state="current"]'), 'the thread is still read');
    }

    public function testWhatIsCreatedWithoutAQuestionIsListedBeforeTheImport(): void
    {
        $series = $this->analysedSeries()['series'];

        self::assertCount(0, $this->get('/admin/catalog-assistant/series/'.$series)->filter('[data-testid="catalog-assistant-creations"]'), 'nothing was created without a question');

        $items = [['kind' => 'value', 'name' => 'Extra large', 'column' => 'Taille', 'attribute' => 'Size', 'rows' => 3], ['kind' => 'category', 'name' => 'Helmets > Trial', 'column' => 'Famille', 'attribute' => null, 'rows' => 12]];
        $run = AnalysisRunQuery::create()->filterBySeriesId($series)->findOne();
        $run->setOutcome(json_encode(['seriesId' => $series, 'creations' => $items, 'creationsTotal' => 140], \JSON_THROW_ON_ERROR))->save();

        $page = $this->get('/admin/catalog-assistant/series/'.$series);
        $lines = $page->filter('[data-testid="catalog-assistant-creation"]')->each(static fn (Crawler $node): string => preg_replace('/\s+/', ' ', trim($node->text())) ?? '');

        self::assertSame(['Value "Extra large" of the attribute "Size" Taille 3', 'Category "Helmets > Trial" Famille 12'], $lines);
        self::assertStringContainsString('140', $page->filter('[data-testid="catalog-assistant-creations-title"]')->text());
        self::assertStringContainsString('138', $page->filter('[data-testid="catalog-assistant-creations-more"]')->text());

        $deposit = $this->get('/admin/catalog-assistant/deposit/'.$run->getDepositId());
        self::assertCount(2, $deposit->filter('[data-testid="catalog-assistant-creation"]'), 'the page the import starts from tells it too');
    }

    public function testTheThreadOpensWithTheAssistantThenTheCurrentQuestionThenTheNextOnes(): void
    {
        $series = $this->analysedSeries()['series'];
        $total = AnalysisQuestionQuery::create()->filterBySeriesId($series)->count();
        $page = $this->get('/admin/catalog-assistant/series/'.$series);

        self::assertGreaterThanOrEqual(3, $total);
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-series-opening"]'));
        self::assertStringContainsString((string) $total, $page->filter('[data-testid="catalog-assistant-series-opening-questions"]')->text());
        self::assertStringContainsString('1 file', $page->filter('[data-testid="catalog-assistant-series-opening-files"]')->text());
        self::assertCount(1, $page->filter('[data-state="current"]'), 'one question is asked at a time');
        self::assertCount($total - 1, $page->filter('[data-state="next"]'));
        self::assertCount(0, $page->filter('[data-testid="catalog-assistant-series-answered"]'), 'nothing is answered yet');
        self::assertSame('Question 1/'.$total, trim($page->filter('[data-state="current"] [data-testid="catalog-assistant-series-number"]')->text()));
        self::assertGreaterThanOrEqual(1, $page->filter('[data-state="current"] [data-testid="catalog-assistant-series-choice"]')->count());
        self::assertCount(0, $page->filter('[data-state="current"] [data-testid="catalog-assistant-series-proposed"]'), 'the purchase price, asked first, proposes nothing to take');
        self::assertCount(0, $page->filter('[data-state="next"] button'), 'the next questions are only read');
        self::assertCount(1, $page->filter('[data-state="current"] [data-testid="catalog-assistant-series-certainty"] [role="progressbar"]'));
        self::assertSame('0', $page->filter('[data-testid="catalog-assistant-series-progress"] [role="progressbar"]')->first()->attr('aria-valuenow'));
        self::assertStringContainsString('0 answer(s) out of '.$total, $page->filter('[data-testid="catalog-assistant-series-progress-text"]')->text());
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-series-free"]'), 'the page says no answer calls the AI');
        self::assertCount(1, $page->filter('#series-current-question[tabindex="-1"]'), 'the focus can be moved to the question');
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-series-thread"] [aria-live="polite"]'));

        $this->answerThePurchasePrice($series);
        $page = $this->get('/admin/catalog-assistant/series/'.$series);
        self::assertCount(1, $page->filter('[data-state="current"] [data-testid="catalog-assistant-series-proposed"]'), 'one answer is marked as the proposed one');
    }

    public function testAButtonAnswersWithTheProposalOfTheQuestionAndTheThreadMovesOn(): void
    {
        $series = $this->analysedSeries()['series'];
        $uri = '/admin/catalog-assistant/series/'.$series;
        // The purchase price is asked first and proposes nothing to take with a button; a grouping is taken with "yes"
        $this->answerThePurchasePrice($series);

        foreach ((new SeriesRepository())->find($series)->openQuestions() as $question) {
            if (ProposalKind::Column !== $question->proposal->kind) {
                $this->post($uri.'/answer', ['_token' => $this->token(), 'question' => (string) $question->id, 'choice' => 'yes']);
            }
        }

        $done = AnalysisQuestionQuery::create()->filterBySeriesId($series)->filterByStatus('answered')->count();
        $total = AnalysisQuestionQuery::create()->filterBySeriesId($series)->count();
        $page = $this->get($uri);
        $first = (string) $page->filter('[data-state="current"]')->attr('data-question');
        $second = (string) $page->filter('[data-state="next"]')->first()->attr('data-question');
        $button = $page->filter('[data-state="current"] [data-testid="catalog-assistant-series-choice"][data-proposed="1"]');
        $form = $page->filter('[data-state="current"] form[data-testid="catalog-assistant-series-choices-form"]');
        $before = AnalysisQuestionQuery::create()->findPk((int) $first)->getProposal();

        self::assertSame('proposed', $button->attr('value'));
        self::assertSame($form->attr('id'), $button->attr('form'), 'the button belongs to the form that holds the token');

        // The form posts the button the way a browser does: the name of the button and its value, nothing else of the answer.
        $this->post($uri.'/answer', ['_token' => $this->token(), 'question' => $first, 'choice' => 'proposed']);
        self::assertResponseRedirects($uri.'#series-current-question');
        $page = $this->client->followRedirect();

        self::assertSame($second, $page->filter('[data-state="current"]')->attr('data-question'), 'the next question is the current one');
        self::assertCount($total - $done - 2, $page->filter('[data-state="next"]'));
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-series-answered-question"][data-question="'.$first.'"]'));
        self::assertNotSame('', trim($page->filter('[data-testid="catalog-assistant-series-given"][data-question="'.$first.'"]')->text()), 'the answer is written in clear');
        self::assertStringNotContainsString('Other:', $page->filter('[data-testid="catalog-assistant-series-given"][data-question="'.$first.'"]')->text(), 'the proposed answer is not an "other" answer');
        self::assertStringContainsString(($done + 1).' answer(s) out of '.$total, $page->filter('[data-testid="catalog-assistant-series-progress-text"]')->text());
        self::assertSame($before, AnalysisQuestionQuery::create()->findPk((int) $first)->getProposal(), 'the proposal is kept as it was');
        self::assertSame('answered', AnalysisQuestionQuery::create()->findPk((int) $first)->getStatus());
    }

    public function testAButtonThePageMadeUpIsRefusedAndTheQuestionStaysOpen(): void
    {
        $series = $this->analysedSeries()['series'];
        $uri = '/admin/catalog-assistant/series/'.$series;
        $first = (string) $this->get($uri)->filter('[data-state="current"]')->attr('data-question');
        $before = $this->state($series);

        foreach (['choice-99', 'yes-and-more', '', 'proposed '] as $choice) {
            $this->post($uri.'/answer', ['_token' => $this->token(), 'question' => $first, 'choice' => $choice]);
            $page = $this->client->followRedirect();
            self::assertStringContainsString('This answer cannot be used', $page->filter('[data-testid="bo-flash-error"]')->text(), $choice);
        }

        self::assertSame($before, $this->state($series), 'nothing was written');

        $this->post($uri.'/answer', ['question' => $first, 'choice' => 'proposed']);
        $this->client->followRedirect();
        self::assertStringContainsString('security token', $this->client->getCrawler()->filter('[data-testid="bo-flash-error"]')->text());
        self::assertSame($before, $this->state($series), 'a button without the token writes nothing');
    }

    public function testTheOtherAnswerOpensTheFreeFieldOfTheKindOfTheQuestionAndIsToldAsAnOtherAnswer(): void
    {
        ['series' => $series] = $this->analysedSeries();
        $uri = '/admin/catalog-assistant/series/'.$series;
        (new SeriesRepository())->append($series, [new Proposal(ProposalKind::Family, 'HELMETS', 'Famille', ['%value%' => 'HELMETS', '%category%' => 'Helmets > Jet'], ['category' => 'Helmets > Jet'], ['Helmets', 'Helmets > Full face'], 0.3, 'No category looks like it.', 9, true)]);
        $family = AnalysisQuestionQuery::create()->filterBySeriesId($series)->filterByKind('family')->findOne();

        // Answer everything before it, so that the family is the current question.
        foreach (AnalysisQuestionQuery::create()->filterBySeriesId($series)->filterByStatus('open')->filterById($family->getId(), Criteria::NOT_EQUAL)->find() as $other) {
            $this->post($uri.'/answer', ['_token' => $this->token(), 'question' => (string) $other->getId(), 'choice' => str_contains((string) $other->getProposal(), '"purchasePrice":true') ? 'as-is' : 'proposed']);
        }

        $page = $this->get($uri);
        $current = $page->filter('[data-state="current"]');

        self::assertSame((string) $family->getId(), $current->attr('data-question'));
        self::assertCount(1, $current->filter('[data-testid="catalog-assistant-series-creates"]'), 'a creation says so');
        self::assertSame(['proposed', 'choice-0', 'choice-1'], $current->filter('[data-testid="catalog-assistant-series-choice"]')->each(static fn (Crawler $node): string => (string) $node->attr('data-choice')));
        self::assertCount(1, $current->filter('details[data-testid="catalog-assistant-series-other"] input[name="answer[category]"]'), 'the free field is a category path');
        self::assertCount(0, $current->filter('details[data-testid="catalog-assistant-series-other"][open]'), 'closed until it is asked for');
        self::assertStringContainsString('Why I ask the question', $current->text());

        $this->post($uri.'/answer', ['_token' => $this->token(), 'question' => (string) $family->getId(), 'answer' => ['category' => 'Visors > Pivot']]);
        $page = $this->client->followRedirect();

        self::assertStringContainsString('Other:', $page->filter('[data-testid="catalog-assistant-series-given"][data-question="'.$family->getId().'"]')->text());
        self::assertStringContainsString('Visors > Pivot', $page->filter('[data-testid="catalog-assistant-series-given"][data-question="'.$family->getId().'"]')->text());
        self::assertCount(0, $page->filter('[data-state="current"]'), 'nothing is asked any more');
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-series-no-question"]'));
    }

    public function testAValueTheAiDidNotAnswerIsAskedWithoutAnyProposalAndKeepsTheSeriesOpen(): void
    {
        ['series' => $series] = $this->analysedSeries();
        $uri = '/admin/catalog-assistant/series/'.$series;

        foreach (AnalysisQuestionQuery::create()->filterBySeriesId($series)->filterByStatus('open')->find() as $other) {
            $this->post($uri.'/answer', ['_token' => $this->token(), 'question' => (string) $other->getId(), 'choice' => str_contains((string) $other->getProposal(), '"purchasePrice":true') ? 'as-is' : 'proposed']);
        }

        (new SeriesRepository())->append($series, [new Proposal(ProposalKind::Family, 'HELMETS', 'Famille', ['%value%' => 'HELMETS'], ['category' => ''], [], 0.0, Proposal::UNANSWERED_REASON, 9, false, [Proposal::UNANSWERED => true])]);

        $current = $this->get($uri)->filter('[data-state="current"]');

        self::assertStringContainsString('In which category does the family "HELMETS" go?', $current->text());
        self::assertStringContainsString('The AI gave no usable answer for this value.', $current->text());
        self::assertCount(0, $current->filter('[data-testid="catalog-assistant-series-choice"]'), 'nothing is proposed');
        self::assertCount(0, $current->filter('[data-testid="catalog-assistant-series-certainty"]'));
        self::assertCount(1, $current->filter('details[data-testid="catalog-assistant-series-other"][open] input[name="answer[category]"]'));

        $this->post($uri.'/finish', ['_token' => $this->token(), 'accept_unanswered' => '1']);
        $page = $this->client->followRedirect();

        self::assertStringContainsString('the AI gave no usable answer for wait for yours', $page->filter('[data-testid="bo-flash-error"]')->text());
        self::assertCount(1, $page->filter('[data-state="current"]'));
    }

    public function testTheFreeAnswerSuggestsWhatTheShopHoldsAndSaysWhatAnUnknownTextCreates(): void
    {
        ['series' => $series] = $this->analysedSeries();
        $uri = '/admin/catalog-assistant/series/'.$series;

        foreach (AnalysisQuestionQuery::create()->filterBySeriesId($series)->filterByStatus('open')->find() as $other) {
            $this->post($uri.'/answer', ['_token' => $this->token(), 'question' => (string) $other->getId(), 'choice' => str_contains((string) $other->getProposal(), '"purchasePrice":true') ? 'as-is' : 'proposed']);
        }

        // The column is the attribute of the shop the appended value belongs to
        $repository = new SeriesRepository();
        $model = $repository->find($series)->proposedModel;
        $model['profile']['columns']['Taille'] = ['field' => 'attribute', 'name' => 'Taille zz'];
        $repository->updateProposedModel($series, SupplierModelDefinition::fromArray($model));

        (new SeriesRepository())->append($series, [
            new Proposal(ProposalKind::Family, 'HELMETS', 'Famille', ['%value%' => 'HELMETS'], ['category' => ''], [], 0.0, Proposal::UNANSWERED_REASON, 9, false, [Proposal::UNANSWERED => true]),
            new Proposal(ProposalKind::AttributeValue, 'XXL', 'Taille', ['%value%' => 'XXL', '%attribute%' => 'Taille zz'], ['value' => ''], ['XXL'], 0.0, Proposal::UNANSWERED_REASON, 1, false, [Proposal::UNANSWERED => true, 'attribute' => 'Taille zz']),
        ]);
        $listed = static fn (Crawler $page): array => $page->filter('datalist#'.$page->filter('[data-state="current"] input[list]')->attr('list').' option')->each(static fn (Crawler $option): string => (string) $option->attr('value'));

        $page = $this->get($uri);
        $current = $page->filter('[data-state="current"]');

        self::assertContains('Casques zz > Jet zz', $listed($page));
        self::assertCount(2, $page->filter('datalist'), 'one list for the categories, one for the attribute');
        self::assertStringContainsString('creates a new category', $current->filter('[data-testid="catalog-assistant-series-category-help"]')->text());

        $this->post($uri.'/answer', ['_token' => $this->token(), 'question' => (string) $current->attr('data-question'), 'answer' => ['category' => 'Casques zz']]);
        $page = $this->get($uri);
        $current = $page->filter('[data-state="current"]');

        self::assertEqualsCanonicalizing(['S', 'M', 'L', '2XL zz'], $listed($page));
        self::assertStringContainsString('is created at import', $current->filter('[data-testid="catalog-assistant-series-value-help"]')->text());
    }

    public function testTheDepositSaysThatANewAnalysisIsBilledForWhatTheAiLeft(): void
    {
        ['series' => $series, 'deposit' => $deposit] = $this->analysedSeries();
        $uri = '/admin/catalog-assistant/deposit/'.$deposit;

        $page = $this->get($uri);

        self::assertCount(0, $page->filter('[data-testid="catalog-assistant-deposit-asked-again"], [data-testid="catalog-assistant-deposit-unmatched-values"]'));

        (new SeriesRepository())->append($series, [new Proposal(ProposalKind::Family, 'HELMETS', 'Famille', ['%value%' => 'HELMETS'], ['category' => ''], [], 0.0, Proposal::UNANSWERED_REASON, 9, false, [Proposal::UNANSWERED => true])]);
        $run = AnalysisRunQuery::create()->filterByDepositId($deposit)->findOne();
        $run->setOutcome((string) json_encode(['unmatchedValues' => 7] + json_decode((string) $run->getOutcome(), true)))->save();

        $page = $this->get($uri);

        self::assertStringContainsString('about the 1 value(s) it gave no usable answer for: this call is billed', $page->filter('[data-testid="catalog-assistant-deposit-asked-again"]')->text());
        self::assertStringContainsString('7 value(s) were left without a match', $page->filter('[data-testid="catalog-assistant-deposit-unmatched-values"]')->text());
    }

    public function testALongSeriesAnnouncesTheNextQuestionsOnlyAndCountsTheOthers(): void
    {
        ['series' => $series] = $this->analysedSeries();
        $repository = new SeriesRepository();
        $repository->append($series, array_map(static fn (int $number): Proposal => new Proposal(ProposalKind::Family, 'LOST '.$number, 'Famille', ['%value%' => 'LOST '.$number], ['category' => ''], [], 0.0, Proposal::UNANSWERED_REASON, 0, false, [Proposal::UNANSWERED => true]), range(1, 30)));
        $open = \count($repository->find($series)->openQuestions());

        $page = $this->get('/admin/catalog-assistant/series/'.$series);

        self::assertCount(20, $page->filter('[data-state="next"]'));
        self::assertStringContainsString(($open - 21).' more question(s) follow', $page->filter('[data-testid="catalog-assistant-series-more"]')->text());
    }

    public function testTheBoxThatTakesTheProposedAnswersSaysHowManyCategoriesAreNotSureOrNew(): void
    {
        ['series' => $series] = $this->analysedSeries();
        $uri = '/admin/catalog-assistant/series/'.$series;

        $announced = fn (): string => $this->get($uri)->filter('[data-testid="catalog-assistant-series-unanswered-doubtful"]')->text();

        self::assertStringContainsString('would create, accepted this way: 1.', $announced(), 'the default category of the analysis is not in the shop, however sure the AI is');

        (new SeriesRepository())->append($series, [
            ...array_map(static fn (int $number): Proposal => new Proposal(ProposalKind::Family, 'DOUBT '.$number, 'Famille', ['%value%' => 'DOUBT '.$number, '%category%' => 'Casques zz'], ['category' => 'Casques zz'], [], 0.3, 'Unsure', 1), range(1, 7)),
            new Proposal(ProposalKind::Family, 'SURE', 'Famille', ['%value%' => 'SURE', '%category%' => 'Casques zz'], ['category' => 'Casques zz'], [], 0.95, 'Sure', 1),
            new Proposal(ProposalKind::Family, 'NEW', 'Famille', ['%value%' => 'NEW', '%category%' => 'Casques zz > Trial zz'], ['category' => 'Casques zz > Trial zz'], [], 0.95, 'New department', 1, true),
        ]);

        self::assertStringContainsString('would create, accepted this way: 9.', $announced(), 'seven unsure and one to create more, not the sure one');
    }

    public function testTheDepositOfAKnownSupplierSaysHowManyQuestionsHoldTheImportBackAndWhere(): void
    {
        $model = $this->savedModel();
        $deposit = $this->depositFiles(['acme_tarif_2026.csv' => "Référence;Désignation;Famille\nHJ-1-S;Casque;CASQUES JET\n"], (string) $model->id);
        $uri = '/admin/catalog-assistant/deposit/'.$deposit;

        self::assertCount(0, $this->get($uri)->filter('[data-testid="catalog-assistant-deposit-blocking-questions"]'));

        $family = static fn (string $subject): Proposal => new Proposal(ProposalKind::Family, $subject, 'Famille', ['%value%' => $subject, '%category%' => 'Casques zz'], ['category' => 'Casques zz'], [], 0.3, 'Unsure', 1);
        $repository = new SeriesRepository();
        $first = $repository->create('Acme', 'en_US', $model->id, null, [$family('ONE'), $family('TWO')]);
        $second = $repository->create('Acme', 'en_US', $model->id, null, [$family('THREE')]);
        $page = $this->get($uri);

        self::assertStringContainsString('3 question(s)', $page->filter('[data-testid="catalog-assistant-deposit-blocking-questions"]')->text());
        self::assertSame(
            ['/admin/catalog-assistant/series/'.$first => 'Answer the questions (2)', '/admin/catalog-assistant/series/'.$second => 'Answer the questions (1)'],
            array_combine(
                $page->filter('[data-testid="catalog-assistant-deposit-blocking-series"]')->each(static fn (Crawler $node): string => (string) $node->attr('href')),
                $page->filter('[data-testid="catalog-assistant-deposit-blocking-series"]')->each(static fn (Crawler $node): string => trim($node->text())),
            ),
        );
    }

    public function testTheDepositNoLongerSaysThereAreQuestionsOnceNoneWaits(): void
    {
        ['deposit' => $deposit, 'series' => $series] = $this->analysedSeries();
        $state = fn (): string => $this->get('/admin/catalog-assistant/deposit/'.$deposit)->filter('[data-testid="catalog-assistant-deposit-series-state"]')->text();

        self::assertStringContainsString('The analysis has questions for you.', $state());

        $this->answerThePurchasePrice($series);
        $repository = new SeriesRepository();

        foreach ($repository->find($series)->openQuestions() as $question) {
            $choice = \in_array($question->proposal->kind, [ProposalKind::Grouping, ProposalKind::Rule, ProposalKind::SkippedLine], true) ? 'yes' : 'proposed';
            $this->post('/admin/catalog-assistant/series/'.$series.'/answer', ['_token' => $this->token(), 'question' => (string) $question->id, 'choice' => $choice]);
        }

        self::assertStringContainsString('finish the series', $state(), 'the model of a new supplier is not saved yet');
        self::assertStringNotContainsString('has questions', $state());

        $this->post('/admin/catalog-assistant/series/'.$series.'/finish', ['_token' => $this->token()]);

        self::assertStringContainsString('No question of this analysis waits for you.', $state());
    }

    public function testTheDepositSaysWhatBecomesOfTheValuesBeyondTheBounds(): void
    {
        ['deposit' => $deposit] = $this->analysedSeries();
        $uri = '/admin/catalog-assistant/deposit/'.$deposit;

        self::assertCount(0, $this->get($uri)->filter('[data-testid="catalog-assistant-deposit-beyond-bounds"]'));

        $run = AnalysisRunQuery::create()->filterByDepositId($deposit)->findOne();
        $run->setOutcome((string) json_encode(['deferredValues' => 4, 'deferredReferences' => 1, 'unmatchedValues' => 2] + json_decode((string) $run->getOutcome(), true)))->save();

        self::assertStringContainsString('3 value(s) or product(s) are beyond the limits', $this->get($uri)->filter('[data-testid="catalog-assistant-deposit-beyond-bounds"]')->text());
    }

    public function testTheMerchantAnswersHimselfFromTheDepositPageWithoutAnyAiCall(): void
    {
        $this->createTheShop();
        $model = $this->savedModel();
        $repository = new SupplierModelRepository();
        $repository->save($repository->find((int) $model->id)->withUnmatched([['kind' => 'family', 'column' => 'Famille', 'value' => 'GANTS HIVER', 'attribute' => null]]));
        $deposit = $this->depositFiles(['acme_tarif_2026.csv' => "REF;Désignation;Famille\nCA-1;Gants;GANTS HIVER\n"], (string) $model->id);
        $uri = '/admin/catalog-assistant/deposit/'.$deposit;
        $state = static fn (): array => [AnalysisSeriesQuery::create()->count(), $repository->find((int) $model->id)->unmatched];

        self::assertStringContainsString('1 value(s) were left without a match', $this->get($uri)->filter('[data-testid="catalog-assistant-deposit-unmatched-values"]')->text());
        $this->assertWriteIsGuarded($uri.'/answer-myself', 'CREATE', [], $state);

        $this->post($uri.'/answer-myself', ['_token' => $this->token()]);

        self::assertSame([], $repository->find((int) $model->id)->unmatched);

        $page = $this->get($uri);
        self::assertCount(0, $page->filter('[data-testid="catalog-assistant-deposit-unmatched-values"]'));
        $link = (string) $page->filter('[data-testid="catalog-assistant-deposit-waiting-series"]')->attr('href');

        $series = $this->get($link);
        self::assertStringContainsString('GANTS HIVER', $series->filter('[data-state="current"]')->text());
        self::assertCount(0, $series->filter('[data-testid="catalog-assistant-series-rows"]'), 'no count of lines is made up');
    }

    public function testASeriesAskedFromTheDepositPageLeadsBackToItsDeposit(): void
    {
        $this->createTheShop();
        $model = $this->savedModel();
        $repository = new SupplierModelRepository();
        $repository->save($repository->find((int) $model->id)->withUnmatched([['kind' => 'family', 'column' => 'Famille', 'value' => 'GANTS HIVER', 'attribute' => null]]));
        $deposit = $this->depositFiles(['acme_tarif_2026.csv' => "REF;Désignation;Famille\nCA-1;Gants;GANTS HIVER\n"], (string) $model->id);
        (new AnalysisRun())->setDepositId($deposit)->setStatus('done')->setLocale('fr_FR')->setRetryLater(false)->setOutcome('{"status":"recognized","unmatchedValues":1}')->save();

        $this->post('/admin/catalog-assistant/deposit/'.$deposit.'/answer-myself', ['_token' => $this->token()]);
        $series = (int) AnalysisSeriesQuery::create()->findOne()->getId();
        $question = AnalysisQuestionQuery::create()->filterBySeriesId($series)->findOne();
        $this->post('/admin/catalog-assistant/series/'.$series.'/answer', ['_token' => $this->token(), 'question' => (string) $question->getId(), 'answer' => ['category' => 'Gants zz']]);
        $this->post('/admin/catalog-assistant/series/'.$series.'/finish', ['_token' => $this->token()]);

        self::assertStringEndsWith('/admin/catalog-assistant/deposit/'.$deposit, (string) $this->client->getResponse()->headers->get('Location'));
    }

    public function testTheDepositCountsNoValueWhoseColumnWasCorrected(): void
    {
        $this->createTheShop();
        $model = $this->savedModel();
        $repository = new SupplierModelRepository();
        $saved = $repository->find((int) $model->id)->withUnmatched([['kind' => 'family', 'column' => 'Famille', 'value' => 'GANTS HIVER', 'attribute' => null]]);
        $profile = $saved->profile;
        $profile['columns']['Famille'] = ['field' => 'feature', 'name' => 'Famille'];
        $repository->save($saved->withChanges(['profile' => $profile]));
        $deposit = $this->depositFiles(['acme_tarif_2026.csv' => "REF;Désignation;Famille\nCA-1;Gants;GANTS HIVER\n"], (string) $model->id);

        self::assertCount(0, $this->get('/admin/catalog-assistant/deposit/'.$deposit)->filter('[data-testid="catalog-assistant-deposit-unmatched-values"]'));
    }

    public function testAnotherAnswerOfTheListIsTakenByItsPlaceInTheChoicesOfTheQuestion(): void
    {
        ['series' => $series] = $this->analysedSeries();
        $uri = '/admin/catalog-assistant/series/'.$series;
        (new SeriesRepository())->append($series, [new Proposal(ProposalKind::Family, 'HELMETS', 'Famille', ['%value%' => 'HELMETS', '%category%' => 'Helmets > Jet'], ['category' => 'Helmets > Jet'], ['Helmets', 'Helmets > Full face'], 0.3, 'No category looks like it.', 9, true)]);
        $family = AnalysisQuestionQuery::create()->filterBySeriesId($series)->filterByKind('family')->findOne();

        $this->post($uri.'/answer', ['_token' => $this->token(), 'question' => (string) $family->getId(), 'choice' => 'choice-1']);
        $page = $this->client->followRedirect();

        self::assertSame(['category' => 'Helmets > Full face'], json_decode((string) AnalysisQuestionQuery::create()->findPk($family->getId())->getGivenAnswer(), true));
        self::assertStringContainsString('Helmets > Full face', $page->filter('[data-testid="catalog-assistant-series-given"][data-question="'.$family->getId().'"]')->text());
        self::assertStringNotContainsString('Other:', $page->filter('[data-testid="catalog-assistant-series-given"][data-question="'.$family->getId().'"]')->text(), 'a listed answer is not an other answer');
    }

    public function testAClosedSeriesKeepsItsThreadWithoutAnyButton(): void
    {
        ['series' => $series] = $this->analysedSeries();
        $uri = '/admin/catalog-assistant/series/'.$series;
        $this->answerThePurchasePrice($series);
        $this->post($uri.'/finish', ['_token' => $this->token(), 'accept_unanswered' => '1']);
        $page = $this->get($uri);

        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-series-opening"]'));
        self::assertCount(0, $page->filter('[data-state="current"], [data-testid="catalog-assistant-series-choice"], [data-testid="catalog-assistant-series-finish"]'));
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

        $this->post($seriesUri.'/finish', ['_token' => $this->token(), 'accept_unanswered' => '1']);
        $this->client->followRedirect();
        self::assertStringContainsString('purchase price', $this->client->getCrawler()->filter('[data-testid="bo-flash-error"]')->text(), 'the box never answers the question of a purchase price');
        self::assertSame($models, SupplierModelQuery::create()->count());

        $this->answerThePurchasePrice($series);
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

    public function testTheChangeLinkIsOnTheAnswersThatCanBeChangedOnly(): void
    {
        ['series' => $series, 'questions' => $questions] = $this->revisableSeries();
        $uri = '/admin/catalog-assistant/series/'.$series;

        self::assertCount(0, $this->get($uri)->filter('[data-testid="catalog-assistant-series-revise"]'), 'a question not answered has nothing to change');

        foreach ($questions as $id) {
            $this->post($uri.'/answer', ['_token' => $this->token(), 'question' => (string) $id, 'choice' => 'proposed']);
        }

        $page = $this->get($uri);
        $link = static fn (int $id): Crawler => $page->filter('[data-testid="catalog-assistant-series-given"][data-question="'.$id.'"] [data-testid="catalog-assistant-series-revise"]');

        foreach (['column', 'family', 'reference'] as $kind) {
            $id = $questions[$kind];

            self::assertCount(1, $link($id), $kind.' answers can be changed');
            self::assertSame($uri.'?revise='.$id.'#series-revising-question', $link($id)->attr('href'));
            self::assertSame('change', trim($link($id)->text()));
            self::assertStringContainsString('Change the answer to question', (string) $link($id)->attr('aria-label'));
        }

        foreach (['grouping', 'rule'] as $kind) {
            self::assertCount(1, $page->filter('[data-testid="catalog-assistant-series-given"][data-question="'.$questions[$kind].'"]'), $kind.' is answered');
            self::assertCount(0, $link($questions[$kind]), $kind.' answers leave a trace in the model: no link');
        }

        self::assertCount(3, $page->filter('[data-testid="catalog-assistant-series-revise"]'));

        $this->loginAs($this->moduleAdmin([AccessManager::VIEW]));
        self::assertCount(0, $this->get($uri)->filter('[data-testid="catalog-assistant-series-revise"]'), 'a reader changes nothing');

        $this->loginAs($this->factory->admin());
        $this->post($uri.'/finish', ['_token' => $this->token(), 'accept_unanswered' => '1']);
        $page = $this->get($uri);

        self::assertSame('closed', $page->filter('[data-testid="catalog-assistant-series-status"]')->attr('data-status'));
        self::assertCount(0, $page->filter('[data-testid="catalog-assistant-series-revise"]'), 'a finished series is not changed');
    }

    public function testTheChangeLinkReopensTheQuestionInTheThreadAndOnlyThatOne(): void
    {
        ['series' => $series, 'questions' => $questions] = $this->revisableSeries();
        $uri = '/admin/catalog-assistant/series/'.$series;

        foreach ([$questions['column'], $questions['grouping']] as $id) {
            $this->post($uri.'/answer', ['_token' => $this->token(), 'question' => (string) $id, 'choice' => 'proposed']);
        }

        $page = $this->get($uri.'?revise='.$questions['column']);
        $revising = $page->filter('[data-state="revising"]');

        self::assertCount(1, $revising);
        self::assertSame((string) $questions['column'], $revising->attr('data-question'));
        self::assertCount(1, $revising->filter('#series-revising-question[tabindex="-1"]'));
        self::assertCount(1, $revising->filter('[data-testid="catalog-assistant-series-revising-badge"]'));
        self::assertSame(['proposed', 'ignore'], $revising->filter('[data-testid="catalog-assistant-series-choice"]')->each(static fn (Crawler $node): string => (string) $node->attr('data-choice')), 'the same buttons as the question had');
        self::assertCount(1, $revising->filter('[data-testid="catalog-assistant-series-proposed"]'));
        self::assertCount(1, $revising->filter('details[data-testid="catalog-assistant-series-other"]'), 'and the free field');
        self::assertStringEndsWith('/series/'.$series.'/revise', (string) $revising->filter('form[data-testid="catalog-assistant-series-choices-form"]')->attr('action'));
        self::assertStringEndsWith('/series/'.$series.'/revise', (string) $revising->filter('form[data-testid="catalog-assistant-series-answer-form"]')->attr('action'));
        self::assertSame((string) $questions['column'], $revising->filter('form[data-testid="catalog-assistant-series-choices-form"] input[name="question"]')->attr('value'));
        self::assertSame($uri.'#series-question-'.$questions['column'], $revising->filter('[data-testid="catalog-assistant-series-revise-cancel"]')->attr('href'));
        self::assertCount(0, $page->filter('[data-testid="catalog-assistant-series-given"][data-question="'.$questions['column'].'"]'), 'the answer bubble gives its place to the question');
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-series-given"][data-question="'.$questions['grouping'].'"]'), 'the other answers stay');
        self::assertCount(1, $page->filter('[data-state="current"]'), 'the question being asked stays the next one');
        self::assertCount(1, $page->filter('[data-state="current"] [data-testid="catalog-assistant-series-choice"][data-proposed="1"]'));
        self::assertCount(1, $page->filter('#series-current-question'));

        // Nothing else reopens: a rule or a grouping, a question not answered, a number that is not one, a question of nobody.
        foreach ([$questions['grouping'], $questions['family'], 'abc', '0', '999999', '-3'] as $other) {
            self::assertCount(0, $this->get($uri.'?revise='.$other)->filter('[data-state="revising"]'), 'revise='.$other);
        }

        $this->loginAs($this->moduleAdmin([AccessManager::VIEW]));
        self::assertCount(0, $this->get($uri.'?revise='.$questions['column'])->filter('[data-state="revising"]'), 'a reader cannot reopen a question');
        self::assertCount(1, $this->client->getCrawler()->filter('[data-testid="catalog-assistant-series-given"][data-question="'.$questions['column'].'"]'));
    }

    public function testTheFreeFieldOfAReopenedQuestionHoldsTheAnswerGiven(): void
    {
        ['series' => $series, 'questions' => $questions] = $this->revisableSeries();
        $uri = '/admin/catalog-assistant/series/'.$series;

        $this->post($uri.'/answer', ['_token' => $this->token(), 'question' => (string) $questions['family'], 'answer' => ['category' => 'Visors zz > Pivot zz']]);
        $this->post($uri.'/answer', ['_token' => $this->token(), 'question' => (string) $questions['column'], 'answer' => ['field' => 'feature', 'name' => 'Poids net', 'locale' => 'fr_FR']]);

        $family = $this->get($uri.'?revise='.$questions['family'])->filter('[data-state="revising"]');
        self::assertSame('Visors zz > Pivot zz', $family->filter('input[name="answer[category]"]')->attr('value'), 'the category written is the one offered again');

        $column = $this->get($uri.'?revise='.$questions['column'])->filter('[data-state="revising"]');
        self::assertSame('feature', $column->filter('select[name="answer[field]"] option[selected]')->attr('value'));
        self::assertSame('Poids net', $column->filter('input[name="answer[name]"]')->attr('value'));
        self::assertSame('fr_FR', $column->filter('input[name="answer[locale]"]')->attr('value'));
    }

    public function testChangingAnAnswerWritesTheNewOneInTheModelAndTheThreadShowsIt(): void
    {
        ['series' => $series, 'model' => $model, 'questions' => $questions] = $this->revisableSeries();
        $uri = '/admin/catalog-assistant/series/'.$series;
        $id = $questions['column'];
        $given = '[data-testid="catalog-assistant-series-given"][data-question="'.$id.'"]';

        $this->post($uri.'/answer', ['_token' => $this->token(), 'question' => (string) $id, 'choice' => 'proposed']);
        $afterTheFirst = $this->modelJson($model);
        $answered = \count($this->get($uri)->filter('[data-testid="catalog-assistant-series-given"]'));

        self::assertSame(['field' => 'price'], (new SupplierModelRepository())->find($model)->profile['columns']['PVC']);

        $this->post($uri.'/revise', ['_token' => $this->token(), 'question' => (string) $id, 'choice' => 'ignore']);
        self::assertResponseRedirects($uri.'#series-question-'.$id);
        $page = $this->client->followRedirect();

        self::assertStringContainsString('The answer is changed in the model', $page->filter('[data-testid="bo-flash-success"]')->text());
        self::assertSame('Column left out', trim($page->filter($given.' [data-testid="catalog-assistant-series-given-text"]')->text()), 'the answer of the thread is the new one');
        self::assertCount($answered, $page->filter('[data-testid="catalog-assistant-series-given"]'), 'still one answer for the question');
        self::assertCount(1, $page->filter('#series-question-'.$id));
        self::assertArrayNotHasKey('PVC', (new SupplierModelRepository())->find($model)->profile['columns'], 'the column no longer goes to the price');
        self::assertSame(['field' => 'ignore'], json_decode((string) AnalysisQuestionQuery::create()->findPk($id)->getGivenAnswer(), true));

        $this->post($uri.'/revise', ['_token' => $this->token(), 'question' => (string) $id, 'choice' => 'proposed']);
        $page = $this->client->followRedirect();

        self::assertSame($afterTheFirst, $this->modelJson($model), 'back to the first answer, the model is identical');
        self::assertStringContainsString('It holds: Price', $page->filter($given)->text());

        // The free field gives the other answers: here a category of its own, told as "Other".
        $family = $questions['family'];
        $this->post($uri.'/answer', ['_token' => $this->token(), 'question' => (string) $family, 'choice' => 'proposed']);
        $this->post($uri.'/revise', ['_token' => $this->token(), 'question' => (string) $family, 'answer' => ['category' => 'Visors zz > Pivot zz']]);
        $page = $this->client->followRedirect();
        $text = $page->filter('[data-testid="catalog-assistant-series-given"][data-question="'.$family.'"]');

        self::assertSame('1', $text->attr('data-other'));
        self::assertStringContainsString('Other: Category "Visors zz > Pivot zz"', $text->text());
        self::assertSame('Visors zz > Pivot zz', (new SupplierModelRepository())->find($model)->dictionaries['families']['JET HELMETS']);

        // A button of the list is taken by its place, as for an answer.
        $this->post($uri.'/revise', ['_token' => $this->token(), 'question' => (string) $family, 'choice' => 'choice-0']);
        $page = $this->client->followRedirect();

        self::assertSame('Casques zz', (new SupplierModelRepository())->find($model)->dictionaries['families']['JET HELMETS']);
        self::assertSame('0', $page->filter('[data-testid="catalog-assistant-series-given"][data-question="'.$family.'"]')->attr('data-other'));
    }

    public function testAnAnswerThatCannotBeChangedLeavesEverythingAsItWas(): void
    {
        ['series' => $series, 'model' => $model, 'questions' => $questions] = $this->revisableSeries();
        $uri = '/admin/catalog-assistant/series/'.$series;
        $reopen = $uri.'?revise='.$questions['family'].'#series-revising-question';

        $this->post($uri.'/answer', ['_token' => $this->token(), 'question' => (string) $questions['family'], 'choice' => 'proposed']);
        $this->post($uri.'/answer', ['_token' => $this->token(), 'question' => (string) $questions['grouping'], 'choice' => 'yes']);
        $before = [$this->state($series), $this->modelJson($model)];

        // A grouping accepted stays in the model: refused, and the thread says why.
        $this->post($uri.'/revise', ['_token' => $this->token(), 'question' => (string) $questions['grouping'], 'choice' => 'no']);
        self::assertResponseRedirects($uri.'#series-question-'.$questions['grouping']);
        self::assertStringContainsString('a rule, a grouping or a line left out is already in the model', $this->client->followRedirect()->filter('[data-testid="bo-flash-error"]')->text());

        // A question not answered yet is answered, not changed.
        $this->post($uri.'/revise', ['_token' => $this->token(), 'question' => (string) $questions['reference'], 'choice' => 'proposed']);
        self::assertStringContainsString('not answered yet', $this->client->followRedirect()->filter('[data-testid="bo-flash-error"]')->text());

        // An answer the model cannot take brings the question back open, with the reason.
        $this->post($uri.'/revise', ['_token' => $this->token(), 'question' => (string) $questions['family'], 'answer' => ['category' => 'Promotions']]);
        self::assertResponseRedirects($reopen);
        $page = $this->client->followRedirect();
        self::assertStringContainsString('This answer cannot be used', $page->filter('[data-testid="bo-flash-error"]')->text());
        self::assertCount(1, $page->filter('[data-state="revising"]'));

        // A button the page made up.
        foreach (['choice-99', 'yes', 'ignore', ''] as $choice) {
            $this->post($uri.'/revise', ['_token' => $this->token(), 'question' => (string) $questions['family'], 'choice' => $choice]);
            self::assertStringContainsString('This answer cannot be used', $this->client->followRedirect()->filter('[data-testid="bo-flash-error"]')->text(), $choice);
        }

        self::assertSame($before, [$this->state($series), $this->modelJson($model)], 'nothing was written');

        // The question of another series, an unknown series, an unknown question.
        $other = (new SeriesRepository())->create('Other supplier', 'en_US', null, null, [new Proposal(ProposalKind::Column, 'Other', 'Other', [], ['field' => 'ignore'], [], 0.5, 'Unclear', 1)]);
        $foreign = (int) AnalysisQuestionQuery::create()->filterBySeriesId($other)->findOne()->getId();

        $this->post($uri.'/revise', ['_token' => $this->token(), 'question' => (string) $foreign, 'choice' => 'proposed']);
        self::assertResponseStatusCodeSame(404);
        $this->post('/admin/catalog-assistant/series/999999/revise', ['_token' => $this->token(), 'question' => (string) $questions['family'], 'choice' => 'proposed']);
        self::assertResponseStatusCodeSame(404);
        $this->post($uri.'/revise', ['_token' => $this->token(), 'question' => '999999', 'choice' => 'proposed']);
        self::assertResponseStatusCodeSame(404);

        // Once the series is finished nothing is changed any more.
        $this->post($uri.'/finish', ['_token' => $this->token(), 'accept_unanswered' => '1']);
        $finished = [$this->state($series), $this->modelJson($model)];
        $this->post($uri.'/revise', ['_token' => $this->token(), 'question' => (string) $questions['column'], 'choice' => 'ignore']);
        self::assertStringContainsString('The series is finished', $this->client->followRedirect()->filter('[data-testid="bo-flash-error"]')->text());
        self::assertSame($finished, [$this->state($series), $this->modelJson($model)]);
    }

    public function testChangingAnAnswerIsGuardedLikeAnsweringIs(): void
    {
        ['series' => $series, 'model' => $model, 'questions' => $questions] = $this->revisableSeries();
        $uri = '/admin/catalog-assistant/series/'.$series;
        $this->post($uri.'/answer', ['_token' => $this->token(), 'question' => (string) $questions['column'], 'choice' => 'proposed']);

        $this->assertWriteIsGuarded($uri.'/revise', AccessManager::CREATE, ['question' => (string) $questions['column'], 'choice' => 'ignore'], fn (): array => [$this->state($series), $this->modelJson($model)]);
    }

    public function testTheStateOfTheSeriesIsNamedAsAStateAndNotAsAnAction(): void
    {
        ['series' => $series] = $this->revisableSeries();
        $uri = '/admin/catalog-assistant/series/'.$series;
        $status = '[data-testid="catalog-assistant-series-status"]';

        self::assertSame('Open', trim($this->get($uri)->filter($status)->text()));

        $this->post($uri.'/finish', ['_token' => $this->token(), 'accept_unanswered' => '1']);
        self::assertSame('Finished', trim($this->get($uri)->filter($status)->text()));

        $this->useInterfaceLanguage('fr_FR');
        $this->loginAs($this->factory->admin(['locale' => 'fr_FR']));
        self::assertSame('Terminée', trim($this->get($uri)->filter($status)->text()));

        ['series' => $second] = $this->revisableSeries();
        self::assertSame('Ouverte', trim($this->get('/admin/catalog-assistant/series/'.$second)->filter($status)->text()), 'the French state is not the verb "Ouvrir"');
    }

    public function testTheQuestionOfAWeightInGramsSaysInTheLanguageOfTheInterfaceThatItIsConverted(): void
    {
        $model = (int) $this->savedModel('Weight supplier '.uniqid())->id;
        $weight = new Proposal(ProposalKind::Column, 'Poids (g)', 'Poids (g)', ['%column%' => 'Poids (g)', '%target%' => 'weight'], ['field' => 'weight', 'name' => null, 'locale' => null], [], 0.97, 'The header says so', 12, false, ['weightUnit' => 'g']);
        $other = new Proposal(ProposalKind::Column, 'Titre', 'Titre', ['%column%' => 'Titre', '%target%' => 'title'], ['field' => 'title', 'name' => null, 'locale' => 'fr_FR'], [], 0.99, 'A title.', 12);
        $series = (new SeriesRepository())->create('Weight series', 'en_US', $model, null, [$weight, $other]);
        $this->useInterfaceLanguage('fr_FR');
        $this->loginAs($this->factory->admin(['locale' => 'fr_FR']));

        $page = $this->get('/admin/catalog-assistant/series/'.$series);
        $notes = $page->filter('[data-testid="catalog-assistant-series-weight-note"]');

        self::assertCount(1, $notes, 'the question of the weight column says it');
        self::assertSame('Si c\'est le poids, il est converti de g en kg, l\'unité du poids dans le catalogue', trim($notes->text()));
        self::assertCount(0, $page->filter('[data-state="next"] [data-testid="catalog-assistant-series-weight-note"]'), 'only the question asked shows it');
    }

    public function testTheQuestionOfAPurchasePriceOffersThreeAnswersAndIsWordedInTheLanguageOfTheInterface(): void
    {
        ['series' => $series, 'question' => $question] = $this->purchasePriceSeries();
        $uri = '/admin/catalog-assistant/series/'.$series;

        $page = $this->get($uri);
        $current = $page->filter('[data-state="current"]');

        self::assertSame((string) $question, $current->attr('data-question'));
        self::assertCount(1, $current->filter('[data-testid="catalog-assistant-series-purchase-note"]'));
        self::assertStringContainsString('looks like a purchase price', $current->filter('[data-testid="catalog-assistant-series-purchase-note"]')->text());
        self::assertSame(['as-is', 'ignore'], $current->filter('[data-testid="catalog-assistant-series-choice"]')->each(static fn (Crawler $node): string => (string) $node->attr('data-choice')), 'no button takes the proposed answer');
        self::assertSame(['0', '0'], $current->filter('[data-testid="catalog-assistant-series-choice"]')->each(static fn (Crawler $node): string => (string) $node->attr('data-proposed')));
        self::assertCount(1, $current->filter('[data-testid="catalog-assistant-series-coefficient-form"] input[name="answer[factor]"]'));
        self::assertCount(1, $current->filter('[data-testid="catalog-assistant-series-coefficient-form"] input[name="answer[ending]"]'));
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-series-accept-all"][disabled]'), 'nothing is above the threshold, the button is disabled');

        $this->useInterfaceLanguage('fr_FR');
        $this->loginAs($this->factory->admin(['locale' => 'fr_FR']));
        $current = $this->get($uri)->filter('[data-state="current"]');

        self::assertStringContainsString('ressemble à un prix d\'achat', $current->filter('[data-testid="catalog-assistant-series-purchase-note"]')->text());
        self::assertSame(['Prix de vente tel quel', 'Ne pas importer le prix'], $current->filter('[data-testid="catalog-assistant-series-choice"]')->each(static fn (Crawler $node): string => trim(preg_replace('/\s+/u', ' ', $node->text()) ?? '')));
        self::assertSame('Appliquer un coefficient', trim($current->filter('[data-testid="catalog-assistant-series-apply-coefficient"]')->text()));
    }

    public function testThePurchasePriceIsAnsweredByACoefficientOrByThePriceAsItStandsAndNeverByTheProposedAnswer(): void
    {
        ['series' => $series, 'question' => $question, 'model' => $model] = $this->purchasePriceSeries();
        $uri = '/admin/catalog-assistant/series/'.$series;
        $rules = static fn (): array => array_values(array_filter((new SupplierModelRepository())->find($model)->profile['rules'] ?? [], static fn (array $rule): bool => 'Prix achat' === ($rule['column'] ?? null)));

        $this->post($uri.'/answer', ['_token' => $this->token(), 'question' => (string) $question, 'choice' => 'proposed']);
        $page = $this->client->followRedirect();
        self::assertStringContainsString('This answer cannot be used', $page->filter('[data-testid="bo-flash-error"]')->text());

        $this->post($uri.'/answer', ['_token' => $this->token(), 'question' => (string) $question, 'answer' => ['field' => 'price']]);
        $page = $this->client->followRedirect();
        self::assertStringContainsString('purchase price', $page->filter('[data-testid="bo-flash-error"]')->text(), 'the free field alone does not say what the price becomes');
        self::assertSame([], $rules());

        $this->post($uri.'/answer', ['_token' => $this->token(), 'question' => (string) $question, 'answer' => ['price' => 'coefficient', 'factor' => 'twice', 'ending' => '']]);
        $page = $this->client->followRedirect();
        self::assertStringContainsString('The factor is a number from 1 to 10', $page->filter('[data-testid="bo-flash-error"]')->text());

        $this->post($uri.'/answer', ['_token' => $this->token(), 'question' => (string) $question, 'answer' => ['price' => 'coefficient', 'factor' => '0.8', 'ending' => '']]);
        $page = $this->client->followRedirect();
        self::assertStringContainsString('The factor is a number from 1 to 10', $page->filter('[data-testid="bo-flash-error"]')->text(), 'a selling price under the purchase price is refused');
        self::assertSame([], $rules());

        $this->post($uri.'/answer', ['_token' => $this->token(), 'question' => (string) $question, 'answer' => ['price' => 'coefficient', 'factor' => '1,8', 'ending' => '0.90']]);
        $page = $this->client->followRedirect();

        self::assertSame([['type' => 'coefficient', 'column' => 'Prix achat', 'factor' => '1.8', 'ending' => '0.90']], $rules(), 'the field comes from the question, not from the page');
        self::assertSame('price', (new SupplierModelRepository())->find($model)->profile['columns']['Prix achat']['field']);
        self::assertStringContainsString('multiplied by 1.8', $page->filter('[data-testid="catalog-assistant-series-given"][data-question="'.$question.'"]')->text());
    }

    public function testTheBlockAnswerAndTheBoxThatTakesTheProposalsNeverAnswerAPurchasePrice(): void
    {
        ['series' => $series, 'question' => $question, 'model' => $model] = $this->purchasePriceSeries();
        $uri = '/admin/catalog-assistant/series/'.$series;
        $before = $this->state($series);

        $this->post($uri.'/accept-all', ['_token' => $this->token()]);
        $this->client->followRedirect();
        self::assertSame($before, $this->state($series), 'the block answer leaves the question open');

        $this->post($uri.'/finish', ['_token' => $this->token(), 'accept_unanswered' => '1']);
        $page = $this->client->followRedirect();

        self::assertStringContainsString('purchase price', $page->filter('[data-testid="bo-flash-error"]')->text());
        self::assertSame($before, $this->state($series), 'the series stays open');
        self::assertSame([], array_values(array_filter((new SupplierModelRepository())->find($model)->profile['rules'] ?? [], static fn (array $rule): bool => 'Prix achat' === ($rule['column'] ?? null))));

        $this->post($uri.'/answer', ['_token' => $this->token(), 'question' => (string) $question, 'choice' => 'ignore']);
        $this->client->followRedirect();
        $this->post($uri.'/finish', ['_token' => $this->token(), 'accept_unanswered' => '1']);

        self::assertArrayNotHasKey('Prix achat', (new SupplierModelRepository())->find($model)->profile['columns'], 'no price is imported');
        self::assertSame('closed', AnalysisSeriesQuery::create()->findPk($series)->getStatus());
    }

    /**
     * @return array{series: int, question: int, model: int}
     */
    private function purchasePriceSeries(): array
    {
        $model = (int) $this->savedModel('Price supplier '.uniqid())->id;
        $price = new Proposal(ProposalKind::Column, 'Prix achat', 'Prix achat', ['%column%' => 'Prix achat', '%target%' => 'price'], ['field' => 'price', 'name' => null, 'locale' => null], [], 0.97, 'The header says so', 12, false, [Proposal::PURCHASE_PRICE => true]);
        $series = (new SeriesRepository())->create('Price series', 'en_US', $model, null, [$price]);

        return ['series' => $series, 'question' => (int) AnalysisQuestionQuery::create()->filterBySeriesId($series)->findOne()->getId(), 'model' => $model];
    }

    public function testTheSentencesNameTheFieldsOfTheSheetAndNotTheirCodes(): void
    {
        ['series' => $series, 'questions' => $questions] = $this->revisableSeries();
        $uri = '/admin/catalog-assistant/series/'.$series;
        $this->useInterfaceLanguage('fr_FR');
        $this->loginAs($this->factory->admin(['locale' => 'fr_FR']));

        $page = $this->get($uri);
        $current = $page->filter('[data-state="current"]');

        self::assertSame((string) $questions['column'], $current->attr('data-question'));
        self::assertSame('La colonne « PVC » contient : Prix', trim($current->filter('[data-testid="catalog-assistant-series-label"]')->text()), 'the question');
        self::assertSame(['Elle contient : Prix', 'Laisser cette colonne de côté'], $current->filter('[data-testid="catalog-assistant-series-choice"]')->each(static fn (Crawler $node): string => preg_replace('/\s+proposé$/u', '', trim(preg_replace('/\s+/u', ' ', $node->text()))) ?? ''), 'the buttons');

        $nextTexts = $page->filter('[data-state="next"] [data-testid="catalog-assistant-series-label"]')->each(static fn (Crawler $node): string => trim($node->text()));
        self::assertContains('La colonne « Matière » contient : Caractéristique « Material »', $nextTexts, 'a feature is told with its name');
        self::assertContains('La colonne « Titre » contient : Titre (Français)', $nextTexts, 'a text field is told with its language');
        self::assertContains('Écarter les lignes dont la colonne « REF » contient : "TOTAL"', $nextTexts, 'a rule is told in a sentence, not as its description');
        self::assertContains('Regrouper les lignes en produits selon la colonne « REF »', $nextTexts, 'a grouping is told in a sentence');

        $options = $current->filter('select[name="answer[field]"] option')->each(static fn (Crawler $node): string => trim($node->text()));
        self::assertContains('Prix', $options);
        self::assertContains('Marque', $options);
        self::assertContains('Caractéristique', $options);
        self::assertNotContains('price', $options, 'the list of the free answer is in words too');
        self::assertSame('price', $current->filter('select[name="answer[field]"] option[selected]')->attr('value'), 'the value posted is still the code');

        $this->post($uri.'/answer', ['_token' => $this->token(), 'question' => (string) $questions['column'], 'choice' => 'proposed']);
        $page = $this->client->followRedirect();

        self::assertSame('Elle contient : Prix', trim($page->filter('[data-testid="catalog-assistant-series-given"][data-question="'.$questions['column'].'"] [data-testid="catalog-assistant-series-given-text"]')->text()), 'the answer bubble');
        self::assertStringNotContainsString('contient : price', $page->filter('[data-testid="catalog-assistant-series-thread"]')->text());
    }

    /**
     * A series of the model of a supplier the module knows, with a question of each kind: the proposed answers are those of the AI.
     *
     * @return array{series: int, model: int, questions: array<string, int>}
     */
    private function revisableSeries(): array
    {
        $saved = $this->savedModel('Revision supplier '.uniqid());
        // A reference is only asked for a supplier whose files have no category column
        $profile = $saved->profile;
        unset($profile['columns']['Famille']);
        $model = (int) (new SupplierModelRepository())->save($saved->withChanges(['profile' => $profile]))->id;
        $rule = ['type' => 'filter', 'column' => 'REF', 'notIn' => ['TOTAL'], 'reason' => 'Not an article'];
        $proposals = [
            'column' => new Proposal(ProposalKind::Column, 'PVC', 'PVC', ['%column%' => 'PVC', '%target%' => 'price'], ['field' => 'price', 'name' => null, 'locale' => null], [], 0.55, 'The values look like prices with taxes.', 510),
            'feature' => new Proposal(ProposalKind::Column, 'Matière', 'Matière', ['%column%' => 'Matière', '%target%' => 'feature "Material"'], ['field' => 'feature', 'name' => 'Material', 'locale' => null], [], 0.6, 'The values are materials.', 20),
            'title' => new Proposal(ProposalKind::Column, 'Titre', 'Titre', ['%column%' => 'Titre', '%target%' => 'title (fr_FR)'], ['field' => 'title', 'name' => null, 'locale' => 'fr_FR'], [], 0.6, 'A title.', 20),
            'grouping' => new Proposal(ProposalKind::Grouping, 'grouping', null, ['%description%' => 'Model and Color'], ['accept' => true], [], 0.7, 'The same model for each size.', 9, false, ['grouping' => ['parentColumn' => 'REF'], 'rule' => $rule]),
            'rule' => new Proposal(ProposalKind::Rule, '0', 'REF', ['%column%' => 'REF', '%description%' => 'filter'], ['accept' => true], [], 0.7, 'A rule.', 9, false, ['rule' => $rule]),
            'family' => new Proposal(ProposalKind::Family, 'JET HELMETS', 'Famille', ['%value%' => 'JET HELMETS', '%category%' => 'Casques zz > Jet zz'], ['category' => 'Casques zz > Jet zz'], ['Casques zz', 'Casques zz > Intégral zz'], 0.5, 'No category looks like it.', 9, true),
            'reference' => new Proposal(ProposalKind::Reference, 'HJ-1', null, ['%value%' => 'HJ-1', '%category%' => 'Casques zz > Jet zz'], ['category' => 'Casques zz > Jet zz'], [], 0.5, 'A reference.', 3, false),
        ];
        $series = (new SeriesRepository())->create('Revision series', 'en_US', $model, null, array_values($proposals));
        $questions = [];

        foreach (AnalysisQuestionQuery::create()->filterBySeriesId($series)->find() as $row) {
            $key = array_search($row->getKind(), ['column' => 'column', 'grouping' => 'grouping', 'rule' => 'rule', 'family' => 'family', 'reference' => 'reference'], true);
            $questions[(string) $key] ??= $row->getId();
        }

        return ['series' => $series, 'model' => $model, 'questions' => $questions];
    }

    private function modelJson(int $model): string
    {
        return json_encode((new SupplierModelRepository())->find($model)->toArray(), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE);
    }

    /**
     * The language of the admin is read from the session before the test can set the admin: set it once the session is up.
     */
    private function useInterfaceLanguage(string $locale): void
    {
        $this->getService('event_dispatcher')->addListener(KernelEvents::REQUEST, static function (RequestEvent $event) use ($locale): void {
            $session = $event->getRequest()->hasSession(true) ? $event->getRequest()->getSession() : null;
            $lang = LangQuery::create()->findOneByLocale($locale);

            if ($session instanceof Session && null !== $lang) {
                $session->setAdminLang($lang);
            }
        }, 199);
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
