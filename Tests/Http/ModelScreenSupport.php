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

namespace CatalogAssistant\Tests\Http;

use CatalogAssistant\CatalogAssistant;
use CatalogAssistant\Security\CatalogAssistantResources;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Thelia\Core\Security\AccessManager;
use Thelia\Model\Admin;
use Thelia\Model\Module;
use Thelia\Model\ModuleQuery;
use Thelia\Model\ProfileModule;
use Thelia\Test\FixtureFactory;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * Administrators of every shade of right, and requests with the token a browser would send.
 */
trait ModelScreenSupport
{
    private AdminSessionInjector $injector;
    private FixtureFactory $factory;
    private ?string $token = null;
    private string|false $heavyQueueBefore = false;

    /**
     * The heavy queue of the tests runs a message at once, in the request: a writing would call the AI. A queue in
     * memory keeps the messages instead. To call before the kernel boots.
     */
    private function queueInMemory(): void
    {
        $this->heavyQueueBefore = getenv('MESSENGER_HEAVY_TRANSPORT_DSN');
        putenv('MESSENGER_HEAVY_TRANSPORT_DSN=in-memory://');
        $_ENV['MESSENGER_HEAVY_TRANSPORT_DSN'] = $_SERVER['MESSENGER_HEAVY_TRANSPORT_DSN'] = 'in-memory://';
    }

    private function startScreens(): void
    {
        $this->injector = new AdminSessionInjector();
        $this->getService('event_dispatcher')->addSubscriber($this->injector);
        $this->factory = new FixtureFactory($this->getPropelConnection());
    }

    private function stopScreens(): void
    {
        $this->injector->clear();

        if (false === $this->heavyQueueBefore) {
            putenv('MESSENGER_HEAVY_TRANSPORT_DSN');
            unset($_ENV['MESSENGER_HEAVY_TRANSPORT_DSN'], $_SERVER['MESSENGER_HEAVY_TRANSPORT_DSN']);
        } else {
            putenv('MESSENGER_HEAVY_TRANSPORT_DSN='.$this->heavyQueueBefore);
            $_ENV['MESSENGER_HEAVY_TRANSPORT_DSN'] = $_SERVER['MESSENGER_HEAVY_TRANSPORT_DSN'] = $this->heavyQueueBefore;
        }
    }

    /**
     * @param list<string>      $moduleAccesses  rights of the module (AccessManager::VIEW, CREATE, UPDATE, DELETE)
     * @param list<string>|null $publishAccesses rights on the publish resource, none when null
     */
    private function adminWith(array $moduleAccesses, ?array $publishAccesses = null): Admin
    {
        $profile = $this->factory->profile();

        if ([] !== $moduleAccesses) {
            $module = ModuleQuery::create()->findOneByCode(CatalogAssistant::getModuleCode());
            \assert($module instanceof Module);
            $manager = new AccessManager(0);
            $manager->build($moduleAccesses);

            (new ProfileModule())->setProfileId($profile->getId())->setModuleId($module->getId())->setAccess($manager->getAccessValue())->save($this->getPropelConnection());
        }

        if (null !== $publishAccesses) {
            $this->factory->profileResource($profile, CatalogAssistantResources::PUBLISH, $publishAccesses);
        }

        return $this->factory->admin(['profile' => $profile]);
    }

    private function publisher(): Admin
    {
        return $this->adminWith([AccessManager::VIEW, AccessManager::CREATE, AccessManager::UPDATE], [AccessManager::VIEW, AccessManager::UPDATE]);
    }

    private function loginAs(Admin $admin): void
    {
        $admin->eraseCredentials();
        $this->injector->setAdmin($admin);
        $this->token = null;
    }

    /**
     * The token of the session of the administrator who is logged in, read where the scripts of the pages read it.
     */
    private function token(): string
    {
        if (null === $this->token) {
            $meta = $this->get('/admin/catalog-assistant')->filter('meta[name="bo-token"]');
            $this->token = 0 === $meta->count() ? 'no-token-for-a-page-that-is-forbidden' : (string) $meta->attr('content');
        }

        return $this->token;
    }

    private function get(string $uri): Crawler
    {
        return $this->send('GET', $uri);
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function post(string $uri, array $parameters = [], bool $withToken = true): Crawler
    {
        $token = $withToken ? ['_token' => $this->token()] : [];

        return $this->send('POST', $uri, $parameters + $token);
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function send(string $method, string $uri, array $parameters = []): Crawler
    {
        $requestStack = $this->getService(RequestStack::class);

        while (($request = $requestStack->getCurrentRequest()) instanceof Request && !$request->hasSession()) {
            $requestStack->pop();
        }

        // The browser kit leaves the raw body empty: give it, as a browser does
        $raw = 'POST' === $method ? http_build_query($parameters) : null;

        return $this->client->request($method, $uri, $parameters, [], null === $raw ? [] : ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], $raw);
    }

    /**
     * Follows the redirection a write answers with, and returns the messages the next page shows, each prefixed with its
     * type ("success: …").
     *
     * @return list<string>
     */
    private function flashes(): array
    {
        $page = $this->client->followRedirect();

        return array_values($page->filter('[data-testid^="bo-flash-"]')->each(static fn (Crawler $node): string => substr((string) $node->attr('data-testid'), \strlen('bo-flash-')).': '.trim(preg_replace('/\s+/', ' ', $node->text()) ?? '')));
    }
}
