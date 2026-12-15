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
use CatalogAssistant\Schedule\PurgeScheduleDefault;
use CatalogAssistant\Security\AdminResourceSeeder;
use CatalogAssistant\Security\CatalogAssistantAdminResourcesCompiler;
use CatalogAssistant\Security\CatalogAssistantResources;
use Thelia\Model\LangQuery;
use Thelia\Model\ProfileResourceQuery;
use Thelia\Model\ResourceQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\IntegrationTestCase;

final class AdminResourceSeedTest extends IntegrationTestCase
{
    public function testTheActivationSeedsTheResourceWithTheTitleOfEveryActiveLanguageAndOneClosedRowPerProfile(): void
    {
        $this->forgetTheResource();
        $factory = new FixtureFactory($this->getPropelConnection());
        $first = $factory->profile();
        $second = $factory->profile();

        (new CatalogAssistant())->postActivation();

        $resource = ResourceQuery::create()->findOneByCode('admin.catalogassistant.publish');
        self::assertNotNull($resource);
        self::assertSame('Catalog assistant: publish product sheets', $resource->setLocale('en_US')->getTitle());
        self::assertSame('Assistant catalogue : mettre en ligne les fiches', $resource->setLocale('fr_FR')->getTitle());

        foreach (LangQuery::create()->find() as $lang) {
            self::assertNotSame('', (string) $resource->setLocale($lang->getLocale())->getTitle(), 'a title for '.$lang->getLocale());
        }

        foreach ([$first, $second] as $profile) {
            $row = ProfileResourceQuery::create()->filterByProfileId($profile->getId())->filterByResourceId($resource->getId())->findOne();
            self::assertNotNull($row, 'a row for the profile '.$profile->getId());
            self::assertSame(0, (int) $row->getAccess());
        }

        self::assertSame(
            ProfileResourceQuery::create()->filterByResourceId($resource->getId())->count(),
            \Thelia\Model\ProfileQuery::create()->count(),
            'one row per profile',
        );
    }

    public function testSeedingTwiceDuplicatesNothingAndKeepsWhatAnAdministratorGranted(): void
    {
        $this->forgetTheResource();
        $profile = (new FixtureFactory($this->getPropelConnection()))->profile();
        (new CatalogAssistant())->postActivation();
        $resource = ResourceQuery::create()->findOneByCode('admin.catalogassistant.publish');
        ProfileResourceQuery::create()->filterByProfileId($profile->getId())->filterByResourceId($resource->getId())->update(['Access' => 7]);

        (new CatalogAssistant())->postActivation();
        (new CatalogAssistant())->update('1.0.0', '1.0.0');

        self::assertSame(1, ResourceQuery::create()->filterByCode('admin.catalogassistant.publish')->count());
        self::assertSame(
            ProfileResourceQuery::create()->filterByResourceId($resource->getId())->count(),
            \Thelia\Model\ProfileQuery::create()->count(),
        );
        $row = ProfileResourceQuery::create()->filterByProfileId($profile->getId())->filterByResourceId($resource->getId())->findOne();
        self::assertSame(7, (int) $row->getAccess());
    }

    public function testTheUpdateSeedsTheResourceOfASiteThatWasActiveBeforeItExisted(): void
    {
        $this->forgetTheResource();
        $profile = (new FixtureFactory($this->getPropelConnection()))->profile();

        (new CatalogAssistant())->update('0.9.0', '1.0.0');

        $resource = ResourceQuery::create()->findOneByCode('admin.catalogassistant.publish');
        self::assertNotNull($resource);
        $row = ProfileResourceQuery::create()->filterByProfileId($profile->getId())->filterByResourceId($resource->getId())->findOne();
        self::assertNotNull($row);
        self::assertSame(0, (int) $row->getAccess());
    }

    public function testAProfileCreatedAfterTheSeedGetsItsRowOnTheNextSeed(): void
    {
        $this->forgetTheResource();
        (new AdminResourceSeeder())->seed();
        $late = (new FixtureFactory($this->getPropelConnection()))->profile();
        $resource = ResourceQuery::create()->findOneByCode('admin.catalogassistant.publish');
        self::assertNull(ProfileResourceQuery::create()->filterByProfileId($late->getId())->filterByResourceId($resource->getId())->findOne());

        (new AdminResourceSeeder())->seed();

        self::assertNotNull(ProfileResourceQuery::create()->filterByProfileId($late->getId())->filterByResourceId($resource->getId())->findOne());
    }

    public function testTheModuleDeclaresTheResourceToTheContainer(): void
    {
        $compilers = CatalogAssistant::getCompilers();

        self::assertCount(2, $compilers);
        self::assertInstanceOf(CatalogAssistantAdminResourcesCompiler::class, $compilers[0]);
        self::assertInstanceOf(PurgeScheduleDefault::class, $compilers[1]);
        self::assertSame('CatalogAssistant', $compilers[0]->getModuleCode());
        self::assertSame(['PUBLISH' => CatalogAssistantResources::PUBLISH], $compilers[0]->getResources());
        self::assertSame('admin.catalogassistant.publish', CatalogAssistantResources::PUBLISH);
    }

    private function forgetTheResource(): void
    {
        ResourceQuery::create()->filterByCode(CatalogAssistantResources::PUBLISH)->delete();
        \Thelia\Model\Map\ResourceTableMap::clearInstancePool();
        \Thelia\Model\Map\ProfileResourceTableMap::clearInstancePool();
    }
}
