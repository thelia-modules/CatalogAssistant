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
 * A shop that installed the module as first published, or in version 1.0.1, moves up by the update of the module. The test changes the tables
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

    private const ADDED_COLUMNS = [
        'catalog_assistant_import_run' => ['withdraw_absent', 'announced_absent'],
        'catalog_assistant_sheet_state' => ['withdrawn_at', 'state_before_withdrawal', 'created_by_model_id'],
    ];

    protected function tearDown(): void
    {
        $this->update();
        parent::tearDown();
    }

    public function testAShopOfTheFirstVersionGetsTheWiderColumnsAndThePreparationsAndTheUpdateCanBePlayedAgain(): void
    {
        $this->assertTheUpdateGivesTheDeclaredTables($this->backToTheFirstVersion(...), '1.0.0');
    }

    public function testAShopOfTheVersion101GetsWhatTheWithdrawalOfProductsAdds(): void
    {
        $this->assertTheUpdateGivesTheDeclaredTables($this->backToTheVersion101(...), '1.0.1');
    }

    public function testTablesMadeWithoutTheLatestColumnsGetThem(): void
    {
        $this->assertTheUpdateGivesTheDeclaredTables(static function (): void {
            $connection = Propel::getConnection();
            $connection->exec('ALTER TABLE `catalog_assistant_file_list` DROP COLUMN `empty_reference_lines`, DROP COLUMN `withdraw_absent`, DROP COLUMN `announced_absent`, DROP COLUMN `withdrawal_refused`');
            $connection->exec('ALTER TABLE `catalog_assistant_import_run` DROP COLUMN `withdraw_absent`, DROP COLUMN `announced_absent`');
        }, '1.0.1');
    }

    private function assertTheUpdateGivesTheDeclaredTables(\Closure $goBack, string $from): void
    {
        $declared = $this->shape();
        $goBack();

        self::assertNotSame($declared, $this->shape());

        $this->update($from);
        self::assertSame($declared, $this->shape());

        $this->update($from);
        self::assertSame($declared, $this->shape());
    }

    private function update(string $from = '1.0.0'): void
    {
        (new CatalogAssistant())->postUpdate($from, '1.1.0');
    }

    private function backToTheFirstVersion(): void
    {
        $connection = Propel::getConnection();
        $this->backToTheVersion101();
        $connection->exec('DROP TABLE IF EXISTS `catalog_assistant_import_run`');

        foreach (self::COLUMNS as $table => $columns) {
            foreach ($columns as $column) {
                $nullable = 'YES' === $this->value('SELECT `IS_NULLABLE` FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = ? AND `COLUMN_NAME` = ?', [$table, $column]);
                $connection->exec(\sprintf('ALTER TABLE `%s` MODIFY `%s` TEXT%s', $table, $column, $nullable ? '' : ' NOT NULL'));
            }
        }
    }

    private function backToTheVersion101(): void
    {
        $connection = Propel::getConnection();
        $connection->exec('DROP TABLE IF EXISTS `catalog_assistant_file_reference`');
        $connection->exec('DROP TABLE IF EXISTS `catalog_assistant_file_list`');

        $connection->exec('ALTER TABLE `catalog_assistant_sheet_state` DROP FOREIGN KEY `fk_catalog_assistant_sheet_state_created_by_model`');

        foreach (self::ADDED_COLUMNS as $table => $columns) {
            foreach ($columns as $column) {
                $connection->exec(\sprintf('ALTER TABLE `%s` DROP COLUMN `%s`', $table, $column));
            }
        }
    }

    /**
     * @return list<string> every column of the tables the update touches: name, type, nullability
     */
    private function shape(): array
    {
        $tables = [...array_keys(self::COLUMNS), 'catalog_assistant_sheet_state', 'catalog_assistant_import_run', 'catalog_assistant_file_list', 'catalog_assistant_file_reference'];
        $statement = Propel::getConnection()->prepare('SELECT CONCAT(`TABLE_NAME`, \'.\', `COLUMN_NAME`, \' \', `DATA_TYPE`, \' \', `IS_NULLABLE`, \' \', `COLUMN_KEY`, \' \', COALESCE(`COLUMN_DEFAULT`, \'-\')) FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` IN ('.implode(', ', array_fill(0, \count($tables), '?')).') ORDER BY `TABLE_NAME`, `ORDINAL_POSITION`');
        $statement->execute($tables);

        $columns = array_map(strval(...), $statement->fetchAll(\PDO::FETCH_COLUMN));

        $statement = Propel::getConnection()->prepare('SELECT CONCAT(`CONSTRAINT_NAME`, \' \', `REFERENCED_TABLE_NAME`, \' \', `UPDATE_RULE`, \' \', `DELETE_RULE`) FROM `information_schema`.`REFERENTIAL_CONSTRAINTS` WHERE `CONSTRAINT_SCHEMA` = DATABASE() AND `TABLE_NAME` IN ('.implode(', ', array_fill(0, \count($tables), '?')).') ORDER BY `CONSTRAINT_NAME`');
        $statement->execute($tables);

        return [...$columns, ...array_map(strval(...), $statement->fetchAll(\PDO::FETCH_COLUMN))];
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
