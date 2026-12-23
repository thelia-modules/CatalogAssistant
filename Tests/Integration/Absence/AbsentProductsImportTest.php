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

namespace CatalogAssistant\Tests\Integration\Absence;

use CatalogAssistant\Absence\AbsenceApplier;
use CatalogAssistant\Absence\AbsenceRetry;
use CatalogAssistant\Absence\AbsentProducts;
use CatalogAssistant\Absence\AfterImportHandler;
use CatalogAssistant\Absence\FileListing;
use CatalogAssistant\Absence\FileListRepository;
use CatalogAssistant\Absence\ImportToBeReplayed;
use CatalogAssistant\Absence\SupplierBusy;
use CatalogAssistant\Absence\SupplierImports;
use CatalogAssistant\Absence\Withdrawals;
use CatalogAssistant\Absence\WithdrawnProducts;
use CatalogAssistant\Analysis\ReviewMarkRepository;
use CatalogAssistant\Deposit\DepositRefused;
use CatalogAssistant\Deposit\DepositRepository;
use CatalogAssistant\Deposit\Run\ImportRunRepository;
use CatalogAssistant\Deposit\Run\RunDepositImport;
use CatalogAssistant\Model\SheetStateQuery;
use CatalogAssistant\Sheet\Review\SheetReviewActions;
use CatalogAssistant\Sheet\Review\SheetReviewFilter;
use CatalogAssistant\Sheet\SheetStateRepository;
use CatalogAssistant\Sheet\SheetStatus;
use CatalogAssistant\Supplier\SupplierModelOverview;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CatalogAssistant\Tests\Integration\CreatesProducts;
use CatalogAssistant\Tests\Integration\Deposit\DepositTestCase;
use CatalogAssistant\Tests\Integration\Deposit\PreparesImports;
use CatalogAssistant\Tests\Integration\Writing\RecordingBus;
use CatalogAssistant\Writing\WritingSheetRepository;
use CsvImporter\Import\ImportMode;
use CsvImporter\Job\ImportJobRepository;
use CsvImporter\Job\JobStatus;
use CsvImporter\Job\RunCatalogImportJob;
use CsvImporter\Model\CsvImporterJob;
use PHPUnit\Framework\Attributes\DataProvider;
use Propel\Runtime\Propel;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Exception\UnrecoverableExceptionInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Thelia\Core\Application;
use Thelia\Core\SharedCache\SharedCacheInvalidator;
use Thelia\Model\Lang;
use Thelia\Model\Map\ProductTableMap;
use Thelia\Model\ProductQuery;
use Thelia\Model\ProductSaleElementsQuery;

final class AbsentProductsImportTest extends DepositTestCase
{
    use CreatesProducts;
    use PreparesImports;
    use SupplierDeliveries;

    /**
     * The supplier has AA, BB, CC and DD online and EE offline.
     */
    private function theCatalogOfTheSupplier(): void
    {
        $this->imported($this->depositTariff(array_map(fn (string $reference): string => $this->line($reference), ['AA-1-S', 'BB-1-S', 'CC-1-S', 'DD-1-S', 'EE-1-S'])), false);
        $this->putOnline(['AA-1', 'BB-1', 'CC-1', 'DD-1']);
    }

    /**
     * AA is unchanged; BB has a new variant whose stock is refused; CC has a new variant of a family left out: neither
     * variant exists in the shop, only the rules of the profile tell which product they are of.
     *
     * @return list<string>
     */
    private function theNextTariff(): array
    {
        return [$this->line('AA-1-S'), $this->line('BB-1-L', stock: 'soon'), $this->line('CC-1-L', '40,00', 'PIECES DETACHEES')];
    }

    private function apply(CsvImporterJob $job): void
    {
        static::getContainer()->get(AbsenceApplier::class)->apply((int) $job->getId());
    }

    private function statusOf(string $reference): ?SheetStatus
    {
        return (new SheetStateRepository())->statusOf($this->idOf($reference));
    }

    /**
     * @return list<string> the references the screen of the withdrawn products shows
     */
    private function withdrawn(): array
    {
        return array_column(static::getContainer()->get(WithdrawnProducts::class)->page($this->acmeModel()->id, 1)['rows'], 'reference');
    }

