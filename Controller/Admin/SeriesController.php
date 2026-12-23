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
use CatalogAssistant\Admin\Presenter\SeriesPresenter;
use CatalogAssistant\Admin\ScreenAccess;
use CatalogAssistant\Admin\ScreenRenderer;
use CatalogAssistant\Analysis\InvalidAnswer;
use CatalogAssistant\Analysis\OpenQuestionsRemain;
use CatalogAssistant\Analysis\ProposalKind;
use CatalogAssistant\Analysis\PurchasePriceUnanswered;
use CatalogAssistant\Analysis\Question;
use CatalogAssistant\Analysis\RevisionRefused;
use CatalogAssistant\Analysis\Series;
use CatalogAssistant\Analysis\SeriesRepository;
use CatalogAssistant\Analysis\SeriesService;
use CatalogAssistant\Analysis\ValuesUnanswered;
use CatalogAssistant\Deposit\SeriesDeposits;
use CatalogAssistant\Profile\PurchasePrice;
use CatalogAssistant\Supplier\InvalidSupplierModel;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Thelia\Core\Security\AccessManager;

/**
 * The questions of the analysis: what each column holds, then the proposals the AI was not sure of. An answer is written
 * in the model at once for a supplier the module knows; the model of a new supplier is saved when the series is finished.
 */
