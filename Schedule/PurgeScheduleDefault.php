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

namespace CatalogAssistant\Schedule;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Gives CATALOG_ASSISTANT_SCHEDULE_PURGE its value when the environment does not set it, as the core does for the
 * variables of its own tasks. The default is declared here and not in an XML file of the module, which would lower-case
 * the name of the parameter.
 */
final class PurgeScheduleDefault implements CompilerPassInterface
{
    public const DEFAULT_EXPRESSION = '45 3 * * *';

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasParameter('env(CATALOG_ASSISTANT_SCHEDULE_PURGE)')) {
            $container->setParameter('env(CATALOG_ASSISTANT_SCHEDULE_PURGE)', self::DEFAULT_EXPRESSION);
        }
    }
}
