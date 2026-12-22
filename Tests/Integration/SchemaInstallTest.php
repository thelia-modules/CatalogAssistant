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

namespace CatalogAssistant\Tests\Integration;

use CatalogAssistant\CatalogAssistant;
use Propel\Runtime\Propel;
use Thelia\Test\IntegrationTestCase;

/**
 * Activating the module on a shop installed without it creates its tables. The test drops the tables of the database,
 * which commits: it cannot run inside the transaction of a test, and it ends with the tables as the schema declares them.
 */
final class SchemaInstallTest extends IntegrationTestCase
{
    protected bool $useTransaction = false;

    public function testTheFirstActivationCreatesTheTablesAndTheNextOneKeepsTheData(): void
    {
        $declared = $this->tables();
        self::assertNotEmpty($declared);
        $this->dropTables();

        (new CatalogAssistant())->postActivation(Propel::getConnection());
        self::assertSame($declared, $this->tables());

        $connection = Propel::getConnection();
        $connection->exec('INSERT INTO `catalog_assistant_analysis_series` (`name`, `locale`, `status`) VALUES (\'kept\', \'en_US\', \'open\')');

        (new CatalogAssistant())->postActivation($connection);
        self::assertSame(1, (int) $connection->query('SELECT COUNT(*) FROM `catalog_assistant_analysis_series` WHERE `name` = \'kept\'')->fetchColumn());

        $connection->exec('DELETE FROM `catalog_assistant_analysis_series` WHERE `name` = \'kept\'');
    }

    private function dropTables(): void
    {
        $connection = Propel::getConnection();
        $connection->exec('SET FOREIGN_KEY_CHECKS = 0');

        foreach ($this->tables() as $table) {
            $connection->exec(\sprintf('DROP TABLE `%s`', $table));
        }

        $connection->exec('SET FOREIGN_KEY_CHECKS = 1');
    }

    /**
     * @return list<string>
     */
    private function tables(): array
    {
        $statement = Propel::getConnection()->prepare('SELECT `TABLE_NAME` FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` LIKE \'catalog\_assistant\_%\' ORDER BY `TABLE_NAME`');
        $statement->execute();

        return array_map(strval(...), $statement->fetchAll(\PDO::FETCH_COLUMN));
    }
}
