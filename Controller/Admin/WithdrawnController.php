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

namespace CatalogAssistant\Controller\Admin;

use CatalogAssistant\Absence\Withdrawals;
use CatalogAssistant\Absence\WithdrawnProducts;
use CatalogAssistant\Admin\Presenter\ModelScreenGuard;
use CatalogAssistant\Admin\ScreenAccess;
use CatalogAssistant\Admin\ScreenRenderer;
use CatalogAssistant\Security\CatalogAssistantResources;
use CatalogAssistant\Supplier\SupplierModelRepository;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;

/**
 * The products of a supplier that were taken offline because a later file no longer holds them. A person puts them
 * online again or deletes them: nothing is deleted on its own, and a deletion is confirmed on a page of its own.
 */
final readonly class WithdrawnController
{
    public function __construct(
        private ScreenAccess $access,
        private ScreenRenderer $screens,
        private ModelScreenGuard $guard,
        private UrlGeneratorInterface $urls,
        private SupplierModelRepository $models,
        private WithdrawnProducts $products,
        private Withdrawals $withdrawals,
    ) {
    }

    #[Route('/admin/catalog-assistant/model/{id}/withdrawn', name: 'catalogassistant.withdrawn', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function show(int $id, Request $request): Response
    {
        if ($denied = $this->access->check(AccessManager::VIEW)) {
            return $denied;
        }

        $model = $this->models->find($id);

        if (null === $model) {
            return $this->notFound();
        }

        $page = $request->query->all()['page'] ?? 1;

        return $this->screens->render('CatalogAssistant/withdrawn/show.html.twig', [
            'model' => $model,
            'page' => $this->products->page($id, \is_string($page) && ctype_digit($page) && \strlen($page) < 7 ? (int) $page : 1),
            'can_publish' => $this->access->canPublish(),
            'can_delete' => $this->access->canDeleteProducts(),
        ]);
    }

    #[Route('/admin/catalog-assistant/model/{id}/withdrawn/restore', name: 'catalogassistant.withdrawn.restore', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function restore(int $id, Request $request): Response
    {
        if ($denied = $this->access->checkPublish()) {
            return $denied;
        }

        if ($refused = $this->refusal($id, $request)) {
            return $refused;
        }

        $ids = $this->selection($request);

        if ([] === $ids) {
            $this->guard->flash($request, 'warning', 'Tick products of the list');

            return $this->back($id);
        }

        $restored = $this->withdrawals->restore($id, $ids);
        $this->access->log(AccessManager::UPDATE, \sprintf('Put %d withdrawn products of the supplier model %d online again', $restored, $id), $id, CatalogAssistantResources::PUBLISH);
        $this->guard->flash($request, 'success', '%count% products are online again', ['%count%' => $restored]);

        return $this->back($id);
    }

    #[Route('/admin/catalog-assistant/model/{id}/withdrawn/delete', name: 'catalogassistant.withdrawn.delete', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function delete(int $id, Request $request): Response
    {
        if ($denied = $this->access->check(AccessManager::VIEW) ?? $this->access->checkDeleteProducts()) {
            return $denied;
        }

        if ($refused = $this->refusal($id, $request)) {
            return $refused;
        }

        $ids = $this->selection($request);

        if ([] === $ids) {
            $this->guard->flash($request, 'warning', 'Tick products of the list');

            return $this->back($id);
        }

        if ('1' !== $request->request->get('confirm')) {
            $deletable = $this->withdrawals->deletable($id, $ids);

            if ([] === $deletable) {
                $this->guard->flash($request, 'warning', 'None of these products can be deleted: they are no longer withdrawn');

                return $this->back($id);
            }

            return $this->screens->render('CatalogAssistant/withdrawn/confirm-delete.html.twig', [
                'model' => $this->models->find($id),
                'product_ids' => $ids,
                'count' => \count($deletable),
                'kept' => \count($ids) - \count($deletable),
            ]);
        }

        ['deleted' => $deleted, 'kept' => $kept] = $this->withdrawals->delete($id, $ids);
        $this->access->log(AccessManager::DELETE, \sprintf('Deleted %d withdrawn products of the supplier model %d', $deleted, $id), $id, AdminResources::PRODUCT);
        $this->guard->flash($request, 'success', '%count% products deleted', ['%count%' => $deleted]);

        if ([] !== $kept) {
            $this->guard->flash($request, 'warning', 'Kept, because they are no longer withdrawn or could not be deleted: %references%', ['%references%' => implode(', ', $kept)]);
        }

        return $this->back($id);
    }

    private function refusal(int $id, Request $request): ?Response
    {
        if (null === $this->models->find($id)) {
            return $this->notFound();
        }

        if (!$this->guard->tokenIsValid($request)) {
            $this->guard->flash($request, 'error', 'The security token is not valid: reload the page and try again');

            return $this->back($id);
        }

        return null;
    }

    /**
     * @return list<int> the products ticked: never more than the page of the list shows
     */
    private function selection(Request $request): array
    {
        $submitted = $request->request->all()['product_ids'] ?? [];

        if (!\is_array($submitted)) {
            return [];
        }

        $ids = [];

        foreach (\array_slice($submitted, 0, WithdrawnProducts::PAGE_SIZE) as $raw) {
            if (\is_string($raw) && 1 === preg_match('/^\d{1,9}$/', $raw) && (int) $raw > 0) {
                $ids[] = (int) $raw;
            }
        }

        return array_values(array_unique($ids));
    }

    private function back(int $id): RedirectResponse
    {
        return new RedirectResponse($this->urls->generate('catalogassistant.withdrawn', ['id' => $id]));
    }

    private function notFound(): Response
    {
        return new Response('Not found', Response::HTTP_NOT_FOUND, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }
}
