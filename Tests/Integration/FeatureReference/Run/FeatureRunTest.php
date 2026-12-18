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

namespace CatalogAssistant\Tests\Integration\FeatureReference\Run;

use CatalogAssistant\Ai\CallObserver;
use CatalogAssistant\Ai\StructuredCaller;
use CatalogAssistant\Deposit\DepositFolders;
use CatalogAssistant\Deposit\DepositRepository;
use CatalogAssistant\FeatureReference\FeatureInventoryReader;
use CatalogAssistant\FeatureReference\FeatureProfileBinder;
use CatalogAssistant\FeatureReference\FeatureProposalRepository;
use CatalogAssistant\FeatureReference\FeatureReferenceApplier;
use CatalogAssistant\FeatureReference\FeatureReferenceProposer;
use CatalogAssistant\FeatureReference\FeatureReferenceService;
use CatalogAssistant\FeatureReference\MappingTableReader;
use CatalogAssistant\FeatureReference\MappingTableStore;
use CatalogAssistant\FeatureReference\Run\FeatureRunLauncher;
use CatalogAssistant\FeatureReference\Run\FeatureRunner;
use CatalogAssistant\FeatureReference\Run\FeatureRunRefused;
use CatalogAssistant\FeatureReference\Run\FeatureRunRepository;
use CatalogAssistant\FeatureReference\Run\PrepareFeatures;
use CatalogAssistant\FeatureReference\Run\PrepareFeaturesHandler;
use CatalogAssistant\Merge\ReaderFactoryWorkSourceOpener;
use CatalogAssistant\Merge\WorkTable;
use CatalogAssistant\Model\Deposit;
use CatalogAssistant\Model\DepositQuery;
use CatalogAssistant\Model\FeatureReferenceProposalQuery;
use CatalogAssistant\Model\FeatureRun;
use CatalogAssistant\Model\FeatureRunQuery;
use CatalogAssistant\Model\Map\FeatureRunTableMap;
use CatalogAssistant\Referential\ShopReferential;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CatalogAssistant\Tests\Ai\ScriptedGateway;
use CatalogAssistant\Tests\Integration\Writing\RecordingBus;
use CatalogAssistant\Tests\TemporaryDirectory;
use CatalogAssistant\Tests\Unit\FeatureReference\FeatureFixtures;
use CsvImporter\Reader\ReaderFactory;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Thelia\Domain\Ai\AiGatewayInterface;
use Thelia\Domain\Ai\AiRequest;
use Thelia\Domain\Ai\AiResponse;
use Thelia\Domain\Ai\Exception\AiBudgetExceededException;
use Thelia\Model\Feature;
use Thelia\Model\Lang;
use Thelia\Test\FixtureFactory;
use Thelia\Test\IntegrationTestCase;

/**
 * The preparation of the feature reference as a run of the heavy queue: created once, taken once by a worker that beats,
 * ended with the proposal or with the reason it stopped.
 */
final class FeatureRunTest extends IntegrationTestCase
{
    use FeatureFixtures;
    use TemporaryDirectory;

    private string $default;
    private string $other;

    /** @var list<string> */
    private array $tableFolders = [];

    protected function tearDown(): void
    {
        foreach ($this->tableFolders as $folder) {
            foreach (glob($folder.'/*') ?: [] as $file) {
                @unlink($file);
            }

            @rmdir($folder);
        }

        parent::tearDown();
    }

    /**
     * A mapping table kept where the store keeps them: in a folder of the deposit store.
     */
    private function keptTable(string $content): string
    {
        $folder = (string) static::getContainer()->getParameter('kernel.project_dir').'/var/catalog-assistant/deposits/'.bin2hex(random_bytes(16));
        mkdir($folder, 0o700, true);
        $this->tableFolders[] = $folder;
        $path = $folder.'/mapping-table-'.bin2hex(random_bytes(4)).'.csv';
        file_put_contents($path, $content);

        return $path;
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->default = Lang::getDefaultLanguage()->getLocale();
        $this->other = 'de_DE' === $this->default ? 'en_US' : 'de_DE';
    }