    public function testOnlyTheProductTheFileNoLongerHoldsIsTakenOffline(): void
    {
        $this->theCatalogOfTheSupplier();
        $other = (new SupplierModelRepository())->save($this->anotherModel());
        (new SheetStateRepository())->set($this->createProduct('OTHER-1', true), SheetStatus::Online, null, $other->id);
        $this->createProduct('HAND-1', true);

        $job = $this->imported($deposit = $this->depositTariff($this->theNextTariff()), true);
        $this->apply($job);

        self::assertSame([true, true, true, false], array_map($this->isOnline(...), ['AA-1', 'BB-1', 'CC-1', 'DD-1']));
        self::assertFalse($this->isOnline('EE-1'));
        self::assertSame([true, true], array_map($this->isOnline(...), ['OTHER-1', 'HAND-1']), 'another supplier and a product made by hand are never touched');
        self::assertSame(SheetStatus::Withdrawn, $this->statusOf('DD-1'));
        self::assertSame(SheetStatus::Imported, $this->statusOf('EE-1'), 'a product already offline is left as it was');
        self::assertSame(['DD-1'], $this->withdrawn());

        $list = (new FileListRepository())->ofJob((int) $job->getId());
        self::assertSame([1, 0], [$list?->withdrawnCount, $list?->returnedCount]);
        self::assertSame([true, 1], [$list?->withdrawAbsent, $list?->announcedAbsent]);
    }

    private function anotherModel(): \CatalogAssistant\Supplier\SupplierModelDefinition
    {
        $data = $this->acmeModel()->toArray();
        $data['name'] = 'Other supplier '.bin2hex(random_bytes(3));

        return \CatalogAssistant\Supplier\SupplierModelDefinition::fromArray($data);
    }

    public function testAProductMadeByHandThenUpdatedAndMarkedByTheSupplierStaysOnline(): void
    {
        $this->theCatalogOfTheSupplier();
        // Made as the back office makes one: category, tax rule, price, a sale element of its own
        $factory = $this->createFixtureFactory();
        $product = $factory->product($factory->category(), $factory->taxRule(), $factory->currency(), ['ref' => 'PP-1', 'title' => 'Made by hand']);
        ProductSaleElementsQuery::create()->filterByProductId($hand = $product->getId())->update(['Ref' => 'PP-1-S']);
        (new ReviewMarkRepository())->add($this->acmeModel()->id, ReviewMarkRepository::EVERY_LINE, null, 'A mark of the merchant');
        $this->apply($this->imported($this->depositTariff([...$this->theNextTariff(), $this->line('DD-1-S'), $this->line('PP-1-S', '45,00')]), false));
        self::assertSame($this->acmeModel()->id, SheetStateQuery::create()->findOneByProductId($this->idOf('PP-1'))?->getSupplierModelId(), 'the supplier follows its sheet');
        self::assertSame($hand, $this->idOf('PP-1'), 'the file updated the product made by hand');
        $this->putOnline(['PP-1']);

        // The price of AA changes, so that there is something to import
        $this->apply($this->imported($this->depositTariff([$this->line('AA-1-S', '41,00'), $this->line('BB-1-S'), $this->line('CC-1-S')]), true));

        self::assertFalse($this->isOnline('DD-1'));
        self::assertTrue($this->isOnline('PP-1'));
        self::assertSame(['DD-1'], $this->withdrawn());
    }

    public function testAProductStaysTheOneOfTheSupplierThatCreatedIt(): void
    {
        $this->theCatalogOfTheSupplier();
        $other = (new SupplierModelRepository())->save($this->anotherModel());
        (new ReviewMarkRepository())->add($other->id, ReviewMarkRepository::EVERY_LINE, null, 'A mark of the other supplier');
        // DD, created by Acme, is then updated by the file of the other supplier, which creates QQ
        $this->apply($this->imported($this->depositTariff([$this->line('DD-1-S', '45,00'), $this->line('QQ-1-S')], $other->id), false));
        self::assertSame($other->id, SheetStateQuery::create()->findOneByProductId($this->idOf('DD-1'))?->getSupplierModelId());
        $this->putOnline(['DD-1', 'QQ-1']);

        $this->apply($this->imported($this->depositTariff([$this->line('QQ-1-S', '46,00')], $other->id), true));
        self::assertTrue($this->isOnline('DD-1'), 'absent from the file of a supplier that did not create it');

        $this->apply($this->imported($this->depositTariff($this->theNextTariff()), true));
        self::assertFalse($this->isOnline('DD-1'), 'absent from the file of the supplier that created it');
        self::assertTrue($this->isOnline('QQ-1'));
        self::assertSame(['DD-1'], $this->withdrawn());

        foreach (static::getContainer()->get(SupplierModelOverview::class)->all() as $entry) {
            if ($entry['model']->id === $this->acmeModel()->id) {
                self::assertSame(1, $entry['withdrawn']);
            }
        }
    }

    public function testTheOriginIsNeverReplacedAndGoesWithTheModel(): void
    {
        $this->theCatalogOfTheSupplier();
        $other = (new SupplierModelRepository())->save($this->anotherModel());
        $id = $this->idOf('DD-1');
        (new SheetStateRepository())->noteOrigin($id, $other->id);
        self::assertSame($this->acmeModel()->id, $this->originOf($id));

        \CatalogAssistant\Model\SupplierModelQuery::create()->findPk($this->acmeModel()->id)->delete();

        self::assertNull($this->originOf($id));
    }

