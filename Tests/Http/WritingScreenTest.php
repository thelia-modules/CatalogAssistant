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

use CatalogAssistant\Model\Map\WritingItemTableMap;
use CatalogAssistant\Model\Map\WritingRunTableMap;
use CatalogAssistant\Model\WritingItemQuery;
use CatalogAssistant\Model\WritingRun;
use CatalogAssistant\Model\WritingRunQuery;
use CatalogAssistant\Tests\Integration\Writing\WritingFixtures;
use CatalogAssistant\Writing\RunWriting;
use CatalogAssistant\Writing\WritingCostRepository;
use CatalogAssistant\Writing\WritingItemStatus;
use CatalogAssistant\Writing\WritingRunRepository;
use CatalogAssistant\Writing\WritingStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Thelia\Core\Security\AccessManager;
use Thelia\Model\AiConnection;
use Thelia\Model\AiModel;
use Thelia\Model\AiTierAssignment;
use Thelia\Test\WebIntegrationTestCase;

final class WritingScreenTest extends WebIntegrationTestCase
{
    use ModelScreenSupport;
    use WritingFixtures;

    protected function setUp(): void
    {
        $this->queueInMemory();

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

    public function testTheEstimateIsMeasuredOnThePastCallsAndFollowsTheLanguagesChosen(): void
    {
        $model = $this->supplierModel();
        $this->waitingSheets(4);
        (new WritingCostRepository())->record($model->id, WritingCostRepository::WRITING, 2, '0.004000');
        $this->loginAs($this->publisher());

        $page = $this->get($this->url($model->id));

        self::assertResponseIsSuccessful();
        self::assertSame(['4', '1', '1', '< 0,01 $'], $this->estimateOf($page));
        self::assertCount(0, $page->filter('[data-testid="catalog-assistant-writing-estimate-flag"]'), 'a measure is not marked as an estimate');

        $page = $this->get($this->url($model->id).'?locales[]=de_DE');

        self::assertSame(['4', '2', '2', '0,02 $'], $this->estimateOf($page));
        self::assertCount(1, $page->filter('input[data-testid="catalog-assistant-writing-locale-de_DE"][checked]'));
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-writing-launch-form"] input[type="hidden"][name="locales[]"][value="de_DE"]'), 'the launch carries the languages the estimate was made for');
    }

    public function testTheLanguagesAreNamedAndAnExpenseOfNothingIsASumOfMoney(): void
    {
        $model = $this->supplierModel();
        $this->waitingSheets(2);
        (new WritingCostRepository())->record($model->id, WritingCostRepository::WRITING, 2, '0.000000');
        $this->loginAs($this->publisher());

        $page = $this->get($this->url($model->id));

        self::assertSame('0,00 $', $this->estimateOf($page)[3], 'a sum of money with two decimals, not 0.000000');
        self::assertSame('Allemand', trim($page->filter('label[for="catalog-assistant-writing-locale-de_DE"]')->text()), 'the language is named, not coded');
        self::assertStringContainsString('(Français)', $page->filter('[data-testid="catalog-assistant-writing-estimate-card"] p.text-muted')->text());
        self::assertStringNotContainsString('fr_FR', $page->filter('[data-testid="catalog-assistant-writing-estimate-card"]')->text());
    }

    public function testWithoutHistoryNorPriceTheExpenseIsUnknown(): void
    {
        $model = $this->supplierModel();
        $this->waitingSheets(3);
        $this->loginAs($this->publisher());

        $page = $this->get($this->url($model->id));

        self::assertSame('3', trim($page->filter('[data-testid="catalog-assistant-writing-estimate-sheets"]')->text()));
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-writing-estimate-cost"] .badge'));
        self::assertSame('inconnue', trim($page->filter('[data-testid="catalog-assistant-writing-estimate-cost"] .badge')->text()));
    }

    public function testWithoutHistoryTheExpenseIsEstimatedFromThePriceOfTheModelAndSaidSo(): void
    {
        $model = $this->supplierModel();
        $this->waitingSheets(10);
        $this->assignRanges();
        $this->loginAs($this->publisher());

        $page = $this->get($this->url($model->id));

        self::assertSame(['10', '1', '2', '0,06 $'], $this->estimateOf($page));
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-writing-estimate-flag"]'));
        self::assertSame('estimée', trim($page->filter('[data-testid="catalog-assistant-writing-estimate-flag"]')->text()));
    }

    public function testOnlyTheActiveLanguagesOtherThanTheDefaultOneAreOfferedAndOthersAreIgnored(): void
    {
        $model = $this->supplierModel();
        $this->loginAs($this->publisher());

        $page = $this->get($this->url($model->id).'?locales[]=de_DE&locales[]=fr_FR&locales[]=xx_XX&locales[]=<b>');

        self::assertResponseIsSuccessful();
        $offered = $page->filter('input[name="locales[]"][data-testid^="catalog-assistant-writing-locale-"]')->each(static fn (Crawler $box): string => (string) $box->attr('value'));
        self::assertContains('de_DE', $offered);
        self::assertNotContains('fr_FR', $offered, 'the default language is not a translation');
        self::assertNotContains('xx_XX', $offered);
        self::assertSame(['de_DE'], $page->filter('input[name="locales[]"][checked]')->each(static fn (Crawler $box): string => (string) $box->attr('value')), 'only the active language that was asked for is ticked');

        $this->get($this->url($model->id).'?locales=de_DE&round=abc');
        self::assertResponseIsSuccessful('a scalar where a list is expected does not break the page');
    }

    public function testShowingThePageWritesNothingAndMakesNoAiCall(): void
    {
        $model = $this->supplierModel();
        $this->waitingSheets(3);
        $runs = WritingRunQuery::create()->count();
        $items = WritingItemQuery::create()->count();
        $this->loginAs($this->publisher());

        $this->get($this->url($model->id).'?locales[]=de_DE');

        self::assertResponseIsSuccessful();
        self::assertSame([$runs, $items], [WritingRunQuery::create()->count(), WritingItemQuery::create()->count()]);
        self::assertCount(0, $this->transport()->getSent(), 'the page queues nothing');
    }

    public function testAnUnknownModelOrRunIsNotFound(): void
    {
        $this->loginAs($this->publisher());

        $this->get('/admin/catalog-assistant/model/987654/writing');
        self::assertResponseStatusCodeSame(404);

        $this->post('/admin/catalog-assistant/model/987654/writing', ['confirm' => '1']);
        self::assertResponseStatusCodeSame(404);

        $this->post('/admin/catalog-assistant/writing/987654/resume');
        self::assertResponseStatusCodeSame(404);
    }

    public function testTheLastRunIsShownWithItsFiguresItsStateAndTheMessageOfAPause(): void
    {
        $model = $this->supplierModel();
        $products = $this->waitingProducts(5);
        $run = (new WritingRunRepository())->create($model->id, ['de_DE'], $products, null);
        $this->setItem($run, $products[0], ['Status' => WritingItemStatus::Written->value]);
        $this->setItem($run, $products[1], ['Status' => WritingItemStatus::Written->value]);
        $this->setItem($run, $products[2], ['Status' => WritingItemStatus::ToReview->value, 'Reason' => 'no title']);
        $this->setRun($run, ['Status' => WritingStatus::Paused->value, 'Cost' => '0.123000', 'Message' => '<b>The budget of the usage is spent</b>']);
        $this->loginAs($this->publisher());

        $page = $this->get($this->url($model->id));

        $text = static fn (string $name): string => str_replace("\u{a0}", ' ', trim($page->filter('[data-testid="catalog-assistant-writing-'.$name.'"]')->text()));
        self::assertSame('paused', $page->filter('[data-testid="catalog-assistant-writing-status"]')->attr('data-status'));
        self::assertSame(['5', '2', '1', '2', '0,12 $', 'Allemand'], [$text('total'), $text('written'), $text('to-review'), $text('pending'), $text('cost'), $text('locales')]);
        self::assertSame('<b>The budget of the usage is spent</b>', $text('message'), 'the message is text, never markup');
        self::assertStringNotContainsString('<b>The budget', (string) $this->client->getResponse()->getContent());
        self::assertCount(1, $page->filter('form[data-testid="catalog-assistant-writing-resume-form"][action$="/admin/catalog-assistant/writing/'.$run->getId().'/resume"]'));
        self::assertCount(0, $page->filter('meta[http-equiv="refresh"]'), 'a pause is not refreshed');
    }

    public function testARunningRunRefreshesThePageByItselfUpToABoundAndOffersNoResume(): void
    {
        $model = $this->supplierModel();
        $run = (new WritingRunRepository())->create($model->id, [], $this->waitingProducts(2), null);
        $this->setRun($run, ['Status' => WritingStatus::Running->value]);
        $this->loginAs($this->publisher());

        $page = $this->get($this->url($model->id).'?round=3');

        $refresh = $page->filter('meta[http-equiv="refresh"]');
        self::assertCount(1, $refresh);
        self::assertSame(\sprintf('3;url=%s?round=4', $this->url($model->id)), $refresh->attr('content'));
        self::assertCount(0, $page->filter('[data-testid="catalog-assistant-writing-resume-form"]'));

        $page = $this->get($this->url($model->id).'?round=200');

        self::assertCount(0, $page->filter('meta[http-equiv="refresh"]'), 'the refresh stops at the bound');
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-writing-refresh-stopped"] a'));

        $page = $this->get($this->url($model->id).'?round=-5');
        self::assertStringContainsString('round=1', (string) $page->filter('meta[http-equiv="refresh"]')->attr('content'), 'a negative round starts again');
    }

    public function testAFinishedRunIsNeitherRefreshedNorResumable(): void
    {
        $model = $this->supplierModel();
        $run = (new WritingRunRepository())->create($model->id, [], $this->waitingProducts(1), null);
        $this->setRun($run, ['Status' => WritingStatus::Done->value]);
        $this->loginAs($this->publisher());

        $page = $this->get($this->url($model->id));

        self::assertCount(0, $page->filter('meta[http-equiv="refresh"]'));
        self::assertCount(0, $page->filter('[data-testid="catalog-assistant-writing-resume-form"]'));
        self::assertSame('done', $page->filter('[data-testid="catalog-assistant-writing-status"]')->attr('data-status'));
    }

    public function testTheViewAccessAloneShowsTheEstimateButOffersNoLaunchAndNoResume(): void
    {
        $model = $this->supplierModel();
        $this->waitingSheets(2);
        $run = (new WritingRunRepository())->create($model->id, [], $this->waitingProducts(1), null);
        $this->setRun($run, ['Status' => WritingStatus::Failed->value]);
        $this->loginAs($this->adminWith([AccessManager::VIEW, AccessManager::CREATE]));

        $page = $this->get($this->url($model->id));

        self::assertResponseIsSuccessful();
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-writing-estimate"]'));
        self::assertCount(0, $page->filter('[data-testid="catalog-assistant-writing-launch-form"]'));
        self::assertCount(0, $page->filter('[data-testid="catalog-assistant-writing-resume-form"]'));
    }

    public function testTheLaunchIsRefusedWithoutTheConfirmationBoxAndAcceptedWithIt(): void
    {
        $model = $this->supplierModel();
        $this->waitingSheets(3);
        $this->loginAs($this->publisher());

        $this->post($this->url($model->id), ['locales' => ['de_DE']]);

        self::assertResponseRedirects();
        self::assertSame(0, WritingRunQuery::create()->count(), 'no run without the box');
        self::assertCount(0, $this->transport()->getSent());
        self::assertSame(['error: Cochez la case pour confirmer que vous acceptez la dépense estimée'], $this->flashes());

        $this->post($this->url($model->id), ['locales' => ['de_DE'], 'confirm' => '1']);

        self::assertResponseRedirects($this->url($model->id).'?locales%5B0%5D=de_DE');
        $run = WritingRunQuery::create()->findOne();
        self::assertNotNull($run);
        self::assertSame([$model->id, 'queued', '["de_DE"]'], [$run->getSupplierModelId(), $run->getStatus(), $run->getLocales()]);
        self::assertSame(3, WritingItemQuery::create()->filterByRunId($run->getId())->count());
        $sent = array_map(static fn ($envelope) => $envelope->getMessage(), $this->transport()->getSent());
        self::assertCount(1, $sent);
        self::assertInstanceOf(RunWriting::class, $sent[0]);
        self::assertSame($run->getId(), $sent[0]->runId);
        self::assertSame(['success: La rédaction de 3 fiches a démarré'], $this->flashes());
    }

    public function testALanguageThatIsNotAnActiveOtherLanguageIsRefusedAndNothingIsCreated(): void
    {
        $model = $this->supplierModel();
        $this->waitingSheets(2);
        $this->loginAs($this->publisher());

        $this->post($this->url($model->id), ['locales' => ['fr_FR'], 'confirm' => '1']);

        self::assertResponseRedirects();
        self::assertSame(0, WritingRunQuery::create()->count());
        self::assertCount(0, $this->transport()->getSent());
        self::assertSame(['error: Les langues de traduction doivent être des langues actives de la boutique, autres que sa langue par défaut.'], $this->flashes());
    }

    public function testAPausedRunIsResumedAndAFinishedOneIsRefused(): void
    {
        $model = $this->supplierModel();
        $paused = (new WritingRunRepository())->create($model->id, [], $this->waitingProducts(2), null);
        $this->setRun($paused, ['Status' => WritingStatus::Paused->value]);
        $this->loginAs($this->publisher());

        $this->post(\sprintf('/admin/catalog-assistant/writing/%d/resume', $paused->getId()));

        self::assertResponseRedirects($this->url($model->id));
        self::assertSame('queued', $this->statusOf($paused));
        $sent = array_map(static fn ($envelope) => $envelope->getMessage(), $this->transport()->getSent());
        self::assertCount(1, $sent);
        self::assertSame($paused->getId(), $sent[0]->runId);
        self::assertSame(['success: La rédaction a repris'], $this->flashes());

        $done = (new WritingRunRepository())->create($model->id, [], [], null);
        self::assertSame('done', $done->getStatus());
        $this->post(\sprintf('/admin/catalog-assistant/writing/%d/resume', $done->getId()));

        self::assertSame('done', $this->statusOf($done));
        self::assertCount(0, $this->transport()->getSent(), 'the refused resume queued nothing (the queue forgets what an earlier request sent)');
        self::assertSame(['error: Seule une rédaction en attente, en pause ou en échec peut être relancée.'], $this->flashes());
    }

    /**
     * @return iterable<string, array{string, bool}> the kind of write, whether it names a run
     */
    public static function writes(): iterable
    {
        yield 'launch' => ['launch', false];
        yield 'resume' => ['resume', true];
    }

    #[DataProvider('writes')]
    public function testEveryWriteNeedsTheUpdateAccessAndTheTokenAndChangesNothingWithoutThem(string $write, bool $namesARun): void
    {
        $model = $this->supplierModel();
        $this->waitingSheets(2);
        $run = (new WritingRunRepository())->create($model->id, [], $this->waitingProducts(1), null);
        $this->setRun($run, ['Status' => WritingStatus::Paused->value]);
        $runs = WritingRunQuery::create()->count();
        $url = $namesARun ? \sprintf('/admin/catalog-assistant/writing/%d/resume', $run->getId()) : $this->url($model->id);
        $form = ['confirm' => '1'];
        $unchanged = fn (): bool => [$runs, 'paused'] === [WritingRunQuery::create()->count(), $this->statusOf($run)] && [] === $this->transport()->getSent();

        $this->post($url, $form, false);
        self::assertResponseRedirects();
        self::assertStringContainsString('/admin/login', (string) $this->client->getResponse()->headers->get('Location'), 'nobody is logged in');
        self::assertTrue($unchanged(), 'not logged in');

        foreach ([
            'no access at all' => $this->factory->restrictedAdmin([]),
            'view and create only' => $this->adminWith([AccessManager::VIEW, AccessManager::CREATE]),
            'view only' => $this->adminWith([AccessManager::VIEW]),
            'the publish resource without the module' => $this->adminWith([], [AccessManager::VIEW, AccessManager::UPDATE]),
        ] as $case => $admin) {
            $this->loginAs($admin);
            $this->post($url, $form + ['_token' => 'forged'], true);
            self::assertResponseStatusCodeSame(403, $case);
            $this->post($url, $form);
            self::assertResponseStatusCodeSame(403, $case.', with a valid token');
            self::assertTrue($unchanged(), $case);
        }

        $this->loginAs($this->adminWith([AccessManager::VIEW, AccessManager::UPDATE]));
        $token = $this->token();

        $this->post($url, $form, false);
        self::assertResponseRedirects();
        self::assertTrue($unchanged(), 'no token');
        $this->flashes();

        $this->post($url, ['_token' => 'forged'] + $form);
        self::assertResponseRedirects();
        self::assertTrue($unchanged(), 'a forged token');
        $this->flashes();

        $this->client->request('POST', $url.'?_token='.$token, $form);
        self::assertResponseRedirects();
        self::assertTrue($unchanged(), 'a token in the query is ignored');
    }

    /**
     * @param array<string, mixed> $values
     */
    private function setRun(WritingRun $run, array $values): void
    {
        WritingRunQuery::create()->filterById($run->getId())->update($values);
        WritingRunTableMap::clearInstancePool();
        WritingItemTableMap::clearInstancePool();
    }

    /**
     * @param array<string, mixed> $values
     */
    private function setItem(WritingRun $run, int $productId, array $values): void
    {
        WritingItemQuery::create()->filterByRunId($run->getId())->filterByProductId($productId)->update($values);
        WritingItemTableMap::clearInstancePool();
    }

    private function statusOf(WritingRun $run): string
    {
        WritingRunTableMap::clearInstancePool();

        return (string) WritingRunQuery::create()->findPk($run->getId())?->getStatus();
    }

    private function url(int $modelId): string
    {
        return \sprintf('/admin/catalog-assistant/model/%d/writing', $modelId);
    }

    /**
     * @return list<string> sheets, languages, calls, expense
     */
    private function estimateOf(Crawler $page): array
    {
        return array_map(static function (string $name) use ($page): string {
            $text = str_replace("\u{a0}", ' ', trim($page->filter('[data-testid="catalog-assistant-writing-estimate-'.$name.'"]')->text()));

            return 'cost' === $name && 1 === preg_match('/^(?:< )?\S+ \$/u', $text, $sum) ? $sum[0] : explode(' ', $text)[0];
        }, ['sheets', 'languages', 'calls', 'cost']);
    }

    private function waitingSheets(int $count): void
    {
        for ($number = 1; $number <= $count; ++$number) {
            $this->importRow('S'.$number, ['Désignation' => 'Source '.$number, 'Taille' => 'M']);
        }
    }

    /**
     * @return list<int>
     */
    private function waitingProducts(int $count): array
    {
        $ids = [];

        for ($number = 1; $number <= $count; ++$number) {
            $ids[] = $this->createCategorisedProduct('W'.uniqid().$number, false, 'Waiting '.$number);
        }

        return $ids;
    }

    private function transport(): InMemoryTransport
    {
        $transport = static::getContainer()->get('messenger.transport.async_heavy');
        self::assertInstanceOf(InMemoryTransport::class, $transport, 'the tests queue in memory');

        return $transport;
    }

    private function assignRanges(): void
    {
        $connection = (new AiConnection())->setCode('screen-'.uniqid())->setTitle('Screen')->setProvider('openai_compatible')->setJurisdiction('eu')->setActive(true);
        $connection->save();

        foreach ([['standard', '3', '15'], ['fast', '0.25', '1.25']] as [$tier, $input, $output]) {
            $model = (new AiModel())->setProvider('openai_compatible')->setName('screen-'.$tier.'-'.uniqid())->setInputPrice($input)->setOutputPrice($output)->setCurrency('USD')->setSupportsStructuredOutput(true)->setActive(true);
            $model->save();
            (new AiTierAssignment())->setTier($tier)->setConnectionId($connection->getId())->setModelId($model->getId())->save();
        }
    }
}
