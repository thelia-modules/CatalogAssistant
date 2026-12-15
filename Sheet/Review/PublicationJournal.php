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

namespace CatalogAssistant\Sheet\Review;

use CatalogAssistant\Security\CatalogAssistantResources;
use Symfony\Component\HttpFoundation\RequestStack;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\SecurityContext;
use Thelia\Model\AdminLog;

/**
 * One line of the administration log for each time sheets are put online: how many, and for which supplier model.
 * Nothing is written outside a request (a command, a worker): there is no administrator to name.
 */
final readonly class PublicationJournal
{
    public function __construct(
        private RequestStack $requestStack,
        private SecurityContext $securityContext,
    ) {
    }

    public function record(int $supplierModelId, string $modelName, PublishResult $result): void
    {
        $request = $this->requestStack->getMainRequest();

        if (null === $request) {
            return;
        }

        AdminLog::append(
            CatalogAssistantResources::PUBLISH,
            AccessManager::UPDATE,
            \sprintf('Put %d sheets online (%d already visible) for the supplier model "%s"', $result->published + $result->alreadyOnline, $result->alreadyOnline, $modelName),
            $request,
            $this->securityContext->getAdminUser(),
            false,
            $supplierModelId,
        );
    }
}