    public function testWhileAnotherProcessHandlesTheImportNothingIsDone(): void
    {
        $this->theCatalogOfTheSupplier();
        $job = $this->imported($this->depositTariff($this->theNextTariff()), true);
        $other = $this->anotherConnection();
        $other->query(\sprintf("SELECT GET_LOCK(CONCAT('ca_absence:', MD5(DATABASE()), ':j', %d), 0)", $job->getId()));

        self::assertFalse(static::getContainer()->get(AbsenceApplier::class)->apply((int) $job->getId()));
        self::assertTrue($this->isOnline('DD-1'));

        $other = null;
    }

    private function originOf(int $productId): ?int
    {
        $statement = Propel::getConnection()->prepare('SELECT `created_by_model_id` FROM `catalog_assistant_sheet_state` WHERE `product_id` = ?');
        $statement->execute([$productId]);
        $origin = $statement->fetchColumn();

        return null === $origin || '' === $origin ? null : (int) $origin;
    }

    public function testAProductWhoseVariantIsStillInTheFileIsPresentWhateverItsOwnReference(): void
    {
        $this->theCatalogOfTheSupplier();
        ProductQuery::create()->filterById($this->idOf('BB-1'))->update(['Ref' => 'RENAMED-BY-THE-MERCHANT']);
        $deposit = $this->depositTariff([$this->line('AA-1-S', '41,00'), $this->line('BB-1-S'), $this->line('CC-1-S'), $this->line('DD-1-S')]);
        $this->simulated($deposit);
        $job = $this->prepare(false, $deposit, null, null, true)['job'];

        // Not run: the import itself could give the product its reference back
        $list = (new FileListRepository())->ofJob((int) $job->getId());
        self::assertSame(0, static::getContainer()->get(AbsentProducts::class)->count((int) $list?->id, $this->acmeModel()->id));
    }

    public function testASimulationAFailedImportOrAnImportWithoutTheBoxTickedTakesNothingOffline(): void
    {
        $this->theCatalogOfTheSupplier();
        $deposit = $this->depositTariff([$this->line('AA-1-S', '41,00')]);

        $this->apply($this->simulated($deposit));
        self::assertTrue($this->isOnline('DD-1'), 'a simulation');

        $job = $this->imported($deposit, false);
        $this->apply($job);
        self::assertTrue($this->isOnline('DD-1'), 'the box was not ticked');

        $failed = $this->depositTariff([$this->line('AA-1-S', '42,00')]);
        $job = $this->imported($failed, true);
        $job->setStatus(JobStatus::Failed->value)->save();
        $this->apply($job);
        self::assertTrue($this->isOnline('DD-1'), 'an import that failed');
    }

    public function testTheSameImportHandledAgainTouchesNothingMore(): void
    {
        $this->theCatalogOfTheSupplier();
        $job = $this->imported($this->depositTariff($this->theNextTariff()), true);
        $this->apply($job);
        $this->putOnline(['DD-1']);

        $this->apply($job);

        self::assertTrue($this->isOnline('DD-1'), 'what the merchant put online since stays online');
    }

    public function testAFileThatOnlyNoLongerHoldsProductsCanStillBeImported(): void
    {
        $this->theCatalogOfTheSupplier();
        $lines = array_map(fn (string $reference): string => $this->line($reference), ['AA-1-S', 'BB-1-S', 'CC-1-S', 'EE-1-S']);
        $deposit = $this->depositTariff($lines);
        $simulation = $this->simulated($deposit);
        self::assertSame(0, $simulation->getCreatedRows() + $simulation->getUpdatedRows(), 'the file changes nothing');

        try {
            $this->prepare(false, $deposit, null);
            self::fail('an import that changes nothing is refused');
        } catch (DepositRefused $refused) {
            self::assertSame('The simulation creates and updates nothing: there is nothing to import', $refused->getMessage());
        }

        $this->apply($this->run_($this->prepare(false, $deposit, null, null, true)['job']));

        self::assertFalse($this->isOnline('DD-1'));
    }

    public function testAWithdrawnProductBackInAFileIsToReviewAndStaysOffline(): void
    {
        $this->theCatalogOfTheSupplier();
        $this->apply($this->imported($this->depositTariff($this->theNextTariff()), true));
        // DD comes back with the line it had: unchanged, so CsvImporter says nothing of it
        $job = $this->imported($this->depositTariff([...$this->theNextTariff(), $this->line('DD-1-S')]), false);
        $this->apply($job);

        self::assertFalse($this->isOnline('DD-1'), 'never put online on its own');
        self::assertSame(SheetStatus::ToReview, $this->statusOf('DD-1'));
        self::assertSame(Withdrawals::BACK_IN_THE_FILE, (new SheetStateRepository())->reasonsOf($this->idOf('DD-1'))[Withdrawals::REASON] ?? null);
        self::assertSame([], $this->withdrawn());
        self::assertNull(SheetStateQuery::create()->findOneByProductId($this->idOf('DD-1'))->getWithdrawnAt());
    }

