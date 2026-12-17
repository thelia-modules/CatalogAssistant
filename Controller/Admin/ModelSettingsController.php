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

use CatalogAssistant\Admin\Presenter\DepositFeedback;
use CatalogAssistant\Admin\Presenter\ModelSettingsPresenter;
use CatalogAssistant\Admin\Presenter\TooManyExclusions;
use CatalogAssistant\Admin\ScreenAccess;
use CatalogAssistant\Admin\ScreenRenderer;
use CatalogAssistant\Supplier\InvalidSupplierModel;
use CatalogAssistant\Supplier\ModelInUse;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Supplier\SupplierModelRepository;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Thelia\Core\Security\AccessManager;

/**
 * The settings of a supplier model a merchant may change by hand: the categories kept out of the analysis, how the texts
 * are written, the writing guide and its examples. Showing the page calls no AI and writes nothing; saving is a POST
 * with the token of the session, refused while work runs for the model.
 */
final readonly class ModelSettingsController
{
    public function __construct(
        private ScreenAccess $access,
        private ScreenRenderer $screens,
        private DepositFeedback $feedback,
        private ModelSettingsPresenter $presenter,
        private SupplierModelRepository $models,
    ) {
    }

    #[Route('/admin/catalog-assistant/model/{id}/settings', name: 'catalogassistant.model.settings', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function show(int $id): Response
    {
        if ($denied = $this->access->check(AccessManager::VIEW)) {
            return $denied;
        }

        $model = $this->models->find($id);

        if (!$model instanceof SupplierModelDefinition) {
            return $this->feedback->notFound();
        }

        return $this->screens->render('CatalogAssistant/models/settings.html.twig', $this->presenter->show($model) + ['can_update' => $this->access->can(AccessManager::UPDATE)]);
    }

    #[Route('/admin/catalog-assistant/model/{id}/settings', name: 'catalogassistant.model.settings.save', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function save(int $id, Request $request): Response
    {
        if ($denied = $this->access->check(AccessManager::UPDATE)) {
            return $denied;
        }

        if (!$this->feedback->tokenIsValid($request)) {
            return $this->feedback->back($request, 'catalogassistant.model.settings', ['id' => $id], 'The security token is not valid: reload the page and try again');
        }

        if (!$this->models->find($id) instanceof SupplierModelDefinition) {
            return $this->feedback->notFound();
        }

        try {
            $kept = $this->models->changeWhenIdle($id, fn (SupplierModelDefinition $current): SupplierModelDefinition => $current->withChanges($this->presenter->changes($request->request->all(), $current)));
        } catch (ModelInUse $inUse) {
            return $this->feedback->back($request, 'catalogassistant.model.settings', ['id' => $id], $inUse->getMessage());
        } catch (TooManyExclusions $tooMany) {
            return $this->feedback->back($request, 'catalogassistant.model.settings', ['id' => $id], TooManyExclusions::TEMPLATE, $tooMany->parameters);
        } catch (InvalidSupplierModel $refused) {
            return $this->feedback->back($request, 'catalogassistant.model.settings', ['id' => $id], 'The settings cannot be saved: %reason%', ['%reason%' => $this->feedback->reason($refused->getMessage())]);
        }

        if (!$kept instanceof SupplierModelDefinition) {
            return $this->feedback->notFound();
        }

        $this->access->log(AccessManager::UPDATE, \sprintf('Catalog assistant: settings of the supplier model "%s" changed', $kept->name), $id);

        return $this->feedback->back($request, 'catalogassistant.model.settings', ['id' => $id], 'The settings of the supplier model are saved', [], 'success');
    }
}
