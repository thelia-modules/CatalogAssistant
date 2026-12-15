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

use CatalogAssistant\Admin\ScreenAccess;
use CatalogAssistant\CatalogAssistant;
use CatalogAssistant\Security\AdminResourceSeeder;
use CatalogAssistant\Security\CatalogAssistantResources;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Thelia\Core\HttpFoundation\Request;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\SecurityContext;
use Thelia\Model\Admin;
use Thelia\Model\AdminLogQuery;
use Thelia\Model\ModuleQuery;
use Thelia\Model\ProfileModule;
use Thelia\Test\FixtureFactory;
use Thelia\Test\IntegrationTestCase;

final class ScreenAccessTest extends IntegrationTestCase
{
    private FixtureFactory $factory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->factory = new FixtureFactory($this->getPropelConnection());
        (new AdminResourceSeeder())->seed();
    }

    public function testAnAdminWithTheFullAccessOfTheModuleButNotTheResourceCannotPublish(): void
    {
        $admin = $this->moduleAdmin([AccessManager::VIEW, AccessManager::CREATE, AccessManager::UPDATE, AccessManager::DELETE]);
        $access = $this->accessOf($admin);

        self::assertTrue($access->can(AccessManager::VIEW));
        self::assertTrue($access->can(AccessManager::UPDATE));
        self::assertFalse($access->canPublish());

        $refusal = $access->checkPublish();
        self::assertInstanceOf(Response::class, $refusal);
        self::assertSame(403, $refusal->getStatusCode());
    }

    public function testAnAdminWhoHoldsNothingAtAllCannotPublishEither(): void
    {
        $access = $this->accessOf($this->factory->restrictedAdmin([]));

        self::assertFalse($access->canPublish());
        self::assertFalse($access->can(AccessManager::VIEW));
        self::assertSame(403, $access->checkPublish()?->getStatusCode());
        self::assertSame(403, $access->check(AccessManager::VIEW)?->getStatusCode());
    }

    public function testTheResourceOnUpdateGrantsPublishingAndOnViewAloneItDoesNot(): void
    {
        $update = $this->accessOf($this->factory->restrictedAdmin([CatalogAssistantResources::PUBLISH => [AccessManager::VIEW, AccessManager::UPDATE]]));
        self::assertTrue($update->canPublish());
        self::assertNull($update->checkPublish());
        self::assertFalse($update->can(AccessManager::VIEW), 'the resource grants nothing on the module');

        $view = $this->accessOf($this->factory->restrictedAdmin([CatalogAssistantResources::PUBLISH => [AccessManager::VIEW]]));
        self::assertFalse($view->canPublish());
        self::assertSame(403, $view->checkPublish()?->getStatusCode());
    }

    public function testTheSuperAdministratorMayEverything(): void
    {
        $access = $this->accessOf($this->factory->admin());

        self::assertTrue($access->canPublish());
        self::assertTrue($access->can(AccessManager::CREATE));
        self::assertNull($access->checkPublish());
    }

    public function testADeniedPublishAccessIsLoggedUnderTheResourceAndAGrantedOneIsNot(): void
    {
        $before = AdminLogQuery::create()->count();
        $granted = $this->accessOf($this->factory->restrictedAdmin([CatalogAssistantResources::PUBLISH => [AccessManager::UPDATE]]));
        $granted->checkPublish();
        self::assertSame($before, AdminLogQuery::create()->count());

        $this->accessOf($this->factory->restrictedAdmin([]))->checkPublish();

        self::assertSame($before + 1, AdminLogQuery::create()->count());
        $log = AdminLogQuery::create()->orderById(\Propel\Runtime\ActiveQuery\Criteria::DESC)->findOne();
        self::assertSame(CatalogAssistantResources::PUBLISH, $log->getResource());
        self::assertSame(AccessManager::UPDATE, $log->getAction());
    }

    public function testWithoutAnAdminAGetIsSentToTheLoginAndAWriteIsLeftWithoutTarget(): void
    {
        $stack = new RequestStack();
        $stack->push($this->request('GET', '/admin/catalog-assistant?x=1'));
        $access = new ScreenAccess(new SecurityContext($stack), $stack, $this->urls());

        $redirect = $access->check(AccessManager::VIEW);
        self::assertSame(302, $redirect?->getStatusCode());
        self::assertStringContainsString('_target_path='.rawurlencode('/admin/catalog-assistant?x=1'), (string) $redirect->headers->get('Location'));

        $stack = new RequestStack();
        $stack->push($this->request('POST', '/admin/catalog-assistant'));
        $access = new ScreenAccess(new SecurityContext($stack), $stack, $this->urls());
        self::assertStringNotContainsString('_target_path', (string) $access->checkPublish()?->headers->get('Location'));
    }

    private function accessOf(Admin $admin): ScreenAccess
    {
        $request = $this->request('POST', '/admin/catalog-assistant');
        $request->getSession()->setAdminUser($admin);
        $stack = new RequestStack();
        $stack->push($request);

        return new ScreenAccess(new SecurityContext($stack), $stack, $this->urls());
    }

    private function request(string $method, string $uri): Request
    {
        $request = Request::create($uri, $method);
        $request->setSession(new Session(new MockArraySessionStorage()));

        return $request;
    }

    private function urls(): UrlGeneratorInterface
    {
        return static::getContainer()->get(UrlGeneratorInterface::class);
    }

    private function moduleAdmin(array $accesses): Admin
    {
        $profile = $this->factory->profile();
        $manager = new AccessManager(0);
        $manager->build($accesses);

        (new ProfileModule())
            ->setProfileId($profile->getId())
            ->setModuleId(ModuleQuery::create()->findOneByCode(CatalogAssistant::getModuleCode())->getId())
            ->setAccess($manager->getAccessValue())
            ->save($this->getPropelConnection());

        return $this->factory->admin(['profile' => $profile]);
    }
}