    public function testAWithdrawnProductPutOnlineByHandGetsItsStateBackWhenTheFileHoldsItAgain(): void
    {
        $this->theCatalogOfTheSupplier();
        $this->apply($this->imported($this->depositTariff($this->theNextTariff()), true));
        $this->putOnline(['DD-1']);

        // The price of AA changes, so that there is something to import
        $this->apply($this->imported($this->depositTariff([$this->line('AA-1-S', '41,00'), $this->line('DD-1-S')]), false));

        self::assertTrue($this->isOnline('DD-1'));
        self::assertSame(SheetStatus::Imported, $this->statusOf('DD-1'));
        self::assertNull(SheetStateQuery::create()->findOneByProductId($this->idOf('DD-1'))->getWithdrawnAt());
    }

    public function testAMarkOnAReturningLineWaitsWithTheSheetUntilTheImportIsOver(): void
    {
        $this->theCatalogOfTheSupplier();
        $this->apply($this->imported($this->depositTariff($this->theNextTariff()), true));
        (new ReviewMarkRepository())->add($this->acmeModel()->id, ReviewMarkRepository::EVERY_LINE, null, 'A mark of the merchant');

        $job = $this->imported($this->depositTariff([...$this->theNextTariff(), $this->line('DD-1-S', '45,00')]), false);
        self::assertSame(SheetStatus::Withdrawn, $this->statusOf('DD-1'), 'a mark on a line does not move a withdrawn sheet during the import');
        $this->apply($job);

        self::assertSame(SheetStatus::ToReview, $this->statusOf('DD-1'));
        $reasons = (new SheetStateRepository())->reasonsOf($this->idOf('DD-1'));
        self::assertSame(['A mark of the merchant', Withdrawals::BACK_IN_THE_FILE], [$reasons[ReviewMarkRepository::EVERY_LINE] ?? null, $reasons[Withdrawals::REASON] ?? null]);
    }

    public function testALineThatCannotBeReadTakesNothingOffline(): void
    {
        $this->theCatalogOfTheSupplier();
        $job = $this->imported($this->depositTariff([$this->line('AA-1-S', '41,00'), 'DD-1-S;broken']), true);
        $this->apply($job);

        self::assertSame(1, (new FileListRepository())->ofJob((int) $job->getId())?->unreadableLines);
        self::assertTrue($this->isOnline('DD-1'));
    }

    public function testAWithdrawnSheetIsNeitherWrittenNorPutOnlineAndCountsApart(): void
    {
        $this->theCatalogOfTheSupplier();
        $this->putOnline(['AA-1', 'BB-1', 'CC-1'], false);
        $this->putOnline(['AA-1', 'BB-1', 'CC-1']);
        $model = $this->acmeModel()->id;
        $sheets = new WritingSheetRepository();
        self::assertContains($dropped = $this->idOf('DD-1'), $sheets->waitingFor($model));

        $this->apply($this->imported($this->depositTariff($this->theNextTariff()), true));

        self::assertNotContains($dropped, $sheets->waitingFor($model), 'not written');

        $actions = static::getContainer()->get(SheetReviewActions::class);
        $actions->validate($model, [$dropped]);

        foreach (static::getContainer()->get(\CatalogAssistant\Sheet\Review\SheetReviewQuery::class)->templates($model, Lang::getDefaultLanguage()->getLocale()) as $tab) {
            $actions->validateAll(new SheetReviewFilter($model, $tab->templateId, null, Lang::getDefaultLanguage()->getLocale()));
            $actions->publish($model, $tab->templateId);
        }

        self::assertFalse($this->isOnline('DD-1'), 'not put online by "validate all" then "put everything online"');
        self::assertSame(SheetStatus::Withdrawn, $this->statusOf('DD-1'));

        foreach (static::getContainer()->get(SupplierModelOverview::class)->all() as $entry) {
            if ($entry['model']->id === $model) {
                self::assertSame([4, 1], [$entry['sheets'], $entry['withdrawn']]);
            }
        }
    }

    public function testAnImportHandledFromTheQueueTakesTheProductsOfflineAfterIt(): void
    {
        $this->theCatalogOfTheSupplier();
        $deposit = $this->depositTariff($this->theNextTariff());
        $this->simulated($deposit);
        $job = $this->prepare(false, $deposit, null, null, true)['job'];

        static::getContainer()->get(MessageBusInterface::class)->dispatch(new Envelope(new RunCatalogImportJob((int) $job->getId()), [new ReceivedStamp('async_heavy')]));

        self::assertFalse($this->isOnline('DD-1'), 'the import first, then what follows it');
    }

