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

use CatalogAssistant\Analysis\FileSampler;
use CatalogAssistant\Analysis\Run\RunAnalysis;
use CatalogAssistant\Analysis\Run\RunAnalysisHandler;
use CatalogAssistant\CatalogAssistant;
use CatalogAssistant\Deposit\DepositRepository;
use CatalogAssistant\Deposit\DepositStore;
use CatalogAssistant\Deposit\Run\RunDepositImport;
use CatalogAssistant\Deposit\Run\RunDepositImportHandler;
use CatalogAssistant\Merge\ReaderFactoryWorkSourceOpener;
use CatalogAssistant\Model\DepositQuery;
use CatalogAssistant\Model\Map\AnalysisRunTableMap;
use CatalogAssistant\Model\Map\DepositTableMap;
use CatalogAssistant\Model\Map\ImportRunTableMap;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CatalogAssistant\Tests\Ai\ScriptedGateway;
use CatalogAssistant\Tests\Integration\Analysis\AnalysisFixtures;
use CatalogAssistant\Tests\Integration\RecordingJobStarter;
use CatalogAssistant\Tests\Integration\Writing\RecordingBus;
use CatalogAssistant\Tests\Unit\Analysis\FileAnalyzerTest;
use CatalogAssistant\Tests\Unit\Supplier\SupplierModelDefinitionTest;
use CsvImporter\Admin\JobStarter;
use CsvImporter\Job\JobStatus;
use CsvImporter\Model\CsvImporterJobQuery;
use CsvImporter\Reader\ReaderFactory;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Messenger\MessageBusInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Domain\Ai\AiGatewayInterface;
use Thelia\Model\Admin;
use Thelia\Model\Lang;
use Thelia\Model\Module;
use Thelia\Model\ModuleQuery;
use Thelia\Model\ProfileModule;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * The screens of the assistant through the kernel: the job starter, the message bus and the AI gateway are replaced by
 * recorders, so that nothing runs in the background and nothing reaches a provider.
 */
abstract class DepositScreenTestCase extends WebIntegrationTestCase
{
    use AnalysisFixtures;

    protected AdminSessionInjector $injector;
    protected FixtureFactory $factory;
    protected RecordingJobStarter $starter;
    protected RecordingBus $bus;
    protected DepositScreenGateway $gateway;
    private ?string $token = null;

