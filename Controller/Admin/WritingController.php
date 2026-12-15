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

use CatalogAssistant\Admin\Presenter\ModelScreenGuard;
use CatalogAssistant\Admin\ScreenAccess;
use CatalogAssistant\Admin\ScreenRenderer;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CatalogAssistant\Writing\ShopLanguages;
use CatalogAssistant\Writing\WritingLauncher;
use CatalogAssistant\Writing\WritingRefused;
use CatalogAssistant\Writing\WritingRunRepository;
use CatalogAssistant\Writing\WritingStatus;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Thelia\Core\Security\AccessManager;

/**
 * Writing the texts of the sheets of a supplier model: the languages, what it should cost, the run and where it stands.
 * Showing the page calls no AI and writes nothing; the estimate comes from the data and the prices.
 */
final readonly class WritingController
{
    private const REFRESH_SECONDS = 3;
    private const MAX_REFRESH_ROUNDS = 200;

    public function __construct(
        private ScreenAccess $access,
        private ScreenRenderer $screens,
        private ModelScreenGuard $guard,
        private UrlGeneratorInterface $urls,
        private SupplierModelRepository $models,
        private WritingLauncher $launcher,
        private WritingRunRepository $runs,
        private ShopLanguages $languages,
    ) {
    }

    #[Route('/admin/catalog-assistant/model/{id}/writing', name: 'catalogassistant.writing.show', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function show(int $id, Request $request): Response
    {
        if ($denied = $this->access->check(AccessManager::VIEW)) {
            return $denied;
        }

        $model = $this->models->find($id);

        if (null === $model) {
            return $this->notFound();
        }

        $choosable = $this->choosableLocales();
        $chosen = array_values(array_intersect($choosable, $this->requestedLocales($request->query->all()['locales'] ?? [])));
        $progress = $this->launcher->latestOfModel($id);
        $round = min(self::MAX_REFRESH_ROUNDS, max(0, (int) filter_var($request->query->all()['round'] ?? 0, \FILTER_VALIDATE_INT, \FILTER_NULL_ON_FAILURE)));
        $moving = null !== $progress && \in_array($progress->status, [WritingStatus::Queued, WritingStatus::Running], true);
        $nextRound = $moving && $round < self::MAX_REFRESH_ROUNDS ? $round + 1 : null;

        return $this->screens->render('CatalogAssistant/writing/show.html.twig', [
            'model' => $model,
            'default_locale' => $this->languages->defaultLocale(),
            'choosable_locales' => $choosable,
            'chosen_locales' => $chosen,
            'estimate' => $this->launcher->estimate($id, $chosen),
            'progress' => $progress,
            'can_resume' => null !== $progress && \in_array($progress->status, [WritingStatus::Paused, WritingStatus::Failed], true),
            'refresh_seconds' => self::REFRESH_SECONDS,
            'refresh_round' => $nextRound,
            'refresh_max_rounds' => self::MAX_REFRESH_ROUNDS,
            'refresh_query' => ['locales' => $chosen, 'round' => $nextRound],
            'can_update' => $this->access->can(AccessManager::UPDATE),
        ]);
    }

    #[Route('/admin/catalog-assistant/model/{id}/writing', name: 'catalogassistant.writing.launch', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function launch(int $id, Request $request): Response
    {
        if ($denied = $this->access->check(AccessManager::UPDATE)) {
            return $denied;
        }

        if (null === $this->models->find($id)) {
            return $this->notFound();
        }

        if (!$this->guard->tokenIsValid($request)) {
            $this->guard->flash($request, 'error', 'The security token is not valid: reload the page and try again');

            return $this->backTo($id);
        }

        $locales = $this->requestedLocales($request->request->all()['locales'] ?? []);

        if ('1' !== $request->request->get('confirm')) {
            $this->guard->flash($request, 'error', 'Tick the box to confirm that you accept the estimated cost');

            return $this->backTo($id, $locales);
        }

        try {
            $launch = $this->launcher->launch($id, $locales, $this->access->adminId());
        } catch (WritingRefused $refused) {
            $this->guard->flash($request, 'error', $refused->getMessage());

            return $this->backTo($id, $locales);
        }

        $this->access->log(AccessManager::UPDATE, \sprintf('Started the writing of %d sheets for the supplier model %d', $launch->progress->total, $id), $id);

        if ($launch->started) {
            $this->guard->flash($request, 'success', 'The writing of %count% sheets has started', ['%count%' => $launch->progress->total]);
        } else {
            $this->guard->flash($request, 'warning', 'The writing is waiting for a free worker: resume it if nothing moves');
        }

        return $this->backTo($id, $locales);
    }

    #[Route('/admin/catalog-assistant/writing/{runId}/resume', name: 'catalogassistant.writing.resume', methods: ['POST'], requirements: ['runId' => '\d+'])]
    public function resume(int $runId, Request $request): Response
    {
        if ($denied = $this->access->check(AccessManager::UPDATE)) {
            return $denied;
        }

        $run = $this->runs->find($runId);

        if (null === $run) {
            return $this->notFound();
        }

        $modelId = $run->getSupplierModelId();

        if (!$this->guard->tokenIsValid($request)) {
            $this->guard->flash($request, 'error', 'The security token is not valid: reload the page and try again');

            return $this->backTo($modelId);
        }

        try {
            $started = $this->launcher->resume($runId);
        } catch (WritingRefused $refused) {
            $this->guard->flash($request, 'error', $refused->getMessage());

            return $this->backTo($modelId);
        }

        $this->access->log(AccessManager::UPDATE, \sprintf('Resumed the writing run %d', $runId), $modelId);
        $this->guard->flash($request, $started ? 'success' : 'warning', $started ? 'The writing has started again' : 'The writing is waiting for a free worker: resume it if nothing moves');

        return $this->backTo($modelId);
    }

    /**
     * @return list<string> active languages of the shop other than its default one
     */
    private function choosableLocales(): array
    {
        return array_values(array_diff($this->languages->activeLocales(), [$this->languages->defaultLocale()]));
    }

    /**
     * @return list<string>
     */
    private function requestedLocales(mixed $submitted): array
    {
        if (!\is_array($submitted)) {
            return [];
        }

        return array_values(array_unique(array_filter($submitted, static fn (mixed $locale): bool => \is_string($locale) && 1 === preg_match('/^[a-z]{2,3}_[A-Z]{2}$/', $locale))));
    }

    /**
     * @param list<string> $locales
     */
    private function backTo(int $modelId, array $locales = []): RedirectResponse
    {
        return new RedirectResponse($this->urls->generate('catalogassistant.writing.show', ['id' => $modelId] + ([] === $locales ? [] : ['locales' => $locales])));
    }

    private function notFound(): Response
    {
        return new Response('Not found', Response::HTTP_NOT_FOUND, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }
}
