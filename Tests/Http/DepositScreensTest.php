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
use CatalogAssistant\Analysis\Run\RunAnalysis;
use CatalogAssistant\Analysis\SeriesRepository;
use CatalogAssistant\Model\AnalysisRunQuery;
use CatalogAssistant\Model\DepositQuery;
use CatalogAssistant\Model\Map\AnalysisRunTableMap;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CatalogAssistant\Tests\Ai\ScriptedGateway;
use CatalogAssistant\Tests\Ai\SpendingGateway;
use CsvImporter\Image\ImagePass;
use CsvImporter\Job\ImportJobRepository;
use CsvImporter\Model\CsvImporterJobQuery;
use CsvImporter\Report\ReportMessage;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Core\Security\AccessManager;
use Thelia\Domain\Ai\Exception\AiBudgetExceededException;
use Thelia\Model\Lang;
use Thelia\Model\LangQuery;

final class DepositScreensTest extends DepositScreenTestCase
{
    private const HEADER = "Référence;Désignation;Famille;Marque;Prix achat HT;Stock;Poids (g);EAN;Taille\n";
    private const TARIFF = "Référence;Désignation;Famille;Marque;Prix achat HT;Stock;Poids (g);EAN;Taille;Descriptif\nCA-100-S;CASQUE JET ABS;CASQUES JET;Acme;40,00;5;1250;;S;Jet helmet\nCA-100-M;CASQUE JET ABS;CASQUES JET;Acme;40,00;5;1250;;M;Jet helmet\n";
    private const FEATURES = "Référence;Caractéristique;Valeur\nCA-100-S;Couleur;NR\nCA-100-M;Couleur;NR\nCA-100-S;Matière;ABS\n";
    private const UNKNOWN = "Référence;Désignation;Famille;Taille;Prix achat;Marque\nHJ-1-S;Casque jet ABS 1;CASQUES JET;S;40,50;ACME\nHJ-1-M;Casque jet ABS 1;CASQUES JET;M;41,50;ACME\nHJ-2-M;Casque jet ABS 2;CASQUES JET;M;42,50;ACME\n";

    public function testTheFormIsOfferedOnlyToWhoMayCreate(): void
    {
        $this->loginAs($this->moduleAdmin([AccessManager::VIEW]));
        $page = $this->get('/admin/catalog-assistant/deposit');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $page->filter('[data-testid="catalog-assistant-deposit-form"]'));
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-deposit-readonly"]'));

