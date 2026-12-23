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

use CatalogAssistant\Absence\Withdrawals;
use CatalogAssistant\Model\SupplierModelQuery;
use CatalogAssistant\Sheet\SheetStateRepository;
use CatalogAssistant\Sheet\SheetStatus;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CatalogAssistant\Tests\Integration\CreatesProducts;
use CatalogAssistant\Tests\Unit\Supplier\SupplierModelDefinitionTest;
use Propel\Runtime\Propel;
use Thelia\Model\Map\ProductTableMap;
use Thelia\Model\ProductQuery;
use Thelia\Test\IntegrationTestCase;

/**
 * A product put online by another process while its deletion is asked. Nothing is in a transaction of the test: the
 * other process has to see the rows.
 */
final class WithdrawalDeletionLockTest extends IntegrationTestCase
{
    use CreatesProducts;

    /** Holds the row of the product, online and not committed yet, long enough for the deletion to ask for it */
    private const PUT_ONLINE = <<<'PHP'
        $connection = new PDO($argv[1], $argv[2], $argv[3], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $connection->beginTransaction();
        $connection->prepare('UPDATE `product` SET `visible` = 1 WHERE `id` = ?')->execute([$argv[4]]);
        echo "held\n";
        sleep(2);
        $connection->commit();
        PHP;

    protected bool $useTransaction = false;

    private ?int $productId = null;
    private ?int $modelId = null;

    protected function tearDown(): void
    {
        null === $this->productId || ProductQuery::create()->filterById($this->productId)->delete();
        null === $this->modelId || SupplierModelQuery::create()->filterById($this->modelId)->delete();
        parent::tearDown();
    }

    public function testAProductPutOnlineWhileItsDeletionIsAskedIsKept(): void
    {
        $data = SupplierModelDefinitionTest::example();
        $data['name'] = 'Acme locks '.bin2hex(random_bytes(3));
        $this->modelId = (int) (new SupplierModelRepository())->save(SupplierModelDefinition::fromArray($data))->id;
        $reference = 'LOCK-'.bin2hex(random_bytes(3));
        $this->productId = $this->createProduct($reference);
        (new SheetStateRepository())->set($this->productId, SheetStatus::Withdrawn, null, $this->modelId);
        (new SheetStateRepository())->noteOrigin($this->productId, $this->modelId);

        $configuration = Propel::getServiceContainer()->getConnectionManager(ProductTableMap::DATABASE_NAME)->getConfiguration();
        $other = proc_open([\PHP_BINARY, '-r', self::PUT_ONLINE, '--', $configuration['dsn'], $configuration['user'] ?? '', $configuration['password'] ?? '', (string) $this->productId], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($other);

        try {
            self::assertSame("held\n", fgets($pipes[1]), 'the other process holds the product');

            $outcome = static::getContainer()->get(Withdrawals::class)->delete($this->modelId, [$this->productId]);
        } finally {
            $errors = stream_get_contents($pipes[2]);
            $status = proc_close($other);
        }

        self::assertSame([0, ''], [$status, $errors]);
        self::assertSame(['deleted' => 0, 'kept' => [$reference]], $outcome);
        ProductTableMap::clearInstancePool();
        self::assertNotNull(ProductQuery::create()->findPk($this->productId));
    }
}
