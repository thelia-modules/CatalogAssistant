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

namespace CatalogAssistant\Security;

/**
 * ACL resources owned by the module, besides the access the profiles grant per module.
 *
 * The resource is declared to the container and seeded into `resource` and `profile_resource` on activation and on
 * every update: without its rows, `SecurityContext` denies it to every profile but the super administrator, and the
 * profile screen could never grant it.
 */
final class CatalogAssistantResources
{
    /**
     * Validating sheets, correcting them and putting them online: what makes a product visible in the shop. Checked on
     * UPDATE, apart from the access to the module that lets a profile drop files, analyse and simulate.
     */
    public const string PUBLISH = 'admin.catalogassistant.publish';

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        return [self::PUBLISH];
    }
}
