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

namespace CatalogAssistant\Admin;

use CatalogAssistant\CatalogAssistant;
use CatalogAssistant\Security\CatalogAssistantResources;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Core\Security\SecurityContext;
use Thelia\Model\Admin;
use Thelia\Model\AdminLog;

/**
 * The access of the screens is the one the profiles grant per module: VIEW to read, CREATE to drop files, analyse,
 * simulate and prepare the feature reference, UPDATE to import. Validating, correcting and putting sheets online is a
 * right of its own, the resource of the module, checked on UPDATE.
 */
final readonly class ScreenAccess
{
    private const ADMIN_ROLE = 'ADMIN';

    public function __construct(
        private SecurityContext $securityContext,
        private RequestStack $requestStack,
        private UrlGeneratorInterface $urls,
    ) {
    }

    public function can(string $access): bool
    {
        return $this->securityContext->isGranted([self::ADMIN_ROLE], [], [CatalogAssistant::getModuleCode()], [$access]);
    }

    public function canPublish(): bool
    {
        return $this->securityContext->isGranted([self::ADMIN_ROLE], [CatalogAssistantResources::PUBLISH], [], [AccessManager::UPDATE]);
    }

    /**
     * Deleting a withdrawn product is deleting a product of the shop: the right is the one of the catalog.
     */
    public function canDeleteProducts(): bool
    {
        return $this->securityContext->isGranted([self::ADMIN_ROLE], [AdminResources::PRODUCT], [], [AccessManager::DELETE]);
    }

    public function check(string $access): ?Response
    {
        if ($this->can($access)) {
            return null;
        }

        return $this->refusal(AdminResources::MODULE, $access, \sprintf('User is not granted for the module %s with the access %s', CatalogAssistant::getModuleCode(), $access));
    }

    public function checkPublish(): ?Response
    {
        if ($this->canPublish()) {
            return null;
        }

        return $this->refusal(CatalogAssistantResources::PUBLISH, AccessManager::UPDATE, \sprintf('User is not granted for the resource %s with the access %s', CatalogAssistantResources::PUBLISH, AccessManager::UPDATE));
    }

    public function checkDeleteProducts(): ?Response
    {
        if ($this->canDeleteProducts()) {
            return null;
        }

        return $this->refusal(AdminResources::PRODUCT, AccessManager::DELETE, \sprintf('User is not granted for the resource %s with the access %s', AdminResources::PRODUCT, AccessManager::DELETE));
    }

    public function adminId(): ?int
    {
        $admin = $this->securityContext->getAdminUser();

        return $admin instanceof Admin ? $admin->getId() : null;
    }

    /**
     * The request content is never kept: an upload carries the files, and the headers carry the session cookie.
     */
    public function log(string $access, string $message, ?int $resourceId = null, string $resource = AdminResources::MODULE): void
    {
        $request = $this->requestStack->getMainRequest();

        if (null === $request) {
            return;
        }

        AdminLog::append($resource, $access, $message, $request, $this->securityContext->getAdminUser(), false, $resourceId);
    }

    private function refusal(string $resource, string $access, string $message): Response
    {
        if (!$this->securityContext->hasAdminUser()) {
            $request = $this->requestStack->getMainRequest();
            $target = null !== $request && 'GET' === $request->getMethod() ? $request->getRequestUri() : '';
            $login = $this->urls->generate('admin.login');

            return new RedirectResponse('' === $target ? $login : $login.'?_target_path='.rawurlencode($target));
        }

        $this->log($access, $message, null, $resource);

        return new Response('Forbidden', Response::HTTP_FORBIDDEN, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }
}