    private function service(AiGatewayInterface $gateway, ?CallObserver $observer = null): FeatureReferenceService
    {
        $opener = new ReaderFactoryWorkSourceOpener(new ReaderFactory());
        $proposals = new FeatureProposalRepository();

        return new FeatureReferenceService(
            new FeatureInventoryReader($opener, new WorkTable()),
            new MappingTableReader($opener),
            new FeatureReferenceProposer(new StructuredCaller($gateway, $observer ?? new CallObserver())),
            new ShopReferential(),
            $proposals,
            new FeatureReferenceApplier(static::getContainer()->get(EventDispatcherInterface::class), new FeatureProfileBinder(), new SupplierModelRepository(), $proposals),
        );
    }

    private function runner(AiGatewayInterface $gateway): FeatureRunner
    {
        $observer = new CallObserver();

        return new FeatureRunner(new FeatureRunRepository(), new DepositRepository(), new SupplierModelRepository(), $this->service($gateway, $observer), $observer, new MappingTableStore(new DepositFolders((string) static::getContainer()->getParameter('kernel.project_dir')), new MappingTableReader(new ReaderFactoryWorkSourceOpener(new ReaderFactory()))));
    }

    private function savedModel(): SupplierModelDefinition
    {
        $model = self::model();
        $profile = $model->profile;
        $profile['columns']['Prix achat HT'] = ['field' => 'price'];

        return (new SupplierModelRepository())->save($model->withChanges(['profile' => $profile]));
    }

    /**
     * @param array<string, string> $files name => content
     */
    private function deposit(SupplierModelDefinition $model, ?array $files = null): Deposit
    {
        $files ??= [
            'tarif_a.csv' => "Référence;Désignation;Famille;Prix achat HT\nCA-100;Casque zz;Casques zz;40,00\nCA-200;Gants zz;Casques zz;10,00\n",
            'carac_a.csv' => "Référence;Caractéristique;Valeur\nCA-100;Color;Black\nCA-100;Color;Matte\nCA-200;Color;White\n",
        ];
        $rows = [];

        foreach ($files as $name => $content) {
            $path = $this->writeFile(bin2hex(random_bytes(4)).'-'.$name, $content);
            $rows[] = ['path' => $path, 'name' => $name, 'size' => \strlen($content), 'sha256' => hash('sha256', $content)];
        }

        $deposit = (new Deposit())->setSupplierModelId($model->id)->setFiles(json_encode($rows, \JSON_THROW_ON_ERROR));
        $deposit->save();

        return $deposit;
    }

    private function launcher(?RecordingBus $bus = null): FeatureRunLauncher
    {
        return new FeatureRunLauncher(new FeatureRunRepository(), $bus ?? new RecordingBus());
    }

    private function reloaded(int $runId): FeatureRun
    {
        FeatureRunTableMap::clearInstancePool();

        return FeatureRunQuery::create()->findPk($runId);
    }

    private function ageTheBeat(int $runId, string $age = '-1 hour'): void
    {
        FeatureRunQuery::create()->filterById($runId)->update(['HeartbeatAt' => (new \DateTimeImmutable($age))->format('Y-m-d H:i:s')]);
        FeatureRunTableMap::clearInstancePool();
    }

    private function answers(): array
    {
        $feature = new Feature();
        $feature->setPosition(1)->setLocale($this->default)->setTitle('Couleur zz')->save();

        return [
            ScriptedGateway::structured(self::decision([['index' => 0, 'matched' => $feature->getId(), 'names' => [$this->default => 'Couleur zz']]])),
            ScriptedGateway::structured(self::translation([['index' => 0, 'values' => [
                0 => [$this->default => 'Noir zz'],
                1 => [$this->default => 'Mat zz'],
                2 => [$this->default => 'Blanc zz'],
            ]]])),
        ];
    }

    private function hooked(ScriptedGateway $inner, callable $before): AiGatewayInterface
    {
        return new class($inner, $before) implements AiGatewayInterface {
            public function __construct(private readonly ScriptedGateway $inner, private $before)
            {
            }

            public function complete(AiRequest $request): AiResponse
            {
                ($this->before)();

                return $this->inner->complete($request);
            }

            public function stream(AiRequest $request): iterable
            {
                return $this->inner->stream($request);
            }
        };
    }

