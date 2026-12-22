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

use CatalogAssistant\Deposit\DepositRepository;
use CatalogAssistant\Deposit\Run\ImportRunRepository;
use CatalogAssistant\Deposit\Run\RunDepositImport;
use CatalogAssistant\Deposit\Run\RunDepositImportHandler;
use CatalogAssistant\Model\AnalysisRunQuery;
use CatalogAssistant\Model\DepositQuery;
use CatalogAssistant\Model\Map\DepositTableMap;
use CatalogAssistant\Tests\Ai\ScriptedGateway;
use CsvImporter\Import\ImportMode;
use CsvImporter\Job\ImportJobRepository;
use CsvImporter\Job\JobStatus;
use CsvImporter\Mapping\CatalogField;
use CsvImporter\Mapping\ColumnTarget;
use CsvImporter\Mapping\ImportMapping;
use CsvImporter\Profile\ImportProfile;
use CsvImporter\Profile\ProfileRepository;
use CsvImporter\Report\ReportMessage;
use Propel\Runtime\Propel;
use Thelia\Core\Security\AccessManager;

/**
 * The page of a deposit while its simulation or its import is prepared by a worker.
 */
final class DepositPreparationScreenTest extends DepositScreenTestCase
{
    private const TARIFF = "Référence;Désignation;Famille;Marque;Prix achat HT;Stock;Poids (g);EAN;Taille;Descriptif\nCA-100-S;CASQUE JET ABS;CASQUES JET;Acme;40,00;5;1250;;S;Jet helmet\n";
    private const FEATURES = "Référence;Caractéristique;Valeur\nCA-100-S;Couleur;NR\nCA-100-S;Matière;ABS\n";

    private function depositOfKnownSupplier(): int
    {
        $this->loginAs($this->factory->admin());

        return $this->depositFiles(['acme_tarif_2026.csv' => self::TARIFF, 'acme_caracteristiques_2026.csv' => self::FEATURES], (string) $this->savedModel()->id);
    }

    public function testTheRequestAnswersAtOnceAndThePageSaysTheSimulationIsPreparedAndFollowsIt(): void
    {
        $id = $this->depositOfKnownSupplier();

        $this->post('/admin/catalog-assistant/deposit/'.$id.'/simulate', ['_token' => $this->token()]);

        self::assertResponseRedirects('/admin/catalog-assistant/deposit/'.$id);
        self::assertSame([], $this->starter->started, 'nothing is merged in the request');

        $page = $this->get('/admin/catalog-assistant/deposit/'.$id);
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-deposit-preparing"]'));
        self::assertCount(1, $page->filter('meta[http-equiv="refresh"]'));
        self::assertCount(0, $page->filter('[data-testid="catalog-assistant-deposit-simulate"]'), 'no second launch is offered');
        self::assertCount(0, $page->filter('[data-testid="catalog-assistant-deposit-file-remove-0"]'));

        $this->runQueuedDepositPreparation();
        $page = $this->get('/admin/catalog-assistant/deposit/'.$id);
        self::assertCount(0, $page->filter('[data-testid="catalog-assistant-deposit-preparing"]'));
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-deposit-simulation-status"]'));
    }

    public function testThePageSaysTheImportIsPreparedAndOffersNoSecondOne(): void
    {
        $id = $this->depositOfKnownSupplier();
        $this->simulate($id);
        $this->finish($this->jobOf($id, 'SimulationJobId'));

        $this->post('/admin/catalog-assistant/deposit/'.$id.'/import', ['_token' => $this->token(), 'confirm' => '1']);
        $page = $this->get('/admin/catalog-assistant/deposit/'.$id);

        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-deposit-preparing"]'));
        self::assertCount(0, $page->filter('[data-testid="catalog-assistant-deposit-import-form"]'));

        $this->post('/admin/catalog-assistant/deposit/'.$id.'/import', ['_token' => $this->token(), 'confirm' => '1']);
        $this->client->followRedirect();
        self::assertStringContainsString('already started', $this->client->getCrawler()->filter('[data-testid="bo-flash-error"]')->text());

        $this->runQueuedDepositPreparation();
        self::assertCount(2, $this->starter->started);
        self::assertSame(0, (int) $this->jobOf($id, 'ImportJobId')->getDryRun());
        self::assertCount(1, $this->get('/admin/catalog-assistant/deposit/'.$id)->filter('[data-testid="catalog-assistant-deposit-import-status"]'));
    }

