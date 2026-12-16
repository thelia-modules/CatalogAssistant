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

namespace CatalogAssistant\Tests\Integration\Deposit;

use CatalogAssistant\Analysis\Run\AnalysisRefused;
use CatalogAssistant\Analysis\Run\AnalysisRunRepository;
use CatalogAssistant\Deposit\Deposit;
use CatalogAssistant\Deposit\DepositImport;
use CatalogAssistant\Deposit\DepositRefused;
use CatalogAssistant\Deposit\DepositRepository;
use CatalogAssistant\FeatureReference\Run\FeatureRunRefused;
use CatalogAssistant\FeatureReference\Run\FeatureRunRepository;
use CatalogAssistant\Import\ImportLauncher;
use CatalogAssistant\Merge\DepositMerger;
use CatalogAssistant\Merge\ReaderFactoryWorkSourceOpener;
use CatalogAssistant\Merge\WorkFileBuilder;
use CatalogAssistant\Merge\WorkFileStore;
use CatalogAssistant\Merge\WorkSource;
use CatalogAssistant\Merge\WorkSourceOpener;
use CatalogAssistant\Merge\WorkTable;
use CatalogAssistant\Model\FeatureRunQuery;
use CatalogAssistant\Model\Map\WorkRowTableMap;
use CatalogAssistant\Model\SupplierModelQuery;
use CatalogAssistant\Profile\ProfileGenerator;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CatalogAssistant\Tests\Integration\RecordingJobStarter;
use CatalogAssistant\Tests\Unit\Supplier\SupplierModelDefinitionTest;
use CsvImporter\Admin\ImageArchiveExtractor;
use CsvImporter\Admin\UploadStore;
use CsvImporter\Job\ImportJobRepository;
use CsvImporter\Mapping\MappingValidator;
use CsvImporter\Parsing\NumberParser;
use CsvImporter\Profile\ProfileRepository;
use CsvImporter\Reader\ReaderFactory;
use CsvImporter\Rule\RuleSetFactory;
use Propel\Runtime\Propel;

/**
 * What reads the files of a deposit holds them with a mark, outside any transaction. A lock is only seen from another
 * connection, and a row only from another connection once it is committed: this test commits, and removes what it
 * created.
 */
final class DepositLockTest extends DepositTestCase
{
    private const NAME = 'Lock zz';
    private const FEATURES = "Référence;Caractéristique;Valeur\nCA-100-S;Couleur;NR\n";
    private const TARIFF = "Référence;Désignation;Famille;Marque;Prix achat HT;Stock;Poids (g);EAN;Taille;Descriptif\nCA-100-S;CASQUE JET ABS;CASQUES JET;Acme;40,00;5;1250;;S;Jet helmet\n";

    protected bool $useTransaction = false;

    private ?\PDO $other = null;

    /** @var list<int> */
    private array $deposits = [];

    protected function tearDown(): void
    {
        $this->other?->rollBack();
        $this->other = null;

        foreach ($this->deposits as $id) {
            FeatureRunQuery::create()->filterByDepositId($id)->delete();
            $this->store()->discard($id);
        }

        SupplierModelQuery::create()->filterByName(self::NAME)->delete();
        parent::tearDown();
    }

    private function deposited(): Deposit
    {
        $model = SupplierModelDefinitionTest::example();
        $model['name'] = self::NAME;
        $model['files'][0]['pattern'] = 'acme_tarif_*.csv';
        $model['files'][0]['sheet'] = null;
        $saved = (new SupplierModelRepository())->save(SupplierModelDefinition::fromArray($model));
        $deposit = $this->store()->store([$this->upload('acme_tarif_2026.csv', self::TARIFF), $this->upload('acme_caracteristiques_2026.csv', self::FEATURES)], $saved->id, null, 3);
        $this->deposits[] = $deposit->id;

        return $deposit;
    }

    /**
     * A second connection that holds the lock of the row of the deposit until the test ends.
     */
    private function holdTheDeposit(int $id): void
    {
        $this->other = $this->secondConnection();
        $this->other->beginTransaction();
        $this->other->prepare('SELECT `id` FROM `catalog_assistant_deposit` WHERE `id` = ? FOR UPDATE')->execute([$id]);
    }