    /** @var list<string> */
    private array $temporaryFiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->injector = new AdminSessionInjector();
        $this->getService('event_dispatcher')->addSubscriber($this->injector);
        $this->factory = new FixtureFactory($this->getPropelConnection());
        $this->starter = new RecordingJobStarter();
        $this->bus = new RecordingBus();
        $this->gateway = new DepositScreenGateway();
        static::getContainer()->set(JobStarter::class, $this->starter);
        static::getContainer()->set(MessageBusInterface::class, $this->bus);
        static::getContainer()->set(AiGatewayInterface::class, $this->gateway);
    }

    protected function tearDown(): void
    {
        $this->injector->clear();

        $store = new DepositStore((string) static::getContainer()->getParameter('kernel.project_dir'), new FileSampler(new ReaderFactoryWorkSourceOpener(new ReaderFactory())), new DepositRepository(), new SupplierModelRepository());

        foreach (DepositQuery::create()->select('Id')->find()->toArray() as $id) {
            $store->discard((int) $id);
        }

        foreach (CsvImporterJobQuery::create()->find() as $job) {
            if (str_contains($job->getSourcePath(), '/var/csv-importer/uploads/')) {
                @unlink($job->getSourcePath());
            }
        }

        foreach ($this->temporaryFiles as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    /**
     * @param list<string> $accesses
     */
    protected function moduleAdmin(array $accesses): Admin
    {
        $profile = $this->factory->profile();
        $module = ModuleQuery::create()->findOneByCode(CatalogAssistant::getModuleCode());
        \assert($module instanceof Module);
        $manager = new AccessManager(0);
        $manager->build($accesses);

        (new ProfileModule())->setProfileId($profile->getId())->setModuleId($module->getId())->setAccess($manager->getAccessValue())->save($this->getPropelConnection());

        return $this->factory->admin(['profile' => $profile]);
    }

    protected function loginAs(Admin $admin): void
    {
        $admin->eraseCredentials();
        $this->injector->setAdmin($admin);
        $this->token = null;
    }

    protected function token(): string
    {
        $this->token ??= (string) $this->get('/admin/catalog-assistant/deposit')->filter('meta[name="bo-token"]')->attr('content');

        return $this->token;
    }

    protected function get(string $uri): Crawler
    {
        return $this->send('GET', $uri);
    }

    /**
     * @param array<string, mixed>                           $parameters
     * @param array<string, UploadedFile|list<UploadedFile>> $files
     */
    protected function post(string $uri, array $parameters, array $files = []): Crawler
    {
        // The browser kit leaves the raw body empty: give it, as a browser does, so that what is logged is the real thing
        $raw = [] === $files ? http_build_query($parameters) : null;

        return $this->send('POST', $uri, $parameters, $files, $raw);
    }

    /**
     * @param array<string, mixed> $parameters
     * @param array<string, mixed> $files
     */
    private function send(string $method, string $uri, array $parameters = [], array $files = [], ?string $content = null): Crawler
    {
        $requestStack = $this->getService(RequestStack::class);

        while (($request = $requestStack->getCurrentRequest()) instanceof Request && !$request->hasSession()) {
            $requestStack->pop();
        }

        return $this->client->request($method, $uri, $parameters, $files, null === $content ? [] : ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], $content);
    }

    protected function upload(string $name, string $content): UploadedFile
    {
        $path = sys_get_temp_dir().'/catalog-assistant-screen-'.bin2hex(random_bytes(6));
        file_put_contents($path, $content);
        $this->temporaryFiles[] = $path;

        return new UploadedFile($path, $name, 'text/csv', null, true);
    }

    /**
     * @param array<string, string> $files name => content
     *
     * @return int the identifier of the deposit
     */
    protected function depositFiles(array $files, string $supplier = 'new', string $newName = 'Tarif supplier'): int
    {
        $uploads = [];

        foreach ($files as $name => $content) {
            $uploads[] = $this->upload($name, $content);
        }

        $this->post('/admin/catalog-assistant/deposit', ['_token' => $this->token(), 'supplier' => $supplier, 'model_name' => $newName], ['files' => $uploads]);

        self::assertResponseRedirects();
        self::assertSame(1, preg_match('#/admin/catalog-assistant/deposit/(\d+)$#', (string) $this->client->getResponse()->headers->get('Location'), $found), 'the deposit page is the next stop');

        return (int) $found[1];
    }

    /**
     * Every write of the screens answers 403 to an admin without the right, and still 403 to one whose right is not the
     * one it needs, whatever the token. With the right, a missing, forged or misplaced token changes nothing. The caller
     * says what a write would have changed.
     *
     * @param list<string>         $viewAccesses the accesses of the module the admin holds, besides the one needed
     * @param array<string, mixed> $parameters   the fields of the form, besides the token
     * @param callable(): mixed    $state        what the write would change, compared before and after
     */
    protected function assertWriteIsGuarded(string $uri, string $needed, array $parameters, callable $state, array $viewAccesses = [AccessManager::VIEW]): void
    {
        $before = $state();

        $this->loginAs($this->factory->restrictedAdmin([]));
        $this->post($uri, $parameters + ['_token' => 'x']);
        self::assertResponseStatusCodeSame(403, 'without any right: '.$uri);
        self::assertSame($before, $state(), 'no write without any right: '.$uri);

        $this->loginAs($this->moduleAdmin($viewAccesses));
        $this->post($uri, $parameters + ['_token' => $this->token()]);
        self::assertResponseStatusCodeSame(403, 'without the '.$needed.' right: '.$uri);
        self::assertSame($before, $state(), 'no write without the '.$needed.' right: '.$uri);

        $this->loginAs($this->factory->admin());
        $this->get('/admin/catalog-assistant/deposit');

        foreach ([[$uri, $parameters], [$uri, $parameters + ['_token' => 'forged']], [$uri.'?_token='.$this->token(), $parameters]] as [$target, $fields]) {
            $this->post($target, $fields);
            self::assertResponseRedirects(null, null, 'a token missing, forged or in the address: '.$uri);
            self::assertSame($before, $state(), 'no write with a bad token: '.$target);
        }
    }

    /**
     * The example supplier, reading CSV files and writing in the default language of the shop.
     */
    protected function savedModel(string $name = 'Acme Distribution'): SupplierModelDefinition
    {
        $model = SupplierModelDefinitionTest::example();
        $model['name'] = $name;
        $model['files'][0]['pattern'] = 'acme_tarif_*.csv';
        $model['files'][0]['sheet'] = null;
        $locale = Lang::getDefaultLanguage()->getLocale();
        $profile = json_decode(str_replace('fr_FR', $locale, (string) json_encode($model['profile'])), true, 32, \JSON_THROW_ON_ERROR);
        $profile['columns']['Descriptif'] = ['field' => 'description', 'locale' => $locale];
        $model['profile'] = $profile;

        return (new SupplierModelRepository())->save(SupplierModelDefinition::fromArray($model));
    }

    protected function createTheShop(): void
    {
        $this->createShop();
    }

    /**
     * A new supplier analysed through the screens: the deposit, then the run handled as the worker would.
     *
     * @return array{deposit: int, series: int}
     */
    protected function analysedSeries(string $name = 'Tarif supplier', string $file = "Référence;Désignation;Famille;Taille;Prix achat;Marque\nHJ-1-S;Casque jet ABS 1;CASQUES JET;S;40,50;ACME\nHJ-1-M;Casque jet ABS 1;CASQUES JET;M;41,50;ACME\nHJ-2-M;Casque jet ABS 2;CASQUES JET;M;42,50;ACME\n"): array
    {
        $id = $this->depositFiles(['tarif.csv' => $file], 'new', $name);
        $this->post('/admin/catalog-assistant/deposit/'.$id.'/analyse', ['_token' => $this->token()]);
        $this->runQueuedAnalysis();
        $page = $this->get('/admin/catalog-assistant/deposit/'.$id);
        $link = $page->filter('[data-testid="catalog-assistant-deposit-series-link"]');
        self::assertCount(1, $link, 'the analysis ended with a series');
        self::assertSame(1, preg_match('#/series/(\d+)$#', (string) $link->attr('href'), $found));

        return ['deposit' => $id, 'series' => (int) $found[1]];
    }

    /**
     * The two answers of the AI for the file of analysedSeries().
     *
     * @return list<\Thelia\Domain\Ai\AiResponse>
     */
    protected function seriesAnswers(): array
    {
        return [
            ScriptedGateway::structured(FileAnalyzerTest::answer(), '0.020000'),
            self::matchesAnswer([['id' => 1, 'target' => 'Casques zz > Jet zz', 'alternatives' => [], 'certainty' => 0.9, 'reason' => 'Helmets']]),
        ];
    }

    protected function runQueuedAnalysis(): void
    {
        self::assertNotEmpty($this->bus->messages, 'the analysis was handed to the queue');
        $message = $this->bus->messages[array_key_last($this->bus->messages)];
        self::assertInstanceOf(RunAnalysis::class, $message);

        (static::getContainer()->get(RunAnalysisHandler::class))($message);
        AnalysisRunTableMap::clearInstancePool();
        DepositTableMap::clearInstancePool();
    }

    protected function runQueuedDepositPreparation(): void
    {
        self::assertNotEmpty($this->bus->messages, 'the preparation was handed to the queue');
        $message = $this->bus->messages[array_key_last($this->bus->messages)];
        self::assertInstanceOf(RunDepositImport::class, $message);

        (static::getContainer()->get(RunDepositImportHandler::class))($message);
        DepositTableMap::clearInstancePool();
        ImportRunTableMap::clearInstancePool();
    }

    /**
     * Asks the simulation through the screen, then prepares it as the worker would.
     */
    protected function simulate(int $depositId): void
    {
        $this->post('/admin/catalog-assistant/deposit/'.$depositId.'/simulate', ['_token' => $this->token()]);
        $this->runQueuedDepositPreparation();
    }

    protected function import(int $depositId): void
    {
        $this->post('/admin/catalog-assistant/deposit/'.$depositId.'/import', ['_token' => $this->token(), 'confirm' => '1']);
        $this->runQueuedDepositPreparation();
    }

    protected function jobOf(int $depositId, string $column): \CsvImporter\Model\CsvImporterJob
    {
        DepositTableMap::clearInstancePool();
        $id = DepositQuery::create()->findPk($depositId)->{'get'.$column}();
        self::assertNotNull($id, $column.' was recorded');

        return CsvImporterJobQuery::create()->findPk($id);
    }

    protected function finish(\CsvImporter\Model\CsvImporterJob $job, int $created = 1, int $failed = 0): void
    {
        $job->setStatus(JobStatus::Done->value)->setCreatedRows($created)->setFailedRows($failed)->save();
    }

    /**
     * The merchant says that the column that looks like a purchase price is the selling price: without that answer the
     * series cannot be finished.
     */
    protected function answerThePurchasePrice(int $series): void
    {
        foreach ((new \CatalogAssistant\Analysis\SeriesRepository())->find($series)->openQuestions() as $question) {
            if ($question->proposal->mustBeAnswered()) {
                $this->post('/admin/catalog-assistant/series/'.$series.'/answer', ['_token' => $this->token(), 'question' => (string) $question->id, 'choice' => 'as-is']);
            }
        }
    }
}