    public function testARefusalOfTheWorkerIsShownOnThePageInTheWordsOfTheScreens(): void
    {
        $id = $this->depositOfKnownSupplier();
        $this->simulate($id);
        $this->finish($this->jobOf($id, 'SimulationJobId'), created: 0);
        $this->import($id);

        $page = $this->get('/admin/catalog-assistant/deposit/'.$id);

        self::assertStringContainsString('creates and updates nothing', $page->filter('[data-testid="catalog-assistant-deposit-preparation-error"]')->text());
    }

    public function testAModelThatCannotBeImportedIsToldWithItsReason(): void
    {
        $this->loginAs($this->factory->admin());
        $id = $this->depositFiles(['other.csv' => self::TARIFF], (string) $this->savedModel()->id);
        $this->simulate($id);

        $text = $this->get('/admin/catalog-assistant/deposit/'.$id)->filter('[data-testid="catalog-assistant-deposit-preparation-error"]')->text();

        self::assertStringContainsString('cannot be imported', $text);
        self::assertStringContainsString('acme_tarif_*.csv', $text);
    }

    public function testAPreparationNoWorkerTookGivesTheCommandAndCanBeHandedOutAgain(): void
    {
        $id = $this->depositOfKnownSupplier();
        $this->post('/admin/catalog-assistant/deposit/'.$id.'/simulate', ['_token' => $this->token()]);
        Propel::getConnection()->prepare('UPDATE `catalog_assistant_import_run` SET `created_at` = ? WHERE `deposit_id` = ?')->execute([(new \DateTimeImmutable('-2 minutes'))->format('Y-m-d H:i:s'), $id]);
        \CatalogAssistant\Model\Map\ImportRunTableMap::clearInstancePool();

        $page = $this->get('/admin/catalog-assistant/deposit/'.$id);
        self::assertSame('bin/console messenger:consume async_heavy', $page->filter('[data-testid="catalog-assistant-deposit-preparation-command"]')->text());

        $this->post('/admin/catalog-assistant/deposit/'.$id.'/simulate', ['_token' => $this->token(), 'resume' => '1']);
        self::assertCount(2, $this->bus->messages);
        self::assertEquals($this->bus->messages[0], $this->bus->messages[1]);
    }

    public function testAPreparationWhoseWorkerWasLostIsSaidSoAndCanBeAskedAgain(): void
    {
        $id = $this->depositOfKnownSupplier();
        $this->post('/admin/catalog-assistant/deposit/'.$id.'/simulate', ['_token' => $this->token()]);
        Propel::getConnection()->prepare('UPDATE `catalog_assistant_import_run` SET `status` = ?, `heartbeat_at` = ? WHERE `deposit_id` = ?')->execute([JobStatus::Running->value, (new \DateTimeImmutable('-1 hour'))->format('Y-m-d H:i:s'), $id]);
        \CatalogAssistant\Model\Map\ImportRunTableMap::clearInstancePool();

        $page = $this->get('/admin/catalog-assistant/deposit/'.$id);

        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-deposit-preparation-stale"]'));
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-deposit-simulate"]'));
        self::assertCount(0, $page->filter('meta[http-equiv="refresh"]'));
    }

    public function testAnImportWhoseWorkerWasLostAfterItsJobWasRecordedIsSaidToWait(): void
    {
        $id = $this->depositOfKnownSupplier();
        $this->simulate($id);
        $this->finish($this->jobOf($id, 'SimulationJobId'));
        $this->import($id);
        self::assertSame(JobStatus::Queued->value, $this->jobOf($id, 'ImportJobId')->getStatus());
        Propel::getConnection()->prepare('UPDATE `catalog_assistant_import_run` SET `status` = ?, `heartbeat_at` = ? WHERE `deposit_id` = ? AND `dry_run` = 0')->execute([JobStatus::Running->value, (new \DateTimeImmutable('-1 hour'))->format('Y-m-d H:i:s'), $id]);
        \CatalogAssistant\Model\Map\ImportRunTableMap::clearInstancePool();

        $page = $this->get('/admin/catalog-assistant/deposit/'.$id);

        self::assertCount(0, $page->filter('[data-testid="catalog-assistant-deposit-preparation-stale"]'), 'the import cannot be asked again: its job waits');
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-deposit-preparation-job-waiting"]'));
    }