        $this->loginAs($this->moduleAdmin([AccessManager::VIEW, AccessManager::CREATE]));
        $page = $this->get('/admin/catalog-assistant/deposit');
        self::assertCount(1, $page->filter('form[data-testid="catalog-assistant-deposit-form"][enctype="multipart/form-data"]'));
        self::assertCount(1, $page->filter('input[type="file"][multiple][name="files[]"]'));
    }

    public function testNoKnownSupplierIsChosenInPlaceOfTheMerchant(): void
    {
        $this->loginAs($this->factory->admin());
        $choice = '[data-testid="catalog-assistant-deposit-supplier"]';
        self::assertSame(['new'], $this->get('/admin/catalog-assistant/deposit')->filter($choice.' option')->extract(['value']), 'without a known supplier, the new one is the only choice');

        $model = $this->savedModel();

        $page = $this->get('/admin/catalog-assistant/deposit');
        self::assertCount(1, $page->filter($choice.'[required]'));
        self::assertSame(['', (string) $model->id, 'new'], $page->filter($choice.' option')->extract(['value']));
        self::assertSame('', $page->filter('form[data-testid="catalog-assistant-deposit-form"]')->form()->get('supplier')->getValue());
    }

    public function testTwoFilesAreDepositedAndTheirNamesAreShownEscaped(): void
    {
        $this->loginAs($this->factory->admin());

        $id = $this->depositFiles(['<img src=x onerror=alert(1)>.csv' => self::HEADER."A-1;Casque;Casques;Acme;40,00;1;1;;S\n", 'stock.csv' => "Référence;Stock\nA-1;3\n"]);
        $page = $this->get('/admin/catalog-assistant/deposit/'.$id);

        self::assertResponseIsSuccessful();
        self::assertCount(2, $page->filter('[data-testid="catalog-assistant-deposit-file"]'));
        self::assertSame('<img src=x onerror=alert(1)>.csv', $page->filter('[data-testid="catalog-assistant-deposit-file-name"]')->first()->text());
        self::assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;.csv', (string) $this->client->getResponse()->getContent());
        self::assertStringNotContainsString('<img src=x', (string) $this->client->getResponse()->getContent());
        self::assertSame(1, DepositQuery::create()->count());
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-deposit-unknown"]'));
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-deposit-analyse"]'));
        self::assertCount(0, $page->filter('[data-testid="catalog-assistant-deposit-import-card"]'), 'a new supplier has no model to simulate with');
        self::assertStringContainsString('Tarif supplier', $page->filter('[data-testid="catalog-assistant-deposit-supplier"]')->text());
    }

    public function testADepositThatLooksLikeAKnownSupplierIsRecognisedAndTwoLookalikesAreAmbiguous(): void
    {
        $this->loginAs($this->factory->admin());
        $this->savedModel();

        $page = $this->get('/admin/catalog-assistant/deposit/'.$this->depositFiles(['acme_tarif_2026.csv' => self::TARIFF, 'acme_caracteristiques_2026.csv' => self::FEATURES]));
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-deposit-recognized"]'));
        self::assertStringContainsString('Acme Distribution', $page->filter('[data-testid="catalog-assistant-deposit-recognized"]')->text());

        $this->savedModel('Acme Distribution twin');

        $page = $this->get('/admin/catalog-assistant/deposit/'.$this->depositFiles(['acme_tarif_2026.csv' => self::TARIFF, 'acme_caracteristiques_2026.csv' => self::FEATURES], 'new', 'Another name'));
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-deposit-ambiguous"]'));
        self::assertCount(2, $page->filter('[data-testid="catalog-assistant-deposit-candidate"]'));
    }

    public function testAChosenSupplierIsShownAsChosenEvenWhenTwoSuppliersHaveTheSameHeaders(): void
    {
        $this->loginAs($this->factory->admin());
        $this->savedModel();
        $twin = $this->savedModel('Acme Distribution twin');

        $page = $this->get('/admin/catalog-assistant/deposit/'.$this->depositFiles(['acme_tarif_2026.csv' => self::TARIFF, 'acme_caracteristiques_2026.csv' => self::FEATURES], (string) $twin->id));

        self::assertCount(0, $page->filter('[data-testid="catalog-assistant-deposit-ambiguous"]'), 'a supplier was chosen: nothing is left to tell apart');
        self::assertStringContainsString('Acme Distribution twin', $page->filter('[data-testid="catalog-assistant-deposit-chosen"]')->text());
        self::assertStringContainsString('Acme Distribution', $page->filter('[data-testid="catalog-assistant-deposit-alike"] + ul')->text(), 'the other model is only information');
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-deposit-candidate"]'), 'the chosen model is not listed among the look-alikes');
        self::assertStringNotContainsString('Acme Distribution twin', $page->filter('[data-testid="catalog-assistant-deposit-candidate"]')->text());
    }

    public function testADepositForAKnownSupplierIsAttachedToItsModel(): void
    {
        $this->loginAs($this->factory->admin());
        $model = $this->savedModel();

        $id = $this->depositFiles(['acme_tarif_2026.csv' => self::TARIFF], (string) $model->id);
        $page = $this->get('/admin/catalog-assistant/deposit/'.$id);

        self::assertSame($model->id, DepositQuery::create()->findPk($id)->getSupplierModelId());
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-deposit-import-card"]'));
    }

    public function testARefusedDepositKeepsNothingAndSaysWhy(): void
    {
        $this->loginAs($this->factory->admin());
        $token = $this->token();
        $folders = glob((string) static::getContainer()->getParameter('kernel.project_dir').'/var/catalog-assistant/deposits/*') ?: [];

        $files = [];
        foreach (range(1, 101) as $number) {
            $files[] = $this->upload('f'.$number.'.csv', "a;b\n1;2\n");
        }

        $this->post('/admin/catalog-assistant/deposit', ['_token' => $token, 'supplier' => 'new', 'model_name' => 'Too many'], ['files' => $files]);
        self::assertResponseRedirects('/admin/catalog-assistant/deposit');
        $this->client->followRedirect();
        self::assertStringContainsString('Choose between 1 and 100 files', $this->client->getCrawler()->filter('[data-testid="bo-flash-error"]')->text());

        $this->post('/admin/catalog-assistant/deposit', ['_token' => $token, 'supplier' => 'new', 'model_name' => 'Exe'], ['files' => [$this->upload('virus.exe', 'MZ')]]);
        $this->client->followRedirect();
        self::assertStringContainsString('must be a .csv, .tsv, .txt or .xlsx file', $this->client->getCrawler()->filter('[data-testid="bo-flash-error"]')->text());

        $this->post('/admin/catalog-assistant/deposit', ['_token' => $token, 'supplier' => '', 'model_name' => ''], ['files' => [$this->upload('a.csv', "a;b\n1;2\n")]]);
        $this->client->followRedirect();
        self::assertStringContainsString('Choose a known supplier or give the name of a new one', $this->client->getCrawler()->filter('[data-testid="bo-flash-error"]')->text());

        self::assertSame(0, DepositQuery::create()->count());
        self::assertSame($folders, glob((string) static::getContainer()->getParameter('kernel.project_dir').'/var/catalog-assistant/deposits/*') ?: [], 'no folder was left behind');
    }

    public function testAnUnknownDepositIsNotFoundOnEveryRoute(): void
    {
        $this->loginAs($this->factory->admin());
        $token = $this->token();

        $this->get('/admin/catalog-assistant/deposit/999999');
        self::assertResponseStatusCodeSame(404);

        foreach (['analyse', 'simulate', 'import'] as $action) {
            $this->post('/admin/catalog-assistant/deposit/999999/'.$action, ['_token' => $token, 'confirm' => '1']);
            self::assertResponseStatusCodeSame(404, $action);
        }

        self::assertSame([], $this->bus->messages);
        self::assertSame([], $this->starter->started);
    }

    public function testEveryWriteOfTheDepositIsGuarded(): void
    {
        $this->loginAs($this->factory->admin());
        $model = $this->savedModel();
        $id = $this->depositFiles(['acme_tarif_2026.csv' => self::TARIFF, 'acme_caracteristiques_2026.csv' => self::FEATURES], (string) $model->id);
        $counts = fn (): array => [DepositQuery::create()->count(), AnalysisRunQuery::create()->count(), \count($this->bus->messages), CsvImporterJobQuery::create()->count(), \count($this->starter->started), DepositQuery::create()->findPk($id)?->getImportJobId()];

        $this->assertWriteIsGuarded('/admin/catalog-assistant/deposit', AccessManager::CREATE, ['supplier' => 'new', 'model_name' => 'Guarded'], $counts);
        $this->assertWriteIsGuarded('/admin/catalog-assistant/deposit/'.$id.'/analyse', AccessManager::CREATE, [], $counts);
        $this->assertWriteIsGuarded('/admin/catalog-assistant/deposit/'.$id.'/simulate', AccessManager::CREATE, [], $counts);

        $this->loginAs($this->factory->admin());
        $this->simulate($id);
        $this->finish($this->jobOf($id, 'SimulationJobId'));

        $this->assertWriteIsGuarded('/admin/catalog-assistant/deposit/'.$id.'/import', AccessManager::UPDATE, ['confirm' => '1'], $counts, [AccessManager::VIEW, AccessManager::CREATE]);
    }

    public function testEveryScreenRefusesWhoHoldsNoRightOnTheModule(): void
    {
        $this->loginAs($this->factory->admin());
        $model = $this->savedModel();
        $deposit = $this->depositFiles(['acme_tarif_2026.csv' => self::TARIFF], (string) $model->id);
        $series = (new SeriesRepository())->create('Any supplier', 'en_US', null, null, [new Proposal(ProposalKind::Column, 'Other', 'Other', [], ['field' => 'ignore'], [], 0.5, 'Unclear', 1)]);
        $screens = ['/admin/catalog-assistant/deposit', '/admin/catalog-assistant/deposit/'.$deposit, '/admin/catalog-assistant/series/'.$series, '/admin/catalog-assistant/model/'.$model->id.'/features'];

        $this->loginAs($this->factory->restrictedAdmin([]));

        foreach ($screens as $screen) {
            $this->get($screen);
            self::assertResponseStatusCodeSame(403, $screen);
            self::assertStringNotContainsString('Any supplier', (string) $this->client->getResponse()->getContent());
        }

        $this->loginAs($this->moduleAdmin([AccessManager::CREATE]));

        foreach ($screens as $screen) {
            $this->get($screen);
            self::assertResponseStatusCodeSame(403, $screen.' needs the right to view');
        }

        $this->loginAs($this->moduleAdmin([AccessManager::VIEW]));

        foreach ($screens as $screen) {
            $this->get($screen);
            self::assertResponseIsSuccessful($screen);
        }
    }

    public function testTheAnalysisIsQueuedAndTheScreenSaysWhenNoWorkerTookIt(): void
    {
        $this->loginAs($this->factory->admin());
        $id = $this->depositFiles(['tarif.csv' => self::UNKNOWN]);

        $this->post('/admin/catalog-assistant/deposit/'.$id.'/analyse', ['_token' => $this->token()]);
        self::assertResponseRedirects('/admin/catalog-assistant/deposit/'.$id);
        $page = $this->get('/admin/catalog-assistant/deposit/'.$id);

        $run = AnalysisRunQuery::create()->findOne();
        self::assertSame('queued', $run->getStatus());
        self::assertSame(1, \count($this->bus->messages));
        self::assertInstanceOf(RunAnalysis::class, $this->bus->messages[0]);
        self::assertSame((int) $run->getId(), $this->bus->messages[0]->runId);
        self::assertSame(Lang::getDefaultLanguage()->getLocale(), $run->getLocale(), 'the language of the run is the language of the admin, here the default one');
        self::assertSame('queued', $page->filter('[data-testid="catalog-assistant-deposit-analysis-status"]')->attr('data-status'));
        self::assertCount(0, $page->filter('[data-testid="catalog-assistant-deposit-no-worker"]'), 'a run that just started is not late');
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-deposit-refresh"]'));
        self::assertStringContainsString('http-equiv="refresh"', (string) $this->client->getResponse()->getContent());

        AnalysisRunQuery::create()->filterById($run->getId())->update(['CreatedAt' => (new \DateTimeImmutable('-2 minutes'))->format('Y-m-d H:i:s')]);
        AnalysisRunTableMap::clearInstancePool();
        $page = $this->get('/admin/catalog-assistant/deposit/'.$id);

        self::assertSame('bin/console messenger:consume async_heavy', $page->filter('[data-testid="catalog-assistant-deposit-command"]')->text());
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-deposit-resume"]'));

        $this->post('/admin/catalog-assistant/deposit/'.$id.'/analyse', ['_token' => $this->token(), 'resume' => '1']);
        self::assertSame(2, \count($this->bus->messages), 'the run is handed out again, not duplicated');
        self::assertSame(1, AnalysisRunQuery::create()->count());

        $this->post('/admin/catalog-assistant/deposit/'.$id.'/analyse', ['_token' => $this->token()]);
        $this->client->followRedirect();
        self::assertStringContainsString('already waiting or running', $this->client->getCrawler()->filter('[data-testid="bo-flash-error"]')->text());
        self::assertSame(1, AnalysisRunQuery::create()->count(), 'a run is alive: no second one');
    }

    public function testAnAnalysisThatFailsShowsItsMessageAndCanBeTriedAgainLater(): void
    {
        $this->loginAs($this->factory->admin());
        $this->createTheShop();
        $id = $this->depositFiles(['tarif.csv' => self::UNKNOWN]);
        $this->gateway->script = new ScriptedGateway([new AiBudgetExceededException('The budget is spent')]);

        $this->post('/admin/catalog-assistant/deposit/'.$id.'/analyse', ['_token' => $this->token()]);
        $this->runQueuedAnalysis();
        $page = $this->get('/admin/catalog-assistant/deposit/'.$id);

        self::assertSame('failed', $page->filter('[data-testid="catalog-assistant-deposit-analysis-status"]')->attr('data-status'));
        self::assertStringContainsString('The AI budget of the shop is spent', $page->filter('[data-testid="catalog-assistant-deposit-analysis-error"]')->text());
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-deposit-retry-later"]'));
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-deposit-resume"]'));
        self::assertCount(0, $page->filter('[data-testid="catalog-assistant-deposit-series-link"]'));

        $this->post('/admin/catalog-assistant/deposit/'.$id.'/analyse', ['_token' => $this->token(), 'resume' => '1']);
        $page = $this->get('/admin/catalog-assistant/deposit/'.$id);

        self::assertSame('queued', $page->filter('[data-testid="catalog-assistant-deposit-analysis-status"]')->attr('data-status'));
        self::assertSame(2, \count($this->bus->messages));
        self::assertSame(1, AnalysisRunQuery::create()->count());
    }

    public function testAnAnalysisPastTheCeilingOfTheModuleSendsNothingAndSaysWhatToDo(): void
    {
        $this->loginAs($this->factory->admin());
        $this->createTheShop();
        $id = $this->depositFiles(['tarif.csv' => self::UNKNOWN]);
        SpendingGateway::spend('2');
        $script = new ScriptedGateway([]);
        $this->gateway->script = $script;

        $this->post('/admin/catalog-assistant/deposit/'.$id.'/analyse', ['_token' => $this->token()]);
        $this->runQueuedAnalysis();
        $page = $this->get('/admin/catalog-assistant/deposit/'.$id);

        self::assertStringContainsString('Raise it in the settings of the module', $page->filter('[data-testid="catalog-assistant-deposit-analysis-error"]')->text());
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-deposit-retry-later"]'));
        self::assertSame([], $script->requests);
    }

    public function testARunWhoseWorkerWasLostCanBeStartedAgain(): void
    {
        $this->loginAs($this->factory->admin());
        $id = $this->depositFiles(['tarif.csv' => self::UNKNOWN]);
        $this->post('/admin/catalog-assistant/deposit/'.$id.'/analyse', ['_token' => $this->token()]);
        $run = AnalysisRunQuery::create()->findOne();
        AnalysisRunQuery::create()->filterById($run->getId())->update(['Status' => 'running', 'OwnerToken' => 'gone', 'HeartbeatAt' => (new \DateTimeImmutable('-2 hours'))->format('Y-m-d H:i:s')]);
        AnalysisRunTableMap::clearInstancePool();

        $page = $this->get('/admin/catalog-assistant/deposit/'.$id);

        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-deposit-stale"]'));
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-deposit-analyse"]'));
        self::assertCount(0, $page->filter('[data-testid="catalog-assistant-deposit-resume"]'));

        $this->post('/admin/catalog-assistant/deposit/'.$id.'/analyse', ['_token' => $this->token()]);

        self::assertSame(2, AnalysisRunQuery::create()->count(), 'the lost run is given up and a new one waits');
    }

    public function testTheDepositPageOfADepositWhoseFileIsGoneStillAnswers(): void
    {
        $this->loginAs($this->factory->admin());
        $id = $this->depositFiles(['tarif.csv' => self::UNKNOWN]);
        $files = json_decode(DepositQuery::create()->findPk($id)->getFiles(), true, 16, \JSON_THROW_ON_ERROR);
        unlink($files[0]['path']);

        $page = $this->get('/admin/catalog-assistant/deposit/'.$id);

        self::assertResponseIsSuccessful();
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-deposit-files-missing"]'));
    }

    public function testShowingTheScreensCallsNoAiAndWritesNothing(): void
    {
        $this->loginAs($this->factory->admin());
        $model = $this->savedModel();
        $id = $this->depositFiles(['acme_tarif_2026.csv' => self::TARIFF, 'acme_caracteristiques_2026.csv' => self::FEATURES], (string) $model->id);
        $state = fn (): array => [DepositQuery::create()->count(), AnalysisRunQuery::create()->count(), CsvImporterJobQuery::create()->count(), \count($this->gateway->script->requests), \count($this->bus->messages)];
        $before = $state();

        foreach (['/admin/catalog-assistant/deposit', '/admin/catalog-assistant/deposit/'.$id, '/admin/catalog-assistant/deposit/'.$id.'?round=3'] as $uri) {
            $this->get($uri);
            self::assertResponseIsSuccessful($uri);
            self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        }

        self::assertSame($before, $state());
    }

    public function testASimulationNeedsAModelAndAnImportNeedsASimulationAndTheBox(): void
    {
        $this->loginAs($this->factory->admin());
        $token = $this->token();
        $unknown = $this->depositFiles(['tarif.csv' => self::UNKNOWN]);

        $this->post('/admin/catalog-assistant/deposit/'.$unknown.'/simulate', ['_token' => $token]);
        $this->client->followRedirect();
        self::assertStringContainsString('has no supplier model', $this->client->getCrawler()->filter('[data-testid="bo-flash-error"]')->text());
        self::assertSame([], $this->starter->started);

        $model = $this->savedModel();
        $id = $this->depositFiles(['acme_tarif_2026.csv' => self::TARIFF, 'acme_caracteristiques_2026.csv' => self::FEATURES], (string) $model->id);

        $this->post('/admin/catalog-assistant/deposit/'.$id.'/import', ['_token' => $token, 'confirm' => '1']);
        $this->client->followRedirect();
        self::assertStringContainsString('has not been simulated', $this->client->getCrawler()->filter('[data-testid="bo-flash-error"]')->text());

        $page = $this->get('/admin/catalog-assistant/deposit/'.$id);
        self::assertCount(0, $page->filter('[data-testid="catalog-assistant-deposit-import-form"]'), 'no import form before a simulation');

        $this->simulate($id);
        self::assertCount(1, $this->starter->started);
        $simulation = $this->jobOf($id, 'SimulationJobId');
        self::assertSame(1, (int) $simulation->getDryRun());

        $this->post('/admin/catalog-assistant/deposit/'.$id.'/import', ['_token' => $token, 'confirm' => '1']);
        $this->client->followRedirect();
        self::assertStringContainsString('not finished', $this->client->getCrawler()->filter('[data-testid="bo-flash-error"]')->text());

        $this->finish($simulation);
        $page = $this->get('/admin/catalog-assistant/deposit/'.$id);
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-deposit-import-form"]'));
        self::assertSame('/admin/csv-importer/job/'.$simulation->getId(), $page->filter('[data-testid="catalog-assistant-deposit-simulation-link"]')->attr('href'));
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-deposit-simulation-right"]'));

        $this->post('/admin/catalog-assistant/deposit/'.$id.'/import', ['_token' => $token]);
        $this->client->followRedirect();
        self::assertStringContainsString('Tick the box', $this->client->getCrawler()->filter('[data-testid="bo-flash-error"]')->text());
        self::assertNull(DepositQuery::create()->findPk($id)->getImportJobId());

        $this->post('/admin/catalog-assistant/deposit/'.$id.'/import', ['_token' => $token, 'confirm' => '1']);
        self::assertResponseRedirects('/admin/catalog-assistant/deposit/'.$id);
        $this->runQueuedDepositPreparation();
        $import = $this->jobOf($id, 'ImportJobId');
        self::assertSame(0, (int) $import->getDryRun());
        self::assertCount(2, $this->starter->started);

        $this->post('/admin/catalog-assistant/deposit/'.$id.'/import', ['_token' => $token, 'confirm' => '1']);
        $this->client->followRedirect();
        self::assertStringContainsString('already started', $this->client->getCrawler()->filter('[data-testid="bo-flash-error"]')->text());
        self::assertCount(2, $this->starter->started, 'a second import is refused');

        $this->finish($import);
        $page = $this->get('/admin/catalog-assistant/deposit/'.$id);
        self::assertSame('/admin/catalog-assistant/model/'.$model->id.'/writing', $page->filter('[data-testid="catalog-assistant-deposit-writing-link"]')->attr('href'));
        self::assertSame('/admin/catalog-assistant/model/'.$model->id.'/review', $page->filter('[data-testid="catalog-assistant-deposit-review-link"]')->attr('href'));
        self::assertCount(0, $page->filter('[data-testid="catalog-assistant-deposit-import-form"]'));
    }

    public function testASimulationThatOnlyAddsImagesStillOffersTheImport(): void
    {
        $this->loginAs($this->factory->admin());
        $model = $this->savedModel();
        $id = $this->depositFiles(['acme_tarif_2026.csv' => self::TARIFF, 'acme_caracteristiques_2026.csv' => self::FEATURES], (string) $model->id);

        $this->simulate($id);
        $simulation = $this->jobOf($id, 'SimulationJobId');
        $this->finish($simulation, created: 0);
        (new ImportJobRepository())->addLine($simulation, 0, 'info', null, new ReportMessage('Images: %remote addresses would be downloaded, %refused refused', ['%remote' => '3', '%refused' => '0', ImagePass::TO_WRITE => '3']));

        $page = $this->get('/admin/catalog-assistant/deposit/'.$id);

        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-deposit-import-form"]'));
        self::assertCount(0, $page->filter('[data-testid="catalog-assistant-deposit-import-nothing"]'));
    }

    public function testASimulationThatCreatesAndUpdatesNothingOffersNoImportAndSaysWhy(): void
    {
        $this->loginAs($this->factory->admin());
        $token = $this->token();
        $model = $this->savedModel();
        $id = $this->depositFiles(['acme_tarif_2026.csv' => self::TARIFF, 'acme_caracteristiques_2026.csv' => self::FEATURES], (string) $model->id);

        $this->simulate($id);
        $simulation = $this->jobOf($id, 'SimulationJobId');
        $this->finish($simulation, created: 0, failed: 20);

        $page = $this->get('/admin/catalog-assistant/deposit/'.$id);
        self::assertCount(0, $page->filter('[data-testid="catalog-assistant-deposit-import-form"]'));
        self::assertStringContainsString('rows refused: 20', $page->filter('[data-testid="catalog-assistant-deposit-import-nothing"]')->text());

        $this->import($id);
        self::assertStringContainsString('nothing to import', $this->get('/admin/catalog-assistant/deposit/'.$id)->filter('[data-testid="catalog-assistant-deposit-preparation-error"]')->text());
        self::assertNull(DepositQuery::create()->findPk($id)->getImportJobId());
        self::assertCount(1, $this->starter->started, 'no import is started');
    }

    public function testAnImportThatWroteNothingIsNotShownAsASuccess(): void
    {
        $this->loginAs($this->factory->admin());
        $token = $this->token();
        $model = $this->savedModel();
        $id = $this->depositFiles(['acme_tarif_2026.csv' => self::TARIFF, 'acme_caracteristiques_2026.csv' => self::FEATURES], (string) $model->id);

        $this->simulate($id);
        $this->finish($this->jobOf($id, 'SimulationJobId'));
        $this->import($id);
        $import = $this->jobOf($id, 'ImportJobId');
        $this->finish($import, created: 0, failed: 20);

        $page = $this->get('/admin/catalog-assistant/deposit/'.$id);
        self::assertStringContainsString('No product was written (rows refused: 20', $page->filter('[data-testid="catalog-assistant-deposit-import-empty"]')->text());
        self::assertCount(0, $page->filter('[data-testid="catalog-assistant-deposit-next"]'));

        $this->finish($import);
        $page = $this->get('/admin/catalog-assistant/deposit/'.$id);
        self::assertCount(0, $page->filter('[data-testid="catalog-assistant-deposit-import-empty"]'));
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-deposit-next"]'));
    }

    public function testTheAnalysisWritesItsReasonsInTheLanguageOfTheAdminWhoStartedIt(): void
    {
        $this->getService('event_dispatcher')->addListener(KernelEvents::REQUEST, static function (RequestEvent $event): void {
            $session = $event->getRequest()->hasSession(true) ? $event->getRequest()->getSession() : null;
            $lang = LangQuery::create()->findOneByLocale('es_ES');

            if ($session instanceof Session && null !== $lang) {
                $session->setAdminLang($lang);
            }
        }, 199);
        $this->loginAs($this->factory->admin());
        $this->createTheShop();
        $this->gateway->script = new ScriptedGateway($this->seriesAnswers());
        $id = $this->depositFiles(['tarif.csv' => self::UNKNOWN]);

        $this->post('/admin/catalog-assistant/deposit/'.$id.'/analyse', ['_token' => $this->token()]);
        $this->runQueuedAnalysis();

        self::assertSame('es_ES', AnalysisRunQuery::create()->findOne()->getLocale());
        self::assertStringContainsString('Write every reason in the language Spanish (es_ES).', $this->gateway->script->requests[0]->messages[0]->content);
    }

    public function testTheWholePathFromTheFilesToTheImportOfANewSupplier(): void
    {
        $this->loginAs($this->factory->admin());
        $this->createTheShop();
        $this->gateway->script = new ScriptedGateway($this->seriesAnswers());

        $id = $this->depositFiles(['tarif.csv' => self::UNKNOWN]);
        $this->post('/admin/catalog-assistant/deposit/'.$id.'/analyse', ['_token' => $this->token()]);
        $this->runQueuedAnalysis();
        $page = $this->get('/admin/catalog-assistant/deposit/'.$id);

        self::assertSame('done', $page->filter('[data-testid="catalog-assistant-deposit-analysis-status"]')->attr('data-status'));
        self::assertSame('$0.02', $page->filter('[data-testid="catalog-assistant-deposit-cost-value"]')->text(), 'a sum of money in the language of the page');
        self::assertSame('2', $page->filter('[data-testid="catalog-assistant-deposit-requests-value"]')->text());
        self::assertCount(2, $this->gateway->script->requests);
        $series = $page->filter('[data-testid="catalog-assistant-deposit-series-link"]');
        self::assertCount(1, $series);

        $page = $this->get((string) $series->attr('href'));
        self::assertResponseIsSuccessful();
        $headers = $page->filter('[data-testid="catalog-assistant-series-column-header"]')->each(static fn (Crawler $node): string => trim($node->text()));
        self::assertSame(['Référence', 'Désignation', 'Famille', 'Taille', 'Prix achat', 'Marque'], $headers);
        $examples = $page->filter('[data-testid="catalog-assistant-series-column"]')->first()->filter('[data-testid="catalog-assistant-series-column-examples"] .badge')->each(static fn (Crawler $node): string => trim($node->text()));
        self::assertSame(['HJ-1-S', 'HJ-1-M', 'HJ-2-M'], $examples, 'three values of the file');
        self::assertStringContainsString('Reference', $page->filter('[data-testid="catalog-assistant-series-column-target"]')->first()->text());
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-series-column"]')->first()->filter('[data-testid="catalog-assistant-series-column-proposed"]'), 'a target not answered yet is shown as proposed');
        self::assertGreaterThan(1, $page->filter('[data-testid="catalog-assistant-series-question"]')->count());
        $seriesUri = (string) $series->attr('href');

        $this->post($seriesUri.'/accept-all', ['_token' => $this->token()]);
        $this->client->followRedirect();
        self::assertStringContainsString('answered as proposed', $this->client->getCrawler()->filter('[data-testid="bo-flash-success"]')->text());
        $page = $this->get($seriesUri);
        self::assertCount(2, $page->filter('[data-testid="catalog-assistant-series-question"]'), 'the grouping is under the threshold, and the price that looks like a purchase price is never accepted in a block');
        self::assertSame('Reference', trim($page->filter('[data-testid="catalog-assistant-series-column-target"]')->first()->text()), 'the answered column is written in the model');
        self::assertSame(['grouping', 'column'], $page->filter('[data-testid="catalog-assistant-series-question"]')->each(static fn (Crawler $node): ?string => $node->attr('data-kind')));

        $this->post($seriesUri.'/finish', ['_token' => $this->token()]);
        $this->client->followRedirect();
        self::assertStringContainsString('purchase price', $this->client->getCrawler()->filter('[data-testid="bo-flash-error"]')->text());
        self::assertNull((new SupplierModelRepository())->findByName('Tarif supplier'));

        $this->post($seriesUri.'/answer', ['_token' => $this->token(), 'question' => $page->filter('[data-testid="catalog-assistant-series-question"][data-kind="grouping"]')->attr('data-question'), 'answer' => ['accept' => '1']]);
        $this->client->followRedirect();
        self::assertCount(1, $this->client->getCrawler()->filter('[data-testid="catalog-assistant-series-question"]'), 'the price is still to answer');
        $this->post($seriesUri.'/finish', ['_token' => $this->token()]);
        $this->client->followRedirect();
        self::assertStringContainsString('purchase price', $this->client->getCrawler()->filter('[data-testid="bo-flash-error"]')->text());

        $this->post($seriesUri.'/answer', ['_token' => $this->token(), 'question' => $page->filter('[data-testid="catalog-assistant-series-question"][data-kind="column"]')->attr('data-question'), 'choice' => 'as-is']);
        $this->client->followRedirect();
        self::assertCount(0, $this->client->getCrawler()->filter('[data-testid="catalog-assistant-series-question"]'));

        $this->post($seriesUri.'/finish', ['_token' => $this->token()]);
        self::assertResponseRedirects('/admin/catalog-assistant/deposit/'.$id);
        $model = (new SupplierModelRepository())->findByName('Tarif supplier');
        self::assertNotNull($model);
        self::assertSame($model->id, DepositQuery::create()->findPk($id)->getSupplierModelId(), 'the deposit belongs to the model its analysis made');

        $page = $this->client->followRedirect();
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-deposit-simulate"]'));

        $this->post('/admin/catalog-assistant/deposit/'.$id.'/simulate', ['_token' => $this->token()]);
        self::assertResponseRedirects('/admin/catalog-assistant/deposit/'.$id);
        $this->runQueuedDepositPreparation();
        self::assertCount(1, $this->starter->started);
        $simulation = $this->jobOf($id, 'SimulationJobId');
        $this->finish($simulation);
        $page = $this->get('/admin/catalog-assistant/deposit/'.$id);
        self::assertSame('/admin/csv-importer/job/'.$simulation->getId(), $page->filter('[data-testid="catalog-assistant-deposit-simulation-link"]')->attr('href'));

        $this->import($id);
        self::assertCount(2, $this->starter->started);
        self::assertNotNull(DepositQuery::create()->findPk($id)->getImportJobId());
    }
}
