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

namespace CatalogAssistant;

use CatalogAssistant\Schedule\PurgeScheduleDefault;
use CatalogAssistant\Security\AdminResourceSeeder;
use CatalogAssistant\Security\CatalogAssistantAdminResourcesCompiler;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;
use Symfony\Component\DependencyInjection\Loader\Configurator\ServicesConfigurator;
use Thelia\Core\Install\Database;
use Thelia\Module\BaseModule;

class CatalogAssistant extends BaseModule
{
    public const DOMAIN_NAME = 'catalogassistant';

    public function postActivation(?ConnectionInterface $con = null): void
    {
        $con ??= Propel::getConnection();
        $this->installSchema($con);
        $this->upgradeSchema($con);
        (new AdminResourceSeeder())->seed();
    }

    /**
     * A site that was active before a right existed only runs this: seeded on activation alone, the right would stay
     * denied to every profile but the super administrator.
     */
    public function update($currentVersion, $newVersion, ?ConnectionInterface $con = null): void
    {
        (new AdminResourceSeeder())->seed();
    }

    /**
     * A schema change commits the open transaction: it is played once the update is committed. Nothing calls this again
     * if it fails, so the next activation plays the scripts too.
     */
    public function postUpdate(string $currentVersion, string $newVersion): void
    {
        $this->upgradeSchema(Propel::getConnection());
    }

    /**
     * The install script drops the tables before it creates them: it runs only when the module has none at all.
     */
    private function installSchema(ConnectionInterface $connection): void
    {
        $statement = $connection->prepare('SELECT COUNT(*) FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` LIKE \'catalog\\_assistant\\_%\'');
        $statement->execute();

        if (0 === (int) $statement->fetchColumn()) {
            (new Database($connection))->insertSql(null, [__DIR__.'/Config/TheliaMain.sql']);
        }
    }

    /**
     * Every script can be replayed. A module whose tables were never installed has nothing to upgrade.
     */
    private function upgradeSchema(ConnectionInterface $connection): void
    {
        $statement = $connection->prepare('SELECT COUNT(*) FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = \'catalog_assistant_deposit\'');
        $statement->execute();

        if (1 !== (int) $statement->fetchColumn()) {
            return;
        }

        $database = new Database($connection);

        foreach (glob(__DIR__.'/Config/update/*.sql') ?: [] as $script) {
            $database->insertSql(null, [$script]);
        }
    }

    public static function getCompilers(): array
    {
        return [new CatalogAssistantAdminResourcesCompiler(), new PurgeScheduleDefault()];
    }

    public static function configureServices(ServicesConfigurator $servicesConfigurator): void
    {
        $servicesConfigurator->load(self::getModuleCode().'\\', __DIR__)
            ->exclude([
                __DIR__.'/I18n/*',
                __DIR__.'/Model/*',
                __DIR__.'/Tests/*',
            ])
            ->autowire(true)
            ->autoconfigure(true);
    }
}