    public function testResumingAPreparationNeedsTheRightOfWhatItPrepares(): void
    {
        $id = $this->depositOfKnownSupplier();
        $this->simulate($id);
        $this->finish($this->jobOf($id, 'SimulationJobId'));
        $this->post('/admin/catalog-assistant/deposit/'.$id.'/import', ['_token' => $this->token(), 'confirm' => '1']);

        $this->loginAs($this->moduleAdmin([AccessManager::VIEW, AccessManager::CREATE]));
        $this->post('/admin/catalog-assistant/deposit/'.$id.'/simulate', ['_token' => $this->token(), 'resume' => '1']);

        self::assertCount(2, $this->bus->messages, 'the right to simulate does not hand an import out');
        DepositTableMap::clearInstancePool();
        self::assertSame(0, DepositQuery::create()->findPk($id)->getImportJobId());
    }

    /**
     * A shop without a queue runs the preparation in the request: the message of the request says how it ended.
     */
    public function testWithoutAQueueTheRequestAnswersWithTheOutcome(): void
    {
        $this->bus->handler = static fn (RunDepositImport $message) => (static::getContainer()->get(RunDepositImportHandler::class))($message);
        $this->loginAs($this->factory->admin());
        $model = $this->savedModel();
        $refused = $this->depositFiles(['other.csv' => self::TARIFF], (string) $model->id);

        $this->post('/admin/catalog-assistant/deposit/'.$refused.'/simulate', ['_token' => $this->token()]);
        $this->client->followRedirect();
        self::assertStringContainsString('cannot be imported', $this->client->getCrawler()->filter('[data-testid="bo-flash-error"]')->text());

        $id = $this->depositFiles(['acme_tarif_2026.csv' => self::TARIFF, 'acme_caracteristiques_2026.csv' => self::FEATURES], (string) $model->id);
        $this->post('/admin/catalog-assistant/deposit/'.$id.'/simulate', ['_token' => $this->token()]);
        $this->client->followRedirect();
        self::assertStringContainsString('The simulation is running', implode(' ', $this->client->getCrawler()->filter('[data-testid="bo-flash-success"]')->each(static fn ($node): string => $node->text())));
        self::assertCount(1, $this->starter->started);
    }

    public function testAPreparationThatWaitsIsCancelledWithTheRightOfWhatItPrepares(): void
    {
        $this->loginAs($this->factory->admin());
        $id = $this->depositFiles(['acme_tarif_2026.csv' => self::TARIFF, 'acme_caracteristiques_2026.csv' => self::FEATURES], (string) $this->savedModel()->id);
        $this->simulate($id);
        $this->finish($this->jobOf($id, 'SimulationJobId'));
        $this->post('/admin/catalog-assistant/deposit/'.$id.'/import', ['_token' => $this->token(), 'confirm' => '1']);
        $run = (new ImportRunRepository())->latestOfDeposit($id);

        $page = $this->get('/admin/catalog-assistant/deposit/'.$id);
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-deposit-preparation-cancel"]'));

        $this->assertWriteIsGuarded('/admin/catalog-assistant/deposit/'.$id.'/import', AccessManager::UPDATE, ['cancel' => '1'], static fn (): ?string => (new ImportRunRepository())->latestOfDeposit($id)?->status, [AccessManager::VIEW, AccessManager::CREATE]);
        $this->loginAs($this->factory->admin());
        $this->post('/admin/catalog-assistant/deposit/'.$id.'/import', ['_token' => $this->token(), 'cancel' => '1']);
        self::assertSame('cancelled', (new ImportRunRepository())->progress($run->runId)->status);
        $page = $this->get('/admin/catalog-assistant/deposit/'.$id);
        self::assertCount(0, $page->filter('[data-testid="catalog-assistant-deposit-preparing"]'));
        self::assertCount(0, $page->filter('[data-testid="catalog-assistant-deposit-preparation-error"]'));
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-deposit-import-form"]'), 'the import can be asked again');
    }

