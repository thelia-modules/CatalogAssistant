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

use CatalogAssistant\Admin\CostFormatter;
use CatalogAssistant\Admin\Presenter\ModelScreenGuard;
use CatalogAssistant\Admin\ScreenAccess;
use CatalogAssistant\Admin\ScreenRenderer;
use CatalogAssistant\Ai\MonthlyCeiling;
use CatalogAssistant\CatalogAssistant;
use CatalogAssistant\Deposit\DepositRetention;
use CatalogAssistant\Supplier\ModelInUse;
use CatalogAssistant\Supplier\SupplierModelOverview;
use CatalogAssistant\Supplier\SupplierModelRepository;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Thelia\Core\Security\AccessManager;

final readonly class IndexController
{
    private const MAXIMUM_RETENTION_DAYS = 3650;

    public function __construct(
        private ScreenAccess $access,
        private ScreenRenderer $screens,
        private ModelScreenGuard $guard,
        private SupplierModelOverview $overview,
        private SupplierModelRepository $models,
        private DepositRetention $retention,
        private MonthlyCeiling $ceiling,
        private CostFormatter $costs,
        private UrlGeneratorInterface $urls,
    ) {
    }

    #[Route('/admin/catalog-assistant', name: 'catalogassistant.index', methods: ['GET'])]
    public function index(): Response
    {
        if ($denied = $this->access->check(AccessManager::VIEW)) {
            return $denied;
        }

        return $this->screens->render('CatalogAssistant/index.html.twig', [
            'models' => $this->overview->all(),
            'can_create' => $this->access->can(AccessManager::CREATE),
            'can_update' => $this->access->can(AccessManager::UPDATE),
            'can_publish' => $this->access->canPublish(),
            'retention_days' => $this->retention->days(),
            'maximum_retention_days' => self::MAXIMUM_RETENTION_DAYS,
            'monthly_ceiling' => $this->ceiling->amount(),
            'spent_this_month' => $this->ceiling->spentThisMonth(),
        ]);
    }

    #[Route('/admin/catalog-assistant/settings/retention', name: 'catalogassistant.settings.retention', methods: ['POST'])]
    public function retention(Request $request): Response
    {
        if ($denied = $this->access->check(AccessManager::UPDATE)) {
            return $denied;
        }

        if (!$this->guard->tokenIsValid($request)) {
            $this->guard->flash($request, 'error', 'The security token is not valid: reload the page and try again');

            return $this->back();
        }

        $value = trim((string) $request->request->get('days', ''));

        if (1 !== preg_match('/^\d{1,4}$/', $value) || (int) $value > self::MAXIMUM_RETENTION_DAYS) {
            $this->guard->flash($request, 'error', 'Give a whole number of days between 0 and %maximum%', ['%maximum%' => self::MAXIMUM_RETENTION_DAYS]);

            return $this->back();
        }

        CatalogAssistant::setConfigValue(DepositRetention::SETTING, (string) (int) $value);
        $this->access->log(AccessManager::UPDATE, \sprintf('Set the retention of the deposited files to %d days', (int) $value));
        $this->guard->flash($request, 'success', 'The deposited files are kept %days% days (0 keeps them until somebody removes them)', ['%days%' => (int) $value]);

        return $this->back();
    }

    #[Route('/admin/catalog-assistant/settings/ceiling', name: 'catalogassistant.settings.ceiling', methods: ['POST'])]
    public function ceiling(Request $request): Response
    {
        if ($denied = $this->access->check(AccessManager::UPDATE)) {
            return $denied;
        }

        if (!$this->guard->tokenIsValid($request)) {
            $this->guard->flash($request, 'error', 'The security token is not valid: reload the page and try again');

            return $this->back();
        }

        $amount = MonthlyCeiling::amountOf((string) $request->request->get('amount', ''));

        if (null === $amount) {
            $this->guard->flash($request, 'error', 'Give an amount of zero or more, for example 2 or 2.50');

            return $this->back();
        }

        CatalogAssistant::setConfigValue(MonthlyCeiling::SETTING, $amount);
        $this->access->log(AccessManager::UPDATE, \sprintf('Set the monthly AI spending ceiling to %s', $amount));

        if ('0' === $amount) {
            $this->guard->flash($request, 'success', 'The assistant has no monthly AI spending ceiling of its own');
        } else {
            $this->guard->flash($request, 'success', 'The assistant spends at most %amount% on AI each month', ['%amount%' => $this->costs->format($amount)]);
        }

        return $this->back();
    }

    #[Route('/admin/catalog-assistant/model/{id}/delete', name: 'catalogassistant.model.delete', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function delete(int $id, Request $request): Response
    {
        if ($denied = $this->access->check(AccessManager::UPDATE)) {
            return $denied;
        }

        if (!$this->guard->tokenIsValid($request)) {
            $this->guard->flash($request, 'error', 'The security token is not valid: reload the page and try again');

            return $this->back();
        }

        $model = $this->models->find($id);

        if (null === $model) {
            return new Response('Not found', Response::HTTP_NOT_FOUND, ['Content-Type' => 'text/plain; charset=UTF-8']);
        }

        try {
            $this->models->delete($id);
        } catch (ModelInUse $inUse) {
            $this->guard->flash($request, 'error', $inUse->getMessage());

            return $this->back();
        }

        $this->access->log(AccessManager::UPDATE, \sprintf('Deleted the supplier model "%s"', $model->name), $id);
        $this->guard->flash($request, 'success', 'The supplier model "%name%" was deleted', ['%name%' => $model->name]);

        return $this->back();
    }

    private function back(): RedirectResponse
    {
        return new RedirectResponse($this->urls->generate('catalogassistant.index'));
    }
}
