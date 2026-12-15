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

use Thelia\Model\LangQuery;
use Thelia\Model\ProfileQuery;
use Thelia\Model\ProfileResource;
use Thelia\Model\ProfileResourceQuery;
use Thelia\Model\Resource;
use Thelia\Model\ResourceQuery;

/**
 * Writes the resources of the module into `resource` and `profile_resource`, once: a resource that is already there is
 * left as the administrators set it.
 */
final readonly class AdminResourceSeeder
{
    public function seed(): void
    {
        foreach (CatalogAssistantResources::all() as $code) {
            $resource = ResourceQuery::create()->findOneByCode($code);

            if (null === $resource) {
                $resource = new Resource();
                $resource->setCode($code);

                foreach (LangQuery::create()->find() as $lang) {
                    $resource->setLocale($lang->getLocale())->setTitle($this->title($code, $lang->getLocale()));
                }

                $resource->save();
            }

            // Existing profiles start with no access at all: an administrator opens the right deliberately from the
            // profile screen. A profile that gained a row meanwhile keeps it.
            foreach (ProfileQuery::create()->find() as $profile) {
                $row = ProfileResourceQuery::create()
                    ->filterByProfileId($profile->getId())
                    ->filterByResourceId($resource->getId())
                    ->findOne();

                if (null === $row) {
                    (new ProfileResource())
                        ->setProfileId($profile->getId())
                        ->setResourceId($resource->getId())
                        ->setAccess(0)
                        ->save();
                }
            }
        }
    }

    private function title(string $code, string $locale): string
    {
        $titles = [
            CatalogAssistantResources::PUBLISH => [
                'en_US' => 'Catalog assistant: publish product sheets',
                'fr_FR' => 'Assistant catalogue : mettre en ligne les fiches',
            ],
        ];

        return $titles[$code][$locale] ?? $titles[$code]['en_US'];
    }
}