    public function testAfterASimulationThePageListsWhatTheImportWillCreate(): void
    {
        $this->loginAs($this->factory->admin());
        $id = $this->depositFiles(['acme_tarif_2026.csv' => self::TARIFF, 'acme_caracteristiques_2026.csv' => self::FEATURES], (string) $this->savedModel()->id);
        $this->simulate($id);
        $job = $this->jobOf($id, 'SimulationJobId');
        $this->report($job, 130);

        self::assertCount(0, $this->get('/admin/catalog-assistant/deposit/'.$id)->filter('[data-testid="catalog-assistant-simulation-creations"]'), 'a simulation that is not over tells nothing yet');

        $this->finish($job);
        $page = $this->get('/admin/catalog-assistant/deposit/'.$id);

        self::assertStringContainsString('130', $page->filter('[data-testid="catalog-assistant-simulation-creations-title"]')->text());
        self::assertCount(100, $page->filter('[data-testid="catalog-assistant-simulation-creation"]'));
        self::assertStringContainsString('30', $page->filter('[data-testid="catalog-assistant-simulation-creations-more"]')->text());
        self::assertStringContainsString('Value <001>', $page->filter('[data-testid="catalog-assistant-simulation-creation"]')->first()->text());

        $plan = Propel::getConnection()->query('EXPLAIN SELECT `message` FROM `csv_importer_job_row` WHERE `job_id` = '.(int) $job->getId().' AND `outcome` = \'creation\'')->fetch(\PDO::FETCH_ASSOC);
        self::assertSame('idx_csv_importer_job_row_outcome', $plan['key']);

        $this->import($id);
        self::assertCount(0, $this->get('/admin/catalog-assistant/deposit/'.$id)->filter('[data-testid="catalog-assistant-simulation-creations"]'), 'once the import has started, "nothing is written yet" is no longer true');
    }

    public function testTheListOfTheSimulationReplacesTheOneOfTheAnalysis(): void
    {
        $this->createTheShop();
        $this->gateway->script = new ScriptedGateway($this->seriesAnswers());
        $this->loginAs($this->factory->admin());
        ['deposit' => $id, 'series' => $series] = $this->analysedSeries();
        $run = AnalysisRunQuery::create()->filterBySeriesId($series)->findOne();
        $items = [['kind' => 'category', 'name' => 'Helmets > Trial', 'column' => 'Famille', 'attribute' => null, 'rows' => 12]];
        $run->setOutcome(json_encode(['seriesId' => $series, 'creations' => $items, 'creationsTotal' => 1], \JSON_THROW_ON_ERROR))->save();
        self::assertCount(1, $this->get('/admin/catalog-assistant/deposit/'.$id)->filter('[data-testid="catalog-assistant-creation"]'));

        (new DepositRepository())->attachModel($id, (int) $this->savedModel()->id);
        $profile = (new ProfileRepository())->save(new ImportProfile(null, 'Simulated '.$id, ';', 'UTF-8', ',', new ImportMapping(['REF' => new ColumnTarget(CatalogField::Reference)])));
        $job = (new ImportJobRepository())->create((int) $profile->id, '/tmp/none.csv', 'none.csv', ImportMode::CreateOrUpdate, true, null);
        (new DepositRepository())->recordSimulation($id, (int) $job->getId(), 'none', new \DateTimeImmutable());
        $this->report($job, 1);
        $this->finish($job);
        $page = $this->get('/admin/catalog-assistant/deposit/'.$id);

        self::assertCount(0, $page->filter('[data-testid="catalog-assistant-creations"]'));
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-simulation-creation"]'));
    }

    /**
     * The lines a simulation writes for what it would create: each thing once, plus one told twice.
     */
    private function report(\CsvImporter\Model\CsvImporterJob $job, int $things): void
    {
        $jobs = new ImportJobRepository();

        // A report holds a line a product: the creations are a small part of it
        for ($batch = 0; $batch < 4; ++$batch) {
            $rows = implode(',', array_fill(0, 500, '('.(int) $job->getId().', 2, \'created\')'));
            Propel::getConnection()->exec('INSERT INTO `csv_importer_job_row` (`job_id`, `line_number`, `outcome`) VALUES '.$rows);
        }

        foreach ([...range(1, $things), 1] as $line => $number) {
            $jobs->addLine($job, $line + 2, 'creation', 'REF', new ReportMessage('The %kind "%name" is created', ['%kind' => 'attribute value', '%name' => \sprintf('Value <%03d>', $number)]));
        }
    }
}
