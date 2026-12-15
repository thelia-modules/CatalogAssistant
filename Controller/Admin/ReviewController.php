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
use CatalogAssistant\Admin\Presenter\ReviewChoices;
use CatalogAssistant\Admin\ScreenAccess;
use CatalogAssistant\Admin\ScreenRenderer;
use CatalogAssistant\Security\CatalogAssistantResources;
use CatalogAssistant\Sheet\Review\SeveralValuesException;
use CatalogAssistant\Sheet\Review\SheetCorrection;
use CatalogAssistant\Sheet\Review\SheetReviewActions;
use CatalogAssistant\Sheet\Review\SheetReviewFilter;
use CatalogAssistant\Sheet\Review\SheetReviewQuery;
use CatalogAssistant\Sheet\SheetStatus;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CatalogAssistant\Writing\ShopLanguages;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Thelia\Core\Security\AccessManager;

/**
 * Reviewing the sheets a supplier file produced, by product template, and putting them online. Showing the page
 * writes nothing; every action needs the right to publish, checked before the token and before anything is read.
 */
final readonly class ReviewController
{
    private const PAGE_SIZE = SheetReviewQuery::PAGE_SIZE;
    private const MAXIMUM_PAGE = 100000;
    private const MAXIMUM_SELECTION = 5000;
    private const FIELDS = ['category', 'brand', 'template', 'feature'];

    public function __construct(
        private ScreenAccess $access,
        private ScreenRenderer $screens,
        private ModelScreenGuard $guard,
        private UrlGeneratorInterface $urls,
        private SupplierModelRepository $models,
        private SheetReviewQuery $query,
        private SheetReviewActions $actions,
        private SheetCorrection $corrections,
        private ReviewChoices $choices,
        private ShopLanguages $languages,
    ) {
    }

    #[Route('/admin/catalog-assistant/model/{id}/review', name: 'catalogassistant.review', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function show(int $id, Request $request): Response
    {
        if ($denied = $this->access->check(AccessManager::VIEW)) {
            return $denied;
        }

        $model = $this->models->find($id);

        if (null === $model) {
            return $this->notFound();
        }

        $locale = $this->languages->defaultLocale();
        $tabs = $this->query->templates($id, $locale);
        $requested = $this->integer($request->query, 'template');
        $current = null;

        foreach ($tabs as $tab) {
            if ($tab->templateId === $requested) {
                $current = $tab;
            }
        }

        $current ??= $tabs[0] ?? null;
        $status = $this->status($request->query);
        $page = null === $current ? null : $this->query->page(new SheetReviewFilter($id, $current->templateId, $status, $locale), $this->pageNumber($request->query), self::PAGE_SIZE);
        $canPublish = $this->access->canPublish();

        return $this->screens->render('CatalogAssistant/review/show.html.twig', [
            'model' => $model,
            'tabs' => $tabs,
            'current' => $current,
            'status' => $status?->value,
            'statuses' => [SheetStatus::Imported, SheetStatus::ToReview, SheetStatus::Validated],
            'page' => $page,
            'locale' => $locale,
            'can_publish' => $canPublish,
            'brands' => $canPublish ? $this->choices->brands($locale) : [],
            'templates' => $canPublish ? $this->choices->templates($locale) : [],
            'categories' => $canPublish ? $this->choices->categories($locale) : [],
            'maximum_categories' => ReviewChoices::MAXIMUM_CATEGORIES,
        ]);
    }

    #[Route('/admin/catalog-assistant/model/{id}/review/validate', name: 'catalogassistant.review.validate', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function validate(int $id, Request $request): Response
    {
        if ($refused = $this->refusal($id, $request)) {
            return $refused;
        }

        $ids = $this->identifiers($request->request->all()['product_ids'] ?? []);

        if ([] === $ids) {
            $this->guard->flash($request, 'warning', 'Tick the sheets to validate');

            return $this->back($id, $request);
        }

        $validated = $this->actions->validate($id, $ids);
        $this->access->log(AccessManager::UPDATE, \sprintf('Validated %d sheets of the supplier model %d', $validated, $id), $id, CatalogAssistantResources::PUBLISH);
        $this->guard->flash($request, 'success', '%count% sheets validated', ['%count%' => $validated]);

        return $this->back($id, $request);
    }

    #[Route('/admin/catalog-assistant/model/{id}/review/validate-all', name: 'catalogassistant.review.validate_all', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function validateAll(int $id, Request $request): Response
    {
        if ($refused = $this->refusal($id, $request)) {
            return $refused;
        }

        $template = $this->integer($request->request, 'template');

        if (null === $template || $template < 0) {
            $this->guard->flash($request, 'error', 'Choose the tab to validate');

            return $this->back($id, $request);
        }

        $validated = $this->actions->validateAll(new SheetReviewFilter($id, $template, $this->status($request->request), $this->languages->defaultLocale()));
        $this->access->log(AccessManager::UPDATE, \sprintf('Validated %d sheets of the supplier model %d at once', $validated, $id), $id, CatalogAssistantResources::PUBLISH);
        $this->guard->flash($request, 'success', '%count% sheets validated. The sheets to review stay to review until you tick them.', ['%count%' => $validated]);

        return $this->back($id, $request);
    }

    #[Route('/admin/catalog-assistant/model/{id}/review/{productId}/correct', name: 'catalogassistant.review.correct', methods: ['POST'], requirements: ['id' => '\d+', 'productId' => '\d+'])]
    public function correct(int $id, int $productId, Request $request): Response
    {
        if ($refused = $this->refusal($id, $request)) {
            return $refused;
        }

        if (!$this->choices->isSheetOfModel($productId, $id)) {
            return $this->notFound();
        }

        $field = (string) $this->scalar($request->request, 'field');
        $value = trim((string) $this->scalar($request->request, 'value'));

        if (!\in_array($field, self::FIELDS, true)) {
            $this->guard->flash($request, 'error', 'This correction is not known');

            return $this->back($id, $request);
        }

        if ('template' === $field) {
            return $this->correctTemplate($id, $productId, $value, $request);
        }

        try {
            $message = $this->apply($id, $productId, $field, $value, $request);
        } catch (SeveralValuesException) {
            $this->guard->flash($request, 'error', 'This feature holds several values: correct it in the product sheet');

            return $this->back($id, $request);
        } catch (\InvalidArgumentException) {
            $this->guard->flash($request, 'error', 'The value does not match anything in the shop');

            return $this->back($id, $request);
        }

        if (null !== $message) {
            $this->guard->flash($request, $message[0], $message[1], $message[2]);

            return $this->back($id, $request);
        }

        $this->access->log(AccessManager::UPDATE, \sprintf('Corrected the %s of the product %d', $field, $productId), $id, CatalogAssistantResources::PUBLISH);
        $this->guard->flash($request, 'success', 'The correction was saved');

        return $this->back($id, $request);
    }

    #[Route('/admin/catalog-assistant/model/{id}/review/publish', name: 'catalogassistant.review.publish', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function publish(int $id, Request $request): Response
    {
        if ($refused = $this->refusal($id, $request)) {
            return $refused;
        }

        $scope = $this->scalar($request->request, 'template');
        $template = 'all' === $scope ? SheetReviewFilter::EVERY_TEMPLATE : $this->integer($request->request, 'template');

        if (null === $template || $template < SheetReviewFilter::EVERY_TEMPLATE) {
            $this->guard->flash($request, 'error', 'Choose what to put online');

            return $this->back($id, $request);
        }

        if ('1' !== $this->scalar($request->request, 'confirm')) {
            $this->guard->flash($request, 'error', 'Confirm that the validated sheets go online');

            return $this->back($id, $request);
        }

        $result = $this->actions->publish($id, $template);

        if (0 === $result->published + $result->alreadyOnline) {
            $this->guard->flash($request, 'warning', 'No validated sheet to put online');

            return $this->back($id, $request);
        }

        $this->guard->flash($request, 'success', '%visible% sheets made visible, %already% were already visible', ['%visible%' => $result->published, '%already%' => $result->alreadyOnline]);

        return $this->back($id, $request);
    }

    /**
     * @return array{0: string, 1: string, 2: array<string, string|int>}|null a message that stops the correction, null when it was saved
     */
    private function apply(int $id, int $productId, string $field, string $value, Request $request): ?array
    {
        $locale = $this->languages->defaultLocale();

        if ('feature' === $field) {
            $featureId = $this->integer($request->request, 'feature_id');

            if (null === $featureId || $featureId <= 0) {
                return ['error', 'The value does not match anything in the shop', []];
            }

            $this->corrections->featureValue($productId, $featureId, $value, $locale, $id);

            return null;
        }

        if ('' !== $value && 1 !== preg_match('/^\d{1,9}$/', $value)) {
            return ['error', 'The value does not match anything in the shop', []];
        }

        $target = '' === $value ? null : (int) $value;

        if ('category' === $field) {
            if (null === $target) {
                return ['error', 'The value does not match anything in the shop', []];
            }

            $this->corrections->category($productId, $target, $id);
        } else {
            $this->corrections->brand($productId, $target, $id);
        }

        return null;
    }

    /**
     * Changing the template can remove feature values and variants (prices and stocks with them) for good: when it does,
     * nothing is written until the merchant has seen the numbers and confirmed them. The confirmation carries the numbers
     * that were shown; if they are not the ones of the product now, the page is shown again instead of writing.
     */
    private function correctTemplate(int $id, int $productId, string $value, Request $request): Response
    {
        if ('' !== $value && 1 !== preg_match('/^\d{1,9}$/', $value)) {
            $this->guard->flash($request, 'error', 'The value does not match anything in the shop');

            return $this->back($id, $request);
        }

        $target = '' === $value ? null : (int) $value;

        try {
            $impact = $this->corrections->templateImpact($productId, $target);

            if (0 < $impact['featureValues'] + $impact['variants'] && !$this->impactIsConfirmed($impact, $request)) {
                $locale = $this->languages->defaultLocale();
                $parameters = $this->returnParameters($id, $request);

                return $this->screens->render('CatalogAssistant/review/confirm-template.html.twig', [
                    'model' => $this->models->find($id),
                    'product_id' => $productId,
                    'reference' => $this->choices->productReference($productId),
                    'target' => $target,
                    'target_title' => null === $target ? null : $this->choices->templateTitle($target, $locale),
                    'impact' => $impact,
                    'position' => array_filter([
                        'return_template' => $parameters['template'] ?? null,
                        'return_status' => $parameters['status'] ?? null,
                        'return_page' => $parameters['page'] ?? null,
                    ], static fn (mixed $each): bool => null !== $each),
                    'cancel_url' => $this->urls->generate('catalogassistant.review', $parameters),
                ]);
            }

            $this->corrections->template($productId, $target, $id);
        } catch (\InvalidArgumentException) {
            $this->guard->flash($request, 'error', 'The value does not match anything in the shop');

            return $this->back($id, $request);
        }

        $this->access->log(AccessManager::UPDATE, \sprintf('Corrected the template of the product %d (%d feature values and %d variants removed)', $productId, $impact['featureValues'], $impact['variants']), $id, CatalogAssistantResources::PUBLISH);
        $this->guard->flash($request, 'success', 'The correction was saved');

        return $this->back($id, $request);
    }

    /**
     * @param array{featureValues: int, variants: int} $impact
     */
    private function impactIsConfirmed(array $impact, Request $request): bool
    {
        return '1' === $this->scalar($request->request, 'confirm')
            && $impact['featureValues'] === $this->integer($request->request, 'expected_values')
            && $impact['variants'] === $this->integer($request->request, 'expected_variants');
    }

    /**
     * The right comes first, then the model, then the token: nothing is read for a profile that may not act.
     */
    private function refusal(int $id, Request $request): ?Response
    {
        if ($denied = $this->access->checkPublish()) {
            return $denied;
        }

        if (null === $this->models->find($id)) {
            return $this->notFound();
        }

        if (!$this->guard->tokenIsValid($request)) {
            $this->guard->flash($request, 'error', 'The security token is not valid: reload the page and try again');

            return $this->back($id, $request);
        }

        return null;
    }

    private function back(int $id, Request $request): RedirectResponse
    {
        return new RedirectResponse($this->urls->generate('catalogassistant.review', $this->returnParameters($id, $request)));
    }

    /**
     * @return array<string, int|string> the route parameters of the review page the merchant came from
     */
    private function returnParameters(int $id, Request $request): array
    {
        $parameters = ['id' => $id];
        $template = $this->integer($request->request, 'return_template');
        $status = $this->status($request->request, 'return_status');
        $page = $this->integer($request->request, 'return_page');

        if (null !== $template && $template >= 0) {
            $parameters['template'] = $template;
        }

        if (null !== $status) {
            $parameters['status'] = $status->value;
        }

        if (null !== $page && $page >= 2) {
            $parameters['page'] = min($page, self::MAXIMUM_PAGE);
        }

        return $parameters;
    }

    private function status(InputBag $bag, string $key = 'status'): ?SheetStatus
    {
        $status = SheetStatus::tryFrom((string) $this->scalar($bag, $key));

        return \in_array($status, [SheetStatus::Imported, SheetStatus::ToReview, SheetStatus::Validated], true) ? $status : null;
    }

    private function pageNumber(InputBag $bag): int
    {
        return min(self::MAXIMUM_PAGE, max(1, $this->integer($bag, 'page') ?? 1));
    }

    private function scalar(InputBag $bag, string $key): ?string
    {
        $raw = $bag->all()[$key] ?? null;

        return \is_string($raw) ? $raw : null;
    }

    private function integer(InputBag $bag, string $key): ?int
    {
        $raw = $this->scalar($bag, $key);

        return null !== $raw && 1 === preg_match('/^-?\d{1,9}$/', $raw) ? (int) $raw : null;
    }

    /**
     * @return list<int>
     */
    private function identifiers(mixed $submitted): array
    {
        if (!\is_array($submitted)) {
            return [];
        }

        $ids = [];

        foreach (\array_slice($submitted, 0, self::MAXIMUM_SELECTION) as $raw) {
            if (\is_string($raw) && 1 === preg_match('/^\d{1,9}$/', $raw) && (int) $raw > 0) {
                $ids[] = (int) $raw;
            }
        }

        return array_values(array_unique($ids));
    }

    private function notFound(): Response
    {
        return new Response('Not found', Response::HTTP_NOT_FOUND, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }
}