    public function testALaunchCreatesAQueuedRunAndHandsItToTheHeavyQueue(): void
    {
        $model = $this->savedModel();
        $deposit = $this->deposit($model);
        $bus = new RecordingBus();

        $progress = $this->launcher($bus)->launch($model->id, $deposit->getId(), [$this->other], 7);

        self::assertSame('queued', $progress->status);
        self::assertTrue($progress->started);
        self::assertTrue($progress->isLiving());
        self::assertCount(1, $bus->messages);
        self::assertEquals(new PrepareFeatures($progress->runId), $bus->messages[0]);

        $run = $this->reloaded($progress->runId);
        self::assertSame([$this->other], json_decode($run->getLocales(), true));
        self::assertSame(7, $run->getAdminId());
        self::assertSame($progress->runId, $this->launcher()->latestOfModel($model->id)?->runId);
    }

    public function testASecondPreparationOfTheModelIsRefusedWhileOneWaitsOrWorks(): void
    {
        $model = $this->savedModel();
        $deposit = $this->deposit($model);
        $launcher = $this->launcher();
        $first = $launcher->launch($model->id, $deposit->getId(), [], null);

        try {
            $launcher->launch($model->id, $deposit->getId(), [], null);
            self::fail('The second preparation must be refused');
        } catch (FeatureRunRefused $refused) {
            self::assertSame('The features of this supplier are already being prepared.', $refused->getMessage());
        }

        (new FeatureRunRepository())->claim($first->runId);

        $this->expectException(FeatureRunRefused::class);
        $launcher->launch($model->id, $deposit->getId(), [], null);
    }

    public function testARunThatLostItsWorkerIsAbandonedAndAnotherPreparationMayStart(): void
    {
        $model = $this->savedModel();
        $deposit = $this->deposit($model);
        $launcher = $this->launcher();
        $first = $launcher->launch($model->id, $deposit->getId(), [], null);
        (new FeatureRunRepository())->claim($first->runId);
        $this->ageTheBeat($first->runId);

        self::assertTrue($launcher->progress($first->runId)->stale, 'a run that says it runs and does not beat is stale');
        self::assertFalse($launcher->progress($first->runId)->isLiving());

        $second = $launcher->launch($model->id, $deposit->getId(), [], null);

        self::assertNotSame($first->runId, $second->runId);
        $abandoned = $launcher->progress($first->runId);
        self::assertSame('failed', $abandoned->status);
        self::assertSame(FeatureRunRepository::ABANDONED, $abandoned->error);
        self::assertTrue($abandoned->retryLater);
    }

    public function testARunIsTakenOnceAndAStaleRunIsTakenAgain(): void
    {
        $model = $this->savedModel();
        $run = (new FeatureRunRepository())->create($model->id, $this->deposit($model)->getId(), [], null);
        $repository = new FeatureRunRepository();

        $mine = $repository->claim($run->getId());
        self::assertNotNull($mine);
        self::assertNull($repository->claim($run->getId()), 'a second worker handed the same run finds it taken');

        $this->ageTheBeat($run->getId());
        $other = $repository->claim($run->getId());

        self::assertNotNull($other, 'a run whose worker is lost is taken by the next one');
        self::assertNotSame($mine->getOwnerToken(), $other->getOwnerToken());
    }

    public function testAFailedRunIsPutBackInTheQueueOnce(): void
    {
        $model = $this->savedModel();
        $deposit = $this->deposit($model);
        $launcher = $this->launcher();
        $repository = new FeatureRunRepository();
        $progress = $launcher->launch($model->id, $deposit->getId(), [], null);

        $repository->fail($repository->claim($progress->runId), 'Nope', [], true);
        self::assertSame('failed', $launcher->progress($progress->runId)->status);

        self::assertTrue($launcher->resume($progress->runId));
        self::assertSame('queued', $launcher->progress($progress->runId)->status);
        self::assertNull($this->reloaded($progress->runId)->getOwnerToken());

        $this->expectException(FeatureRunRefused::class);
        $launcher->resume(999999);
    }

    public function testTheWorkerWritesTheProposalAndEndsTheRun(): void
    {
        $model = $this->savedModel();
        $progress = $this->launcher()->launch($model->id, $this->deposit($model)->getId(), [], null);
        $gateway = new ScriptedGateway($this->answers());

        $this->runner($gateway)->run($progress->runId);

        $done = $this->launcher()->progress($progress->runId);
        self::assertSame('done', $done->status);
        self::assertNull($done->error);
        self::assertNotNull($done->proposalId);
        self::assertNotNull(FeatureReferenceProposalQuery::create()->findPk($done->proposalId));
        self::assertCount(2, $gateway->requests, 'one call decides, one translates');
    }