    public function testAnImportRunByTheCommandTakesTheProductsOfflineWhenItEnds(): void
    {
        $this->theCatalogOfTheSupplier();
        $deposit = $this->depositTariff($this->theNextTariff());
        $this->simulated($deposit);
        $job = $this->prepare(false, $deposit, null, null, true)['job'];

        $application = new Application(static::$kernel);
        $application->setAutoExit(false);
        $tester = new ApplicationTester($application);
        $tester->run(['command' => 'csvimporter:run-job', 'job' => (string) $job->getId()]);

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertFalse($this->isOnline('DD-1'));
    }

    private function anotherConnection(): \PDO
    {
        $database = Propel::getConnection()->query('SELECT DATABASE()')->fetchColumn();

        return new \PDO(\sprintf('mysql:host=%s;port=%s;dbname=%s', $_SERVER['DATABASE_HOST'], $_SERVER['DATABASE_PORT'], $database), $_SERVER['DATABASE_USER'], $_SERVER['DATABASE_PASSWORD']);
    }

    /**
     * The import asked, not run: its job is queued.
     */
    private function queued(array $lines, bool $withdrawAbsent = true): CsvImporterJob
    {
        $deposit = $this->depositTariff($lines);
        $this->simulated($deposit);

        return $this->prepare(false, $deposit, null, null, $withdrawAbsent)['job'];
    }

    /**
     * A newer file, imported and followed to the end: it holds DD and creates FF, put online.
     */
    private function aNewerFileIsImported(): void
    {
        $this->apply($this->imported($this->depositTariff([...$this->theNextTariff(), $this->line('DD-1-S'), $this->line('FF-1-S')]), false));
        $this->putOnline(['FF-1']);
    }

    private function handle(CsvImporterJob $job): void
    {
        static::getContainer()->get(AfterImportHandler::class)(new RunCatalogImportJob((int) $job->getId()));
    }

    private function runTheCommand(CsvImporterJob $job): int
    {
        $application = new Application(static::$kernel);
        $application->setAutoExit(false);
        $tester = new ApplicationTester($application);
        $tester->run(['command' => 'csvimporter:run-job', 'job' => (string) $job->getId()]);

        return $tester->getStatusCode();
    }

    public function testAFollowUpHandledLateAfterANewerImportTakesNothingOffline(): void
    {
        $this->theCatalogOfTheSupplier();
        $first = $this->imported($deposit = $this->depositTariff($this->theNextTariff()), true);
        $this->aNewerFileIsImported();

        $this->handle($first);

        self::assertSame([true, true], array_map($this->isOnline(...), ['DD-1', 'FF-1']));
        self::assertSame(AbsenceRetry::Superseded, static::getContainer()->get(AbsenceApplier::class)->retryOf((new DepositRepository())->find($deposit)));
    }

    public function testAFollowUpHandledLateBringsNothingBackFromAnOlderFile(): void
    {
        $this->theCatalogOfTheSupplier();
        $this->apply($this->imported($this->depositTariff($this->theNextTariff()), true));
        // This file holds DD again, the newer one no longer does
        $older = $this->imported($this->depositTariff([...$this->theNextTariff(), $this->line('DD-1-S')]), false);
        $this->apply($this->imported($this->depositTariff([$this->line('AA-1-S', '41,00')]), false));

        $this->handle($older);

        self::assertSame(SheetStatus::Withdrawn, $this->statusOf('DD-1'));
    }

    public function testACommandRunningAnImportOvertakenByANewerOneTakesNothingOffline(): void
    {
        $this->theCatalogOfTheSupplier();
        $first = $this->queued($this->theNextTariff());
        $this->aNewerFileIsImported();

        self::assertSame(0, $this->runTheCommand($first));

        self::assertSame([true, true], array_map($this->isOnline(...), ['DD-1', 'FF-1']));
    }

    public function testACommandThatRefusesItsJobIsFollowedByNothing(): void
    {
        $this->theCatalogOfTheSupplier();
        $job = $this->imported($this->depositTariff($this->theNextTariff()), true);

        self::assertSame(1, $this->runTheCommand($job), 'the job is done already');

        self::assertTrue($this->isOnline('DD-1'));
        self::assertFalse((new FileListRepository())->ofJob((int) $job->getId())?->applied);
    }

    public function testWhatFollowsTwoImportsOfASupplierIsNotDoneAtTheSameTime(): void
    {
        $this->theCatalogOfTheSupplier();
        $job = $this->imported($this->depositTariff($this->theNextTariff()), true);
        $other = $this->anotherConnection();
        $other->query(\sprintf("SELECT GET_LOCK(CONCAT('ca_absence:', MD5(DATABASE()), ':s', %d), 0)", $this->acmeModel()->id));
        $container = static::getContainer();
        $applier = new AbsenceApplier(new FileListRepository(), new ImportJobRepository(), new DepositRepository(), $container->get(Withdrawals::class), new SupplierImports(new SupplierModelRepository()), new AbsentProducts(), 0);

        try {
            $applier->apply((int) $job->getId());
            self::fail('what follows another import of the supplier is running');
        } catch (SupplierBusy) {
        } finally {
            $other = null;
        }

        self::assertTrue($this->isOnline('DD-1'));
        $applier->apply((int) $job->getId());
        self::assertFalse($this->isOnline('DD-1'), 'once the other one is over');
    }