final readonly class SeriesController
{
    public function __construct(
        private ScreenAccess $access,
        private ScreenRenderer $screens,
        private DepositFeedback $feedback,
        private SeriesPresenter $presenter,
        private SeriesRepository $series,
        private SeriesService $service,
        private SeriesDeposits $deposits,
    ) {
    }

    #[Route('/admin/catalog-assistant/series/{id}', name: 'catalogassistant.series.show', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function show(int $id, Request $request): Response
    {
        if ($denied = $this->access->check(AccessManager::VIEW)) {
            return $denied;
        }

        $view = $this->presenter->show($id, $request->query->getInt('revise') ?: null);

        if (null === $view) {
            return $this->feedback->notFound();
        }

        return $this->screens->render('CatalogAssistant/series/show.html.twig', $view + ['can_create' => $this->access->can(AccessManager::CREATE)]);
    }

    #[Route('/admin/catalog-assistant/series/{id}/answer', name: 'catalogassistant.series.answer', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function answer(int $id, Request $request): Response
    {
        if ($denied = $this->access->check(AccessManager::CREATE)) {
            return $denied;
        }

        if (!$this->feedback->tokenIsValid($request)) {
            return $this->tokenRefused($request, $id);
        }

        $series = $this->series->find($id);

        if (!$series instanceof Series) {
            return $this->feedback->notFound();
        }

        $question = $this->series->findQuestion($request->request->getInt('question'));

        if (!$question instanceof Question || $question->seriesId !== $id) {
            return $this->feedback->notFound();
        }

        try {
            $this->service->answer($question->id, $this->answerOf($question, $request));
        } catch (InvalidAnswer|InvalidSupplierModel $refused) {
            return $this->toTheThread($this->feedback->back($request, 'catalogassistant.series.show', ['id' => $id], 'This answer cannot be used: %reason%', ['%reason%' => $this->feedback->reason($refused->getMessage())]));
        } catch (\LogicException) {
            return $this->toTheThread($this->feedback->back($request, 'catalogassistant.series.show', ['id' => $id], 'This question is already answered, or the series is closed'));
        }

        $this->access->log(AccessManager::CREATE, 'Catalog assistant: question answered', $id);

        return $this->toTheThread($this->feedback->back($request, 'catalogassistant.series.show', ['id' => $id], 'The answer is written in the model', [], 'success'));
    }

    /**
     * The answer to a question already answered, given again: a button of the question reopened in the thread, or its free field.
     */
    #[Route('/admin/catalog-assistant/series/{id}/revise', name: 'catalogassistant.series.revise', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function revise(int $id, Request $request): Response
    {
        if ($denied = $this->access->check(AccessManager::CREATE)) {
            return $denied;
        }

        if (!$this->feedback->tokenIsValid($request)) {
            return $this->tokenRefused($request, $id);
        }

        if (!$this->series->find($id) instanceof Series) {
            return $this->feedback->notFound();
        }

        $question = $this->series->findQuestion($request->request->getInt('question'));

        if (!$question instanceof Question || $question->seriesId !== $id) {
            return $this->feedback->notFound();
        }

        $place = '#series-question-'.$question->id;

        try {
            $this->service->revise($question->id, $this->answerOf($question, $request));
        } catch (InvalidAnswer|InvalidSupplierModel $refused) {
            return $this->at($this->feedback->back($request, 'catalogassistant.series.show', ['id' => $id, 'revise' => $question->id], 'This answer cannot be used: %reason%', ['%reason%' => $this->feedback->reason($refused->getMessage())]), '#series-revising-question');
        } catch (RevisionRefused $refused) {
            return $this->at($this->feedback->back($request, 'catalogassistant.series.show', ['id' => $id], $refused->getMessage()), $place);
        }

        $this->access->log(AccessManager::CREATE, 'Catalog assistant: answer changed', $id);

        return $this->at($this->feedback->back($request, 'catalogassistant.series.show', ['id' => $id], 'The answer is changed in the model', [], 'success'), $place);
    }

    #[Route('/admin/catalog-assistant/series/{id}/accept-all', name: 'catalogassistant.series.accept', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function acceptAll(int $id, Request $request): Response
    {
        if ($denied = $this->access->check(AccessManager::CREATE)) {
            return $denied;
        }

        if (!$this->feedback->tokenIsValid($request)) {
            return $this->tokenRefused($request, $id);
        }

        if (!$this->series->find($id) instanceof Series) {
            return $this->feedback->notFound();
        }

        try {
            $accepted = $this->service->acceptAllAboveThreshold($id);
        } catch (InvalidAnswer|InvalidSupplierModel $refused) {
            return $this->toTheThread($this->feedback->back($request, 'catalogassistant.series.show', ['id' => $id], 'This answer cannot be used: %reason%', ['%reason%' => $this->feedback->reason($refused->getMessage())]));
        } catch (\LogicException) {
            return $this->toTheThread($this->feedback->back($request, 'catalogassistant.series.show', ['id' => $id], 'This question is already answered, or the series is closed'));
        }

        $this->access->log(AccessManager::CREATE, 'Catalog assistant: questions accepted in a block', $id);

        return $this->toTheThread($this->feedback->back($request, 'catalogassistant.series.show', ['id' => $id], '%count% question(s) answered as proposed', ['%count%' => $accepted], 'success'));
    }

    #[Route('/admin/catalog-assistant/series/{id}/finish', name: 'catalogassistant.series.finish', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function finish(int $id, Request $request): Response
    {
        if ($denied = $this->access->check(AccessManager::CREATE)) {
            return $denied;
        }

        if (!$this->feedback->tokenIsValid($request)) {
            return $this->tokenRefused($request, $id);
        }

        if (!$this->series->find($id) instanceof Series) {
            return $this->feedback->notFound();
        }

        $deposit = $this->deposits->depositOf($id);

        try {
            $model = $this->service->finish($id, '1' === $request->request->get('accept_unanswered'));
        } catch (ValuesUnanswered $waiting) {
            return $this->toTheThread($this->feedback->back($request, 'catalogassistant.series.show', ['id' => $id], '%count% value(s) the AI gave no usable answer for wait for yours', ['%count%' => $waiting->values]));
        } catch (PurchasePriceUnanswered $priced) {
            return $this->toTheThread($this->feedback->back($request, 'catalogassistant.series.show', ['id' => $id], '%count% column(s) that look like a purchase price have no answer: the proposed answers never answer them', ['%count%' => $priced->columns]));
        } catch (OpenQuestionsRemain $remaining) {
            return $this->toTheThread($this->feedback->back($request, 'catalogassistant.series.show', ['id' => $id], '%count% question(s) are still open: answer them, or tick the box to take the proposed answers', ['%count%' => $remaining->open]));
        } catch (InvalidSupplierModel|InvalidAnswer $refused) {
            return $this->toTheThread($this->feedback->back($request, 'catalogassistant.series.show', ['id' => $id], 'The model cannot be saved: %reason%', ['%reason%' => $this->feedback->reason($refused->getMessage())]));
        } catch (\LogicException) {
            return $this->toTheThread($this->feedback->back($request, 'catalogassistant.series.show', ['id' => $id], 'This question is already answered, or the series is closed'));
        }

        $this->access->log(AccessManager::CREATE, 'Catalog assistant: series finished', $id);

        if (null !== $deposit && null !== $model->id) {
            $this->deposits->attachFinishedModel($id, $model->id);

            return $this->feedback->back($request, 'catalogassistant.deposit.show', ['id' => $deposit->id], 'The supplier model is saved', [], 'success');
        }

        return $this->feedback->back($request, 'catalogassistant.index', [], 'The supplier model is saved', [], 'success');
    }

    /**
     * The page opens on the question being asked, also without JavaScript.
     */
    private function toTheThread(RedirectResponse $response): RedirectResponse
    {
        return $this->at($response, '#series-current-question');
    }

    private function at(RedirectResponse $response, string $anchor): RedirectResponse
    {
        return $response->setTargetUrl($response->getTargetUrl().$anchor);
    }

    private function tokenRefused(Request $request, int $id): Response
    {
        return $this->toTheThread($this->feedback->back($request, 'catalogassistant.series.show', ['id' => $id], 'The security token is not valid: reload the page and try again'));
    }

    /**
     * The shape of an answer depends on the kind of the question: the model checks the value, the screen only reads it.
     *
     * @return array<string, mixed>
     */
    private function answerOf(Question $question, Request $request): array
    {
        $choice = $request->request->get('choice');

        if (null !== $choice) {
            return $this->chosenAnswer($question, \is_string($choice) ? $choice : '');
        }

        $posted = $request->request->all('answer');
        $text = static fn (string $key): ?string => isset($posted[$key]) && \is_string($posted[$key]) ? trim($posted[$key]) : null;

        return match ($question->proposal->kind) {
            ProposalKind::Column => PurchasePrice::COEFFICIENT === $text('price') && $question->proposal->mustBeAnswered()
                ? ['field' => (string) ($question->proposal->answer['field'] ?? ''), 'price' => PurchasePrice::COEFFICIENT, 'factor' => (string) $text('factor'), 'ending' => '' === $text('ending') ? null : $text('ending')]
                : ['field' => (string) $text('field'), 'name' => '' === $text('name') ? null : $text('name'), 'locale' => '' === $text('locale') ? null : $text('locale')],
            ProposalKind::Rule, ProposalKind::Grouping, ProposalKind::SkippedLine => ['accept' => '1' === $text('accept')],
            ProposalKind::DefaultCategory, ProposalKind::Family, ProposalKind::Reference => ['category' => $text('category')],
            ProposalKind::AttributeValue => ['value' => (string) $text('value')],
        };
    }

    /**
     * A button of the thread names its answer; the answer itself comes from the proposal stored with the question, never from the page.
     *
     * @return array<string, mixed>
     */
    private function chosenAnswer(Question $question, string $choice): array
    {
        $proposal = $question->proposal;

        if ('proposed' === $choice) {
            return $proposal->answer;
        }

        $other = 1 === preg_match('/^choice-(\d+)$/', $choice, $found) ? ($proposal->choices[(int) $found[1]] ?? null) : null;

        return match (true) {
            ProposalKind::Column === $proposal->kind && 'ignore' === $choice => ['field' => 'ignore'],
            ProposalKind::Column === $proposal->kind && $proposal->mustBeAnswered() && PurchasePrice::AS_IT_STANDS === $choice => ['field' => (string) ($proposal->answer['field'] ?? ''), 'price' => PurchasePrice::AS_IT_STANDS],
            \in_array($proposal->kind, [ProposalKind::Rule, ProposalKind::Grouping, ProposalKind::SkippedLine], true) && \in_array($choice, ['yes', 'no'], true) => ['accept' => 'yes' === $choice],
            null !== $other && ProposalKind::AttributeValue === $proposal->kind => ['value' => $other],
            null !== $other && \in_array($proposal->kind, [ProposalKind::DefaultCategory, ProposalKind::Family, ProposalKind::Reference], true) => ['category' => $other],
            default => throw new InvalidAnswer('This answer is not one the question offers.'),
        };
    }
}