    public function testTheReasonsAreAskedInTheLanguageOfTheAdminWhoStartedThePreparation(): void
    {
        $admin = (new FixtureFactory($this->getPropelConnection()))->admin(['locale' => 'es_ES']);
        $model = $this->savedModel();
        $progress = $this->launcher()->launch($model->id, $this->deposit($model)->getId(), [], (int) $admin->getId());
        $gateway = new ScriptedGateway($this->answers());

        $this->runner($gateway)->run($progress->runId);

        self::assertStringContainsString('Write the reason of every feature in Spanish (es_ES).', $gateway->requests[0]->system);
    }

    public function testTheTableOfTheRunReachesThePreparationAndIsRemovedOnceUsed(): void
    {
        $model = $this->savedModel();
        $table = $this->keptTable("Supplier;Shop\nColor;Couleur zz\n");
        $progress = $this->launcher()->launch($model->id, $this->deposit($model)->getId(), [], null, $table);
        $gateway = new ScriptedGateway([ScriptedGateway::structured(self::translation([
            ['index' => 0, 'values' => [0 => [$this->default => 'Noir zz'], 1 => [$this->default => 'Mat zz'], 2 => [$this->default => 'Blanc zz']]],
        ]))]);

        $this->runner($gateway)->run($progress->runId);

        $done = $this->launcher()->progress($progress->runId);
        self::assertSame('done', $done->status);
        self::assertCount(1, $gateway->requests, 'the table decides the features: only their values are translated');
        $entries = (new FeatureProposalRepository())->find($done->proposalId)->proposal->entries;
        self::assertSame('mapping', $entries['Color']['origin']);
        self::assertSame('Couleur zz', $entries['Color']['names'][$this->default]);
        self::assertFileDoesNotExist($table);
    }

    public function testATableThatIsGoneOrNotKeptByTheStoreEndsTheRunWithAMessageAndIsNeverRead(): void
    {
        $model = $this->savedModel();
        $deposit = $this->deposit($model)->getId();
        $gone = $this->keptTable("Supplier;Shop\nColor;Couleur zz\n");
        unlink($gone);
        $elsewhere = $this->writeFile('table.csv', "Supplier;Shop\nColor;Couleur zz\n");
        $launcher = $this->launcher();

        foreach ([$gone, $elsewhere] as $path) {
            $progress = $launcher->launch($model->id, $deposit, [], null, $path);
            $this->runner(new ScriptedGateway([]))->run($progress->runId);

            $failed = $launcher->progress($progress->runId);
            self::assertSame('failed', $failed->status, $path);
            self::assertSame(FeatureRunner::MISSING_TABLE, $failed->error, $path);
            self::assertFalse($failed->retryLater);
            $this->ageTheBeat($progress->runId);
            FeatureRunQuery::create()->filterById($progress->runId)->update(['Status' => 'failed']);
        }

        self::assertFileExists($elsewhere, 'a file the store did not keep is never removed');
    }

    public function testATableTheReaderRefusesEndsTheRunWithItsOwnMessageAndParameters(): void
    {
        $model = $this->savedModel();
        $table = $this->keptTable("Supplier;Shop;klingon\nColor;Teinte;x\n");
        $progress = $this->launcher()->launch($model->id, $this->deposit($model)->getId(), [], null, $table);

        $this->runner(new ScriptedGateway([]))->run($progress->runId);

        $failed = $this->launcher()->progress($progress->runId);
        self::assertSame('failed', $failed->status);
        self::assertSame('The column "%column%" of the mapping table is not a language: the columns after the second are named by their locale, such as de_DE.', $failed->error);
        self::assertSame(['%column%' => 'klingon'], $failed->errorParameters);
        self::assertFileExists($table, 'a table that failed stays for the deposit purge');
    }