    private function secondConnection(): \PDO
    {
        $configuration = Propel::getServiceContainer()->getConnectionManager(WorkRowTableMap::DATABASE_NAME)->getConfiguration();
        $connection = new \PDO($configuration['dsn'], $configuration['user'] ?? null, $configuration['password'] ?? null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $connection->exec('SET SESSION innodb_lock_wait_timeout = 1');

        return $connection;
    }

    private function isLockedFromAnotherConnection(int $id): bool
    {
        $connection = $this->secondConnection();
        $connection->beginTransaction();

        try {
            $connection->prepare('SELECT `id` FROM `catalog_assistant_deposit` WHERE `id` = ? FOR UPDATE')->execute([$id]);

            return false;
        } catch (\PDOException $failure) {
            return 1205 === ($failure->errorInfo[1] ?? null);
        } finally {
            $connection->rollBack();
        }
    }

    private function importer(WorkSourceOpener $opener): DepositImport
    {
        $table = new WorkTable();
        $models = new SupplierModelRepository();

        return new DepositImport(
            new DepositRepository(),
            $models,
            new WorkFileBuilder(new DepositMerger($table, $opener), $table, new WorkFileStore($this->directory())),
            new ImportLauncher(
                new ProfileGenerator(new MappingValidator(), new RuleSetFactory(new NumberParser())),
                new ProfileRepository(),
                new ImportJobRepository(),
                new RecordingJobStarter(),
                $models,
                new UploadStore($this->projectDirectory(), new ImageArchiveExtractor()),
            ),
            new ImportJobRepository(),
        );
    }

    private function setMark(int $id, string $modifier): void
    {
        Propel::getConnection()->prepare('UPDATE `catalog_assistant_deposit` SET `files_held_at` = ? WHERE `id` = ?')->execute([(new \DateTimeImmutable())->modify($modifier)->format('Y-m-d H:i:s'), $id]);
    }

    public function testASimulationMergesTheFilesWithAMarkAndNoTransactionAndGivesTheMarkBackOnFailure(): void
    {
        $deposit = $this->deposited();
        $seen = [];
        $real = new ReaderFactoryWorkSourceOpener(new ReaderFactory());
        $probe = new class($real, function () use ($deposit): array {
            $refused = null;

            try {
                $this->store()->add($deposit->id, [$this->upload('more.csv', "Ref\nA1\n")]);
            } catch (DepositRefused $failure) {
                $refused = $failure->getMessage();
            }

            return [
                'transaction' => Propel::getConnection()->inTransaction(),
                'rowLocked' => $this->isLockedFromAnotherConnection($deposit->id),
                'marked' => (new DepositRepository())->filesAreBeingRead($deposit->id),
                'locked' => (new DepositRepository())->filesAreLocked($deposit->id),
                'refusal' => $refused,
            ];
        }, $seen) implements WorkSourceOpener {
            public function __construct(private WorkSourceOpener $real, private \Closure $probe, private array &$seen)
            {
            }

            public function open(string $path, ?string $sheet = null, ?string $decimalSeparator = null, int $headerLines = 1): WorkSource
            {
                $this->seen[] = ($this->probe)();

                throw new \RuntimeException('stop after the probe');
            }
        };

        try {
            $this->importer($probe)->simulate($deposit->id, 3);
            self::fail('The probe stops the merge');
        } catch (\RuntimeException $stop) {
            self::assertSame('stop after the probe', $stop->getMessage());
        }

        self::assertSame([['transaction' => false, 'rowLocked' => false, 'marked' => true, 'locked' => true, 'refusal' => DepositRepository::FILES_BEING_READ]], $seen);
        self::assertFalse((new DepositRepository())->filesAreBeingRead($deposit->id), 'a merge that failed gives the files back');
        self::assertFalse((new DepositRepository())->filesAreLocked($deposit->id));
    }

    public function testAMarkOlderThanTheLimitIsTheOneOfAKilledProcessAndHoldsNothing(): void
    {
        $deposit = $this->deposited();
        $repository = new DepositRepository();

        $this->setMark($deposit->id, '-31 minutes');
        self::assertFalse($repository->filesAreBeingRead($deposit->id));
        self::assertFalse($repository->filesAreLocked($deposit->id));
        self::assertSame($deposit->id, $repository->holdFiles($deposit->id)->id, 'a new work takes the files over');

        $this->setMark($deposit->id, '-29 minutes');
        self::assertTrue($repository->filesAreBeingRead($deposit->id));
    }

    public function testAFreshMarkRefusesTheChangesOfFilesAndTheStartOfAnAnalysisOrAPreparationWithoutWaiting(): void
    {
        $deposit = $this->deposited();
        (new DepositRepository())->holdFiles($deposit->id);
        $started = microtime(true);

        try {
            (new DepositRepository())->holdFiles($deposit->id);
            self::fail('A second work cannot hold the files');
        } catch (DepositRefused $refused) {
            self::assertSame(DepositRepository::FILES_BEING_READ, $refused->getMessage());
        }

        try {
            $this->store()->remove($deposit->id, 0);
            self::fail('No file is taken out');
        } catch (DepositRefused $refused) {
            self::assertSame(DepositRepository::FILES_BEING_READ, $refused->getMessage());
        }

        try {
            (new AnalysisRunRepository())->create($deposit->id, 'fr_FR', 3);
            self::fail('No analysis starts');
        } catch (AnalysisRefused $refused) {
            self::assertSame(DepositRepository::FILES_BEING_READ, $refused->getMessage());
        }

        try {
            (new FeatureRunRepository())->create((int) $deposit->supplierModelId, $deposit->id, [], 3);
            self::fail('No preparation starts');
        } catch (FeatureRunRefused $refused) {
            self::assertSame(DepositRepository::FILES_BEING_READ, $refused->getMessage());
        }

        self::assertLessThan(1.0, microtime(true) - $started, 'refused, not waited for');
    }

    public function testAPreparationOfTheFeaturesCannotStartWhileAFileChangeHoldsTheDeposit(): void
    {
        $deposit = $this->deposited();
        $model = (int) $deposit->supplierModelId;
        $this->holdTheDeposit($deposit->id);
        Propel::getConnection()->exec('SET SESSION innodb_lock_wait_timeout = 1');

        try {
            (new FeatureRunRepository())->create($model, $deposit->id, [], 3);
            self::fail('The run must wait for the deposit row');
        } catch (\PDOException|\Propel\Runtime\Exception\PropelException $failure) {
            self::assertStringContainsString('Lock wait timeout', $failure->getMessage());
        }

        self::assertSame(0, FeatureRunQuery::create()->filterByDepositId($deposit->id)->count());
    }
}
