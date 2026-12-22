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
 * A shop that installed the module as first published moves up by the update of the module. The test changes the tables
 * of the database, which commits: it cannot run inside the transaction of a test, and it ends with the tables as the
 * schema declares them.
 */
final class SchemaUpdateTest extends IntegrationTestCase
{
    protected bool $useTransaction = false;

    private const COLUMNS = [
        'catalog_assistant_supplier_model' => ['headers', 'file_patterns', 'files', 'profile', 'dictionaries'],
        'catalog_assistant_deposit' => ['files'],
        'catalog_assistant_analysis_series' => ['proposed_model', 'pending_marks'],
        'catalog_assistant_analysis_question' => ['proposal', 'given_answer'],
        'catalog_assistant_analysis_run' => ['outcome'],
    ];

    protected function tearDown(): void
    {
        $this->update();
        parent::tearDown();
    }

    public function testAShopOfTheFirstVersionGetsTheWiderColumnsAndThePreparationsAndTheUpdateCanBePlayedAgain(): void
    {
        $declared = $this->shape();
        $this->backToTheFirstVersion();

        self::assertNotSame($declared, $this->shape());

        $this->update();
        self::assertSame($declared, $this->shape());

        $this->update();
        self::assertSame($declared, $this->shape());
    }

    private function update(): void
    {
        (new CatalogAssistant())->postUpdate('1.0.0', '1.0.1');
    }

    private function backToTheFirstVersion(): void
    {
        $connection = Propel::getConnection();
        $connection->exec('DROP TABLE IF EXISTS `catalog_assistant_import_run`');

        foreach (self::COLUMNS as $table => $columns) {
            foreach ($columns as $column) {
                $nullable = 'YES' === $this->value('SELECT `IS_NULLABLE` FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = ? AND `COLUMN_NAME` = ?', [$table, $column]);
                $connection->exec(\sprintf('ALTER TABLE `%s` MODIFY `%s` TEXT%s', $table, $column, $nullable ? '' : ' NOT NULL'));
            }
        }
    }

    /**
     * @return list<string> every column of the tables the update touches: name, type, nullability
     */
    private function shape(): array
    {
        $tables = [...array_keys(self::COLUMNS), 'catalog_assistant_import_run'];
        $statement = Propel::getConnection()->prepare('SELECT CONCAT(`TABLE_NAME`, \'.\', `COLUMN_NAME`, \' \', `DATA_TYPE`, \' \', `IS_NULLABLE`) FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` IN ('.implode(', ', array_fill(0, \count($tables), '?')).') ORDER BY `TABLE_NAME`, `ORDINAL_POSITION`');
        $statement->execute($tables);

        return array_map(strval(...), $statement->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * @param list<string> $parameters
     */
    private function value(string $sql, array $parameters): string
    {
        $statement = Propel::getConnection()->prepare($sql);
        $statement->execute($parameters);

        return (string) $statement->fetchColumn();
    }
}