    public function testTheRunBeatsBeforeEachCallOfTheAi(): void
    {
        $model = $this->savedModel();
        $progress = $this->launcher()->launch($model->id, $this->deposit($model)->getId(), [], null);
        $ages = [];
        $gateway = $this->hooked(new ScriptedGateway($this->answers()), function () use ($progress, &$ages): void {
            $ages[] = time() - (int) $this->reloaded($progress->runId)->getHeartbeatAt('U');
            $this->ageTheBeat($progress->runId, '-20 minutes');
        });

        $this->runner($gateway)->run($progress->runId);

        self::assertCount(2, $ages);
        self::assertLessThan(30, $ages[1], 'the beat was renewed before the second call although the first lasted twenty minutes');
        self::assertSame('done', $this->launcher()->progress($progress->runId)->status);
    }

    public function testARefusalOfTheAiEndsTheRunWithTheReasonAndSaysWhetherToTryLater(): void
    {
        $model = $this->savedModel();
        $progress = $this->launcher()->launch($model->id, $this->deposit($model)->getId(), [], null);

        $this->runner(new ScriptedGateway([new AiBudgetExceededException('catalogassistant.feature_reference')]))->run($progress->runId);

        $failed = $this->launcher()->progress($progress->runId);
        self::assertSame('failed', $failed->status);
        self::assertTrue($failed->retryLater);
        self::assertNotNull($failed->error);
        self::assertNull($failed->proposalId);
        self::assertSame(0, FeatureReferenceProposalQuery::create()->count());
    }

    public function testAFileThatCannotBeReadEndsTheRunWithAMessageNotAnException(): void
    {
        $model = $this->savedModel();
        $deposit = $this->deposit($model, ['tarif_a.csv' => "Référence;Désignation;Famille;Prix achat HT\nCA-100;Casque;Casques;40,00\n", 'carac_a.csv' => "Référence;Caractéristique;Valeur\nCA-100;Color;Black\n"]);
        $files = json_decode($deposit->getFiles(), true);
        unlink($files[1]['path']);
        $progress = $this->launcher()->launch($model->id, $deposit->getId(), [], null);

        $this->runner(new ScriptedGateway([]))->run($progress->runId);

        $failed = $this->launcher()->progress($progress->runId);
        self::assertSame('failed', $failed->status);
        self::assertFalse($failed->retryLater);
        self::assertNotNull($failed->error);
    }

    public function testAnOrphanDepositOrModelEndsTheRunWithAMessage(): void
    {
        $model = $this->savedModel();
        $other = (new SupplierModelRepository())->save(self::model()->withChanges(['name' => 'Another feature supplier']));
        $deposit = $this->deposit($model);
        $launcher = $this->launcher();
        $wrong = $launcher->launch($other->id, $deposit->getId(), [], null);

        $this->runner(new ScriptedGateway([]))->run($wrong->runId);

        self::assertSame(FeatureRunner::MISSING_DEPOSIT, $launcher->progress($wrong->runId)->error, 'a deposit of another model is refused');
    }

    public function testAWorkerThatLostItsRunWritesNothingAndMakesNoCallMore(): void
    {
        $model = $this->savedModel();
        $progress = $this->launcher()->launch($model->id, $this->deposit($model)->getId(), [], null);
        $inner = new ScriptedGateway($this->answers());
        $gateway = $this->hooked($inner, static function () use ($progress): void {
            FeatureRunQuery::create()->filterById($progress->runId)->update(['OwnerToken' => 'another-worker']);
        });

        $this->runner($gateway)->run($progress->runId);

        self::assertCount(1, $inner->requests, 'the second call is not paid for a run that is no longer ours');
        self::assertSame('running', $this->launcher()->progress($progress->runId)->status);
        self::assertSame(0, FeatureReferenceProposalQuery::create()->count());
    }

    public function testTheHandlerRunsTheRunOfTheMessage(): void
    {
        $handler = static::getContainer()->get(PrepareFeaturesHandler::class);

        self::assertInstanceOf(PrepareFeaturesHandler::class, $handler);
        $handler(new PrepareFeatures(999999));
        self::assertSame(0, FeatureRunQuery::create()->count(), 'a message whose run is gone does nothing');
    }

    public function testADepositOfTheRunIsDeletedWithItsRun(): void
    {
        $model = $this->savedModel();
        $deposit = $this->deposit($model);
        $this->launcher()->launch($model->id, $deposit->getId(), [], null);

        DepositQuery::create()->filterById($deposit->getId())->delete();

        self::assertSame(0, FeatureRunQuery::create()->count());
    }
}