    public function testAnImportAskedWhileTheProductsAreTakenOfflineStopsBeforeTheyAreWritten(): void
    {
        $this->theCatalogOfTheSupplier();
        $job = $this->imported($this->depositTariff($this->theNextTariff()), true);
        // The other import is asked the moment the products to take offline are locked
        $asking = new class($job) extends AbstractLogger {
            public bool $asked = false;

            public function __construct(private readonly CsvImporterJob $job)
            {
            }

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                if (!$this->asked && str_contains((string) $message, 'FROM `product` WHERE `id` IN') && str_contains((string) $message, 'FOR UPDATE')) {
                    $this->asked = true;
                    (new ImportJobRepository())->create($this->job->getProfileId(), $this->job->getSourcePath(), 'later.csv', ImportMode::CreateOrUpdate, false, null);
                }
            }
        };
        $connection = Propel::getWriteConnection(ProductTableMap::DATABASE_NAME);
        $connection->useDebug(true);
        $connection->setLogger($asking);

        try {
            $this->apply($job);
        } finally {
            $connection->useDebug(false);
            $connection->setLogger(new NullLogger());
        }

        self::assertTrue($asking->asked);
        self::assertTrue($this->isOnline('DD-1'));
        self::assertFalse((new FileListRepository())->ofJob((int) $job->getId())?->applied);
    }

    public function testAnImportThatStoppedOnAnErrorIsFollowedByTheDeliveryThatRunsItAgain(): void
    {
        $this->theCatalogOfTheSupplier();
        $job = $this->queued([$this->line('AA-1-S', '41,00'), $this->line('BB-1-S'), $this->line('CC-1-S')]);
        // The first time the import records how far it got, the database fails
        $failing = new class extends AbstractLogger {
            private bool $failed = false;

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                if (!$this->failed && str_contains((string) $message, 'UPDATE `csv_importer_job`') && str_contains((string) $message, 'processed_rows')) {
                    $this->failed = true;

                    throw new \RuntimeException('The disk is full');
                }
            }
        };
        $connection = Propel::getWriteConnection(ProductTableMap::DATABASE_NAME);
        $connection->useDebug(true);
        $connection->setLogger($failing);
        $bus = static::getContainer()->get(MessageBusInterface::class);
        $failure = null;

        try {
            $bus->dispatch(new Envelope(new RunCatalogImportJob((int) $job->getId()), [new ReceivedStamp('async_heavy')]));
        } catch (HandlerFailedException $caught) {
            $failure = $caught;
        } finally {
            $connection->useDebug(false);
            $connection->setLogger(new NullLogger());
        }

        self::assertNotNull($failure);
        [$ofTheImport, $ofWhatFollows] = array_values($failure->getWrappedExceptions());
        self::assertSame($ofTheImport, $failure->getPrevious(), 'the error of the import stays the one reported');
        self::assertStringContainsString('The disk is full', $ofTheImport->getMessage());
        self::assertInstanceOf(ImportToBeReplayed::class, $ofWhatFollows);
        self::assertInstanceOf(UnrecoverableExceptionInterface::class, $ofWhatFollows, 'it asks for no delivery of its own');
        self::assertTrue($this->isOnline('DD-1'));

        // The delivery a retry makes: the handlers recorded as done are skipped
        $bus->dispatch($failure->getEnvelope());

        self::assertFalse($this->isOnline('DD-1'));
    }

    public function testAJobWaitingOrCancelledFailsNothingMore(): void
    {
        $this->theCatalogOfTheSupplier();
        $job = $this->queued($this->theNextTariff());

        $this->handle($job);
        (new ImportJobRepository())->abandon($job);
        $this->handle($job);

        self::assertTrue($this->isOnline('DD-1'));
    }

    public function testAnImportAskedBeforeAnotherImportOfTheSupplierIsNotMade(): void
    {
        $this->theCatalogOfTheSupplier();
        $deposit = $this->depositTariff($this->theNextTariff());
        $this->simulated($deposit);
        $bus = new RecordingBus();
        $asked = $this->launcher($bus)->import($deposit, null);
        // Another delivery goes through before the worker takes this one
        $this->aNewerFileIsImported();
        $message = $bus->messages[0];
        self::assertInstanceOf(RunDepositImport::class, $message);

        $this->runner()->run($message->runId);

        self::assertSame('Another import of this supplier was made since the simulation: simulate again', (new ImportRunRepository())->progress($asked->runId)?->error);
    }

    public function testTheChoiceOfALaterRequestDoesNotChangeWhatAnImportWasAskedToDo(): void
    {
        $this->theCatalogOfTheSupplier();
        // The price of AA changes, so that there is something to import
        $deposit = $this->depositTariff([$this->line('AA-1-S', '41,00'), $this->line('BB-1-S'), $this->line('CC-1-S')]);
        $this->simulated($deposit);
        $job = $this->prepare(false, $deposit, null)['job'];
        $job->setStatus(JobStatus::Failed->value)->save();
        // Asked again with the box ticked, then given up before any worker took it
        $launcher = $this->launcher(new RecordingBus());
        $launcher->cancel($launcher->import($deposit, null, true, $this->announcedAbsent($deposit))->runId);

        // The first job is run again
        $job->setStatus(JobStatus::Queued->value)->save();
        $this->apply($this->run_($job));

        self::assertTrue($this->isOnline('DD-1'));
    }

    public function testAfterAFailedImportTheBoxCanStillBeTicked(): void
    {
        $this->theCatalogOfTheSupplier();
        $deposit = $this->depositTariff($this->theNextTariff());
        $this->simulated($deposit);
        $this->prepare(false, $deposit, null, null, true)['job']->setStatus(JobStatus::Failed->value)->save();
        self::assertSame(1, $this->announcedAbsent($deposit), 'the page still shows the box');

        $this->apply($this->run_($this->prepare(false, $deposit, null, null, true)['job']));

        self::assertFalse($this->isOnline('DD-1'));
    }

    /**
     * The import that only holds AA: BB, CC and DD are absent, and announced.
     */
    private function importWithThreeAbsentProducts(): CsvImporterJob
    {
        $this->theCatalogOfTheSupplier();

        return $this->imported($this->depositTariff([$this->line('AA-1-S', '41,00')]), true);
    }

    private function listOf(CsvImporterJob $job): FileListing
    {
        $list = (new FileListRepository())->ofJob((int) $job->getId());
        self::assertNotNull($list);

        return $list;
    }

    public function testNothingIsTakenOfflineWhenMoreProductsAreAbsentThanAnnounced(): void
    {
        $job = $this->importWithThreeAbsentProducts();
        $this->putOnline(['EE-1']);

        $this->apply($job);

        self::assertSame([true, true, true, true], array_map($this->isOnline(...), ['BB-1', 'CC-1', 'DD-1', 'EE-1']));
        self::assertSame([true, true, 0], [$this->listOf($job)->applied, $this->listOf($job)->withdrawalRefused, $this->listOf($job)->withdrawnCount]);
    }

    /**
     * What follows the job, one product at a time, the closure being called each time products are about to be locked.
     *
     * @param \Closure(int): void $atEachSlice
     */
    private function followByOne(CsvImporterJob $job, \Closure $atEachSlice): void
    {
        $container = static::getContainer();
        $withdrawals = new Withdrawals(new AbsentProducts(), new SheetStateRepository(), $container->get(SharedCacheInvalidator::class), $container->get('event_dispatcher'), 1);
        $applier = new AbsenceApplier(new FileListRepository(), new ImportJobRepository(), new DepositRepository(), $withdrawals, new SupplierImports(new SupplierModelRepository()), new AbsentProducts());
        $logger = new class($atEachSlice) extends AbstractLogger {
            private int $slices = 0;

            public function __construct(private readonly \Closure $atEachSlice)
            {
            }

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                if (str_contains((string) $message, 'FROM `product` WHERE `id` IN') && str_contains((string) $message, 'FOR UPDATE')) {
                    ($this->atEachSlice)(++$this->slices);
                }
            }
        };
        $connection = Propel::getWriteConnection(ProductTableMap::DATABASE_NAME);
        $connection->useDebug(true);
        $connection->setLogger($logger);

        try {
            $applier->apply((int) $job->getId());
        } finally {
            $connection->useDebug(false);
            $connection->setLogger(new NullLogger());
        }
    }

    private function cutAtTheSecondProduct(CsvImporterJob $job): void
    {
        try {
            $this->followByOne($job, static fn (int $slice) => 2 === $slice ? throw new \RuntimeException('cut') : null);
            self::fail('the run is cut');
        } catch (\RuntimeException $cut) {
            self::assertSame('cut', $cut->getMessage());
        }
    }

    public function testARunResumedAfterACutShowsTheTotal(): void
    {
        $this->theCatalogOfTheSupplier();
        $this->apply($this->imported($this->depositTariff($this->theNextTariff()), true));
        // DD is back, BB and CC are no longer there
        $job = $this->imported($this->depositTariff([$this->line('AA-1-S', '41,00'), $this->line('DD-1-S')]), true);

        $this->cutAtTheSecondProduct($job);
        self::assertSame([false, 1, 1], [$this->listOf($job)->applied, $this->listOf($job)->withdrawnCount, $this->listOf($job)->returnedCount]);
        $this->apply($job);

        self::assertSame([false, false], array_map($this->isOnline(...), ['BB-1', 'CC-1']));
        self::assertSame([true, 2, 1], [$this->listOf($job)->applied, $this->listOf($job)->withdrawnCount, $this->listOf($job)->returnedCount]);
    }

    public function testARunResumedAfterACutCountsWhatWasAlreadyDoneAgainstTheNumberAnnounced(): void
    {
        $job = $this->importWithThreeAbsentProducts();
        $this->cutAtTheSecondProduct($job);
        // Three are left to take offline, one of the three announced is done
        $this->putOnline(['EE-1']);

        $this->apply($job);

        self::assertSame([false, true, true, true], array_map($this->isOnline(...), ['BB-1', 'CC-1', 'DD-1', 'EE-1']));
        self::assertSame([true, 1], [$this->listOf($job)->withdrawalRefused, $this->listOf($job)->withdrawnCount]);
    }

    public function testAProductPutOnlineWhileTheOthersAreTakenOfflineNeverExceedsTheNumberAnnounced(): void
    {
        $job = $this->importWithThreeAbsentProducts();

        $this->followByOne($job, fn (int $slice) => 1 === $slice ? $this->putOnline(['EE-1']) : null);

        self::assertSame([false, false, false, true], array_map($this->isOnline(...), ['BB-1', 'CC-1', 'DD-1', 'EE-1']));
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function endsTooOldToBeFollowed(): iterable
    {
        yield 'ended more than a day ago' => ['-25 hours'];
        yield 'no end recorded' => [null];
    }

    #[DataProvider('endsTooOldToBeFollowed')]
    public function testWhatFollowsAnImportIsNotRunLongAfterItsEnd(?string $end): void
    {
        $this->theCatalogOfTheSupplier();
        $job = $this->imported($deposit = $this->depositTariff($this->theNextTariff()), true);
        $job->setFinishedAt(null === $end ? null : new \DateTime($end))->save();

        $this->apply($job);
        $this->handle($job);

        self::assertTrue($this->isOnline('DD-1'));
        self::assertSame(AbsenceRetry::Expired, static::getContainer()->get(AbsenceApplier::class)->retryOf((new DepositRepository())->find($deposit)));
    }

    public function testWhatFollowsAnImportIsStillRunLessThanADayAfterItsEnd(): void
    {
        $this->theCatalogOfTheSupplier();
        $job = $this->imported($this->depositTariff($this->theNextTariff()), true);
        $job->setFinishedAt(new \DateTime('-23 hours'))->save();

        $this->apply($job);

        self::assertFalse($this->isOnline('DD-1'));
    }

    public function testTheChoiceFollowsAnImportWhoseReferencesCouldNotBeListed(): void
    {
        $this->theCatalogOfTheSupplier();
        $deposit = $this->depositTariff([$this->line('AA-1-S', '41,00')]);
        $this->simulated($deposit);
        $failing = new class extends AbstractLogger {
            public function log($level, \Stringable|string $message, array $context = []): void
            {
                if (str_contains((string) $message, 'INSERT IGNORE INTO `catalog_assistant_file_reference`')) {
                    throw new \RuntimeException('The disk is full');
                }
            }
        };
        $connection = Propel::getWriteConnection(ProductTableMap::DATABASE_NAME);
        $connection->useDebug(true);
        $connection->setLogger($failing);

        try {
            $job = $this->prepare(false, $deposit, null, null, true)['job'];
        } finally {
            $connection->useDebug(false);
            $connection->setLogger(new NullLogger());
        }

        self::assertNull((new FileListRepository())->shownBy((new DepositRepository())->find($deposit)), 'a list without references is compared with nothing');
        $this->apply($this->run_($job));

        self::assertTrue($this->isOnline('DD-1'));
        self::assertSame(AbsenceRetry::Impossible, static::getContainer()->get(AbsenceApplier::class)->retryOf((new DepositRepository())->find($deposit)));
    }

    public function testTheNamesOfTheLocksFitTheServerWhateverTheNumber(): void
    {
        $repository = new FileListRepository();

        foreach (['JOB_LOCK', 'SUPPLIER_LOCK'] as $lock) {
            $name = (string) (new \ReflectionClassConstant($repository, $lock))->getValue();
            $statement = Propel::getConnection()->prepare('SELECT CHAR_LENGTH('.$name.'), INSTR('.$name.', MD5(DATABASE()))');
            $statement->execute([\PHP_INT_MAX, \PHP_INT_MAX]);
            [$length, $database] = $statement->fetch(\PDO::FETCH_NUM);

            self::assertLessThanOrEqual(64, (int) $length, $lock);
            self::assertGreaterThan(0, (int) $database, $lock.' is the one of this database');
        }

        self::assertTrue($repository->lockJob(\PHP_INT_MAX));
        $repository->unlockJob(\PHP_INT_MAX);
    }
}
