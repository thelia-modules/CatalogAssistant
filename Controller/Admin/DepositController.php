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

use CatalogAssistant\Absence\AbsenceApplier;
use CatalogAssistant\Absence\AbsenceRetry;
use CatalogAssistant\Absence\SupplierBusy;
use CatalogAssistant\Admin\DropZoneLimits;
use CatalogAssistant\Admin\Presenter\AbsencePresenter;
use CatalogAssistant\Admin\Presenter\CategoryChoices;
use CatalogAssistant\Admin\Presenter\DepositFeedback;
use CatalogAssistant\Admin\Presenter\DepositPresenter;
use CatalogAssistant\Admin\Presenter\TooManyExclusions;
use CatalogAssistant\Admin\ScreenAccess;
use CatalogAssistant\Admin\ScreenRenderer;
use CatalogAssistant\Admin\SizeFormatter;
use CatalogAssistant\Admin\SubmissionLedger;
use CatalogAssistant\Analysis\Run\AnalysisLauncher;
use CatalogAssistant\Analysis\Run\AnalysisRefused;
use CatalogAssistant\Analysis\SeriesService;
use CatalogAssistant\Deposit\Deposit;
use CatalogAssistant\Deposit\DepositRefused;
use CatalogAssistant\Deposit\DepositRepository;
use CatalogAssistant\Deposit\DepositStore;
use CatalogAssistant\Deposit\Run\DepositImportLauncher;
use CatalogAssistant\Deposit\Run\ImportRunProgress;
use CatalogAssistant\Deposit\Run\ImportRunStatus;
use CatalogAssistant\Deposit\SeriesDeposits;
use CatalogAssistant\Supplier\InvalidSupplierModel;
use CatalogAssistant\Supplier\SupplierModelRepository;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Core\Security\AccessManager;
use Thelia\Log\Tlog;
use Thelia\Model\Lang;

/**
 * Dropping the files of a supplier, analysing them, simulating the import and importing. Showing a page calls no AI and
 * writes nothing; every write is a POST with the token of the session.
 */
final readonly class DepositController
{
    public function __construct(
        private ScreenAccess $access,
        private ScreenRenderer $screens,
        private DepositFeedback $feedback,
        private DepositPresenter $presenter,
        private AbsencePresenter $absences,
        private AbsenceApplier $absenceApplier,
        private UrlGeneratorInterface $urls,
        private DepositStore $store,
        private DepositRepository $deposits,
        private SupplierModelRepository $models,
        private AnalysisLauncher $analyses,
        private DepositImportLauncher $preparations,
        private DropZoneLimits $limits,
        private SizeFormatter $sizes,
        private SubmissionLedger $submissions,
        private CategoryChoices $categories,
        private SeriesService $seriesService,
        private SeriesDeposits $seriesDeposits,
    ) {
    }

    #[Route('/admin/catalog-assistant/deposit', name: 'catalogassistant.deposit.new', methods: ['GET'])]
    public function new(): Response
    {
        if ($denied = $this->access->check(AccessManager::VIEW)) {
            return $denied;
        }

        return $this->screens->render('CatalogAssistant/deposit/new.html.twig', [
            'models' => $this->models->all(),
            'can_create' => $this->access->can(AccessManager::CREATE),
            'max_files' => DepositStore::MAX_FILES,
            'max_name_length' => DepositStore::MAX_MODEL_NAME_LENGTH,
            'submission' => $this->submissions->issue(),
        ] + $this->limitsForTheTemplate());
    }

    #[Route('/admin/catalog-assistant/deposit', name: 'catalogassistant.deposit.create', methods: ['POST'])]
    public function create(Request $request): Response
    {
        if ($denied = $this->access->check(AccessManager::CREATE)) {
            return $denied;
        }

        if ($this->sendIsTooLarge($request)) {
            return $this->refused($request, 'catalogassistant.deposit.new', [], 'The files sent together are larger than the server accepts (%limit%): send fewer files at a time', ['%limit%' => $this->sizes->format($this->limits->postMaxBytes())], Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        }

        if (!$this->feedback->tokenIsValid($request)) {
            return $this->refused($request, 'catalogassistant.deposit.new', [], 'The security token is not valid: reload the page and try again', [], Response::HTTP_FORBIDDEN);
        }

        $submission = (string) $request->request->get('submission', '');

        // The same form sent twice (a double click without script, or a first packet sent again because its answer was lost) leads to the deposit the first send made, when it sends the same files
        if (null !== ($made = $this->submissions->depositOf($request, $submission)) && ($existing = $this->deposits->find($made)) instanceof Deposit) {
            if (!$this->store->holdsAll($existing->id, $this->uploadedFiles($request))) {
                return $this->refused($request, 'catalogassistant.deposit.show', ['id' => $existing->id], 'This form already made a deposit with other files: add these files from the page of that deposit', [], Response::HTTP_CONFLICT);
            }

            return $this->wantsJson($request)
                ? $this->accepted($existing->id, \count($existing->files), \count($existing->files), 0)
                : new RedirectResponse($this->urls->generate('catalogassistant.deposit.show', ['id' => $made]));
        }

        $supplier = (string) $request->request->get('supplier', '');
        $modelId = ctype_digit($supplier) && '' !== $supplier ? (int) $supplier : null;
        $name = 'new' === $supplier ? trim((string) $request->request->get('model_name', '')) : null;

        if (null === $modelId && null === $name) {
            return $this->refused($request, 'catalogassistant.deposit.new', [], 'Choose a known supplier or give the name of a new one');
        }

        if (!$this->submissions->reserve($request, $submission)) {
            return $this->refused($request, 'catalogassistant.deposit.new', [], 'These files are already being deposited: wait a moment, or reload the page to send them again', [], Response::HTTP_CONFLICT);
        }

        try {
            $deposit = $this->store->store($this->uploadedFiles($request), $modelId, $name, $this->access->adminId());
        } catch (DepositRefused $refused) {
            $this->submissions->release($request, $submission);

            return $this->refused($request, 'catalogassistant.deposit.new', [], $refused->getMessage(), $refused->parameters);
        } catch (\Throwable $failure) {
            $this->submissions->release($request, $submission);

            throw $failure;
        }

        $this->submissions->remember($request, $submission, $deposit->id);
        $this->access->log(AccessManager::CREATE, \sprintf('Catalog assistant: %d file(s) deposited', \count($deposit->files)), $deposit->id);

        if ($this->wantsJson($request)) {
            $this->flashWhenTheLastPacket($request, 'The files are deposited');

            return $this->accepted($deposit->id, \count($deposit->files), \count($deposit->files), 0);
        }

        return $this->feedback->back($request, 'catalogassistant.deposit.show', ['id' => $deposit->id], 'The files are deposited', [], 'success');
    }

    #[Route('/admin/catalog-assistant/deposit/{id}', name: 'catalogassistant.deposit.show', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function show(int $id, Request $request): Response
    {
        if ($denied = $this->access->check(AccessManager::VIEW)) {
            return $denied;
        }

        $deposit = $this->deposits->find($id);

        if (!$deposit instanceof Deposit) {
            return $this->feedback->notFound();
        }

        return $this->screens->render('CatalogAssistant/deposit/show.html.twig', $this->presenter->show($deposit, max(0, $request->query->getInt('round'))) + [
            'can_create' => $this->access->can(AccessManager::CREATE),
            'can_update' => $this->access->can(AccessManager::UPDATE),
            'files_open' => $this->store->canChangeFiles($id),
            'max_files' => DepositStore::MAX_FILES,
            'category_choices' => null === $deposit->supplierModelId && $this->access->can(AccessManager::CREATE) ? $this->categories->offer($deposit->categoryExclusions) : [],
            'absence' => $this->absences->ofDeposit($deposit),
            'can_publish' => $this->access->canPublish(),
        ] + $this->limitsForTheTemplate());
    }

    #[Route('/admin/catalog-assistant/deposit/{id}/files', name: 'catalogassistant.deposit.files.add', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function addFiles(int $id, Request $request): Response
    {
        if ($denied = $this->access->check(AccessManager::CREATE)) {
            return $denied;
        }

        if ($this->sendIsTooLarge($request)) {
            return $this->refused($request, 'catalogassistant.deposit.show', ['id' => $id], 'The files sent together are larger than the server accepts (%limit%): send fewer files at a time', ['%limit%' => $this->sizes->format($this->limits->postMaxBytes())], Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        }

        if (!$this->feedback->tokenIsValid($request)) {
            return $this->refused($request, 'catalogassistant.deposit.show', ['id' => $id], 'The security token is not valid: reload the page and try again', [], Response::HTTP_FORBIDDEN);
        }

        $before = $this->deposits->find($id);

        if (!$before instanceof Deposit) {
            return $this->feedback->notFound();
        }

        $uploads = $this->uploadedFiles($request);

        try {
            $after = $this->store->add($id, $uploads);
        } catch (DepositRefused $refused) {
            return $this->refused($request, 'catalogassistant.deposit.show', ['id' => $id], $refused->getMessage(), $refused->parameters);
        }

        $added = \count($after->files) - \count($before->files);
        $this->access->log(AccessManager::CREATE, \sprintf('Catalog assistant: %d file(s) added to the deposit', $added), $id);

        if ($this->wantsJson($request)) {
            $this->flashTheLastPacketOfAnAdd($request, $added, \count($uploads) - $added);

            return $this->accepted($id, \count($after->files), $added, \count($uploads) - $added);
        }

        return $this->feedback->back($request, 'catalogassistant.deposit.show', ['id' => $id], '%added% file(s) added, %ignored% identical file(s) already in the deposit left out', ['%added%' => $added, '%ignored%' => \count($uploads) - $added], $added > 0 ? 'success' : 'warning');
    }

    #[Route('/admin/catalog-assistant/deposit/{id}/files/{index}/delete', name: 'catalogassistant.deposit.files.remove', methods: ['POST'], requirements: ['id' => '\d+', 'index' => '\d+'])]
    public function removeFile(int $id, int $index, Request $request): Response
    {
        if ($denied = $this->access->check(AccessManager::CREATE)) {
            return $denied;
        }

        if (!$this->feedback->tokenIsValid($request)) {
            return $this->tokenRefused($request, $id);
        }

        if (!$this->deposits->find($id) instanceof Deposit) {
            return $this->feedback->notFound();
        }

        $hash = (string) $request->request->get('sha256', '');

        try {
            $this->store->remove($id, $index, '' === $hash ? null : $hash);
        } catch (DepositRefused $refused) {
            return $this->feedback->back($request, 'catalogassistant.deposit.show', ['id' => $id], $refused->getMessage(), $refused->parameters);
        }

        $this->access->log(AccessManager::CREATE, 'Catalog assistant: a file removed from the deposit', $id);

        return $this->feedback->back($request, 'catalogassistant.deposit.show', ['id' => $id], 'The file is removed', [], 'success');
    }

    #[Route('/admin/catalog-assistant/deposit/{id}/analyse', name: 'catalogassistant.deposit.analyse', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function analyse(int $id, Request $request): Response
    {
        if ($denied = $this->access->check(AccessManager::CREATE)) {
            return $denied;
        }

        if (!$this->feedback->tokenIsValid($request)) {
            return $this->tokenRefused($request, $id);
        }

        $deposit = $this->deposits->find($id);

        if (!$deposit instanceof Deposit) {
            return $this->feedback->notFound();
        }

        try {
            if ('1' === $request->request->get('resume')) {
                $run = $this->analyses->latestOfDeposit($id) ?? throw new AnalysisRefused('There is no analysis with this number.');
                $started = $this->analyses->resume($run->runId);
            } else {
                $started = $this->analyses->launch($id, $this->adminLocale($request), $this->access->adminId(), $this->exclusionsOf($deposit, $request))->started;
            }
        } catch (TooManyExclusions $tooMany) {
            return $this->feedback->back($request, 'catalogassistant.deposit.show', ['id' => $id], TooManyExclusions::TEMPLATE, $tooMany->parameters);
        } catch (AnalysisRefused $refused) {
            return $this->feedback->back($request, 'catalogassistant.deposit.show', ['id' => $id], $refused->getMessage());
        }

        $this->access->log(AccessManager::CREATE, 'Catalog assistant: analysis asked', $id);

        return $started
            ? $this->feedback->back($request, 'catalogassistant.deposit.show', ['id' => $id], 'The analysis is asked: this page follows it', [], 'success')
            : $this->feedback->back($request, 'catalogassistant.deposit.show', ['id' => $id], 'The analysis is waiting: no worker took it yet', [], 'warning');
    }

    /**
     * The values left without a match become questions of the merchant: no AI is called.
     */
    #[Route('/admin/catalog-assistant/deposit/{id}/answer-myself', name: 'catalogassistant.deposit.answer_myself', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function answerMyself(int $id, Request $request): Response
    {
        if ($denied = $this->access->check(AccessManager::CREATE)) {
            return $denied;
        }

        if (!$this->feedback->tokenIsValid($request)) {
            return $this->tokenRefused($request, $id);
        }

        $deposit = $this->deposits->find($id);

        if (!$deposit instanceof Deposit) {
            return $this->feedback->notFound();
        }

        $series = null === $deposit->supplierModelId ? null : $this->seriesService->answerMyself($deposit->supplierModelId, Lang::getDefaultLanguage()->getLocale());

        if (null === $series) {
            return $this->feedback->back($request, 'catalogassistant.deposit.show', ['id' => $id], 'No value waits for an answer');
        }

        $this->seriesDeposits->link($id, $series);
        $this->access->log(AccessManager::CREATE, 'Catalog assistant: values to answer by hand', $id);

        return $this->feedback->back($request, 'catalogassistant.series.show', ['id' => $series], 'The values left without a match are now questions for you', [], 'success');
    }

    #[Route('/admin/catalog-assistant/deposit/{id}/simulate', name: 'catalogassistant.deposit.simulate', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function simulate(int $id, Request $request): Response
    {
        if ($denied = $this->access->check(AccessManager::CREATE)) {
            return $denied;
        }

        if (!$this->feedback->tokenIsValid($request)) {
            return $this->tokenRefused($request, $id);
        }

        if (!$this->deposits->find($id) instanceof Deposit) {
            return $this->feedback->notFound();
        }

        if ('1' === $request->request->get('cancel')) {
            return $this->cancelled($request, $id, true, AccessManager::CREATE);
        }

        try {
            $preparation = '1' === $request->request->get('resume') ? $this->resumed($id, true) : $this->preparations->simulate($id, $this->access->adminId());
        } catch (DepositRefused|InvalidSupplierModel $refused) {
            return $this->importRefused($request, $id, $refused);
        }

        $this->access->log(AccessManager::CREATE, 'Catalog assistant: simulation asked', $id);

        return $this->asked($request, $preparation);
    }

    #[Route('/admin/catalog-assistant/deposit/{id}/import', name: 'catalogassistant.deposit.import', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function import(int $id, Request $request): Response
    {
        if ($denied = $this->access->check(AccessManager::UPDATE)) {
            return $denied;
        }

        if (!$this->feedback->tokenIsValid($request)) {
            return $this->tokenRefused($request, $id);
        }

        if (!$this->deposits->find($id) instanceof Deposit) {
            return $this->feedback->notFound();
        }

        if ('1' === $request->request->get('cancel')) {
            return $this->cancelled($request, $id, false, AccessManager::UPDATE);
        }

        // Handing out an import already confirmed needs no second tick
        $resume = '1' === $request->request->get('resume');

        if (!$resume && '1' !== $request->request->get('confirm')) {
            return $this->feedback->back($request, 'catalogassistant.deposit.show', ['id' => $id], 'Tick the box to confirm that the catalog may be changed');
        }

        // Taking products offline is what putting sheets online is: the same right. Handing out again keeps the choice
        $withdrawAbsent = !$resume && '1' === $request->request->get('withdraw_absent');

        if ($withdrawAbsent && ($denied = $this->access->checkPublish())) {
            return $denied;
        }

        $announced = (string) $request->request->get('absent_shown', '');

        try {
            $preparation = $resume ? $this->resumed($id, false) : $this->preparations->import($id, $this->access->adminId(), $withdrawAbsent, ctype_digit($announced) ? (int) $announced : null);
        } catch (DepositRefused|InvalidSupplierModel $refused) {
            return $this->importRefused($request, $id, $refused);
        }

        $this->access->log(AccessManager::UPDATE, $withdrawAbsent ? 'Catalog assistant: import asked, the products absent from the files to be taken offline' : 'Catalog assistant: import asked', $id);

        return $this->asked($request, $preparation);
    }

    /**
     * Runs what follows the import, when it failed to. It takes products offline only when the box was ticked as the
     * import was asked, and then takes the same rights as ticking it.
     */
    #[Route('/admin/catalog-assistant/deposit/{id}/withdraw-absent', name: 'catalogassistant.deposit.withdraw_absent', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function withdrawAbsent(int $id, Request $request): Response
    {
        if ($denied = $this->access->check(AccessManager::UPDATE)) {
            return $denied;
        }

        if (!$this->feedback->tokenIsValid($request)) {
            return $this->tokenRefused($request, $id);
        }

        $deposit = $this->deposits->find($id);

        if (!$deposit instanceof Deposit) {
            return $this->feedback->notFound();
        }

        $asked = $this->absenceApplier->withdrawalAsked($deposit);

        if ($asked && ($denied = $this->access->checkPublish())) {
            return $denied;
        }

        $back = fn (string $message, string $type = 'warning'): Response => $this->feedback->back($request, 'catalogassistant.deposit.show', ['id' => $id], $message, [], $type);
        $refusal = static fn (?AbsenceRetry $retry): string => match ($retry) {
            AbsenceRetry::Expired => $asked
                ? 'The import ended more than 24 hours ago, or its end is not recorded: the products absent from the files can no longer be taken offline. Make a new deposit of the files and simulate it.'
                : 'The import ended more than 24 hours ago, or its end is not recorded: what follows it can no longer be run. Make a new deposit of the files and simulate it.',
            AbsenceRetry::Superseded => $asked
                ? 'A later import of this supplier exists: the list of absent products of this one is out of date. Run a new import.'
                : 'A later import of this supplier exists: what follows this one can no longer be run. Run a new import.',
            AbsenceRetry::Impossible => 'What the files of this import held was not kept: run a new import.',
            default => 'There is nothing to relaunch',
        };
        $retry = $this->absenceApplier->retryOf($deposit);

        if (AbsenceRetry::Available !== $retry) {
            return $back($refusal($retry));
        }

        $this->access->log(AccessManager::UPDATE, $asked ? 'Catalog assistant: taking the absent products offline relaunched' : 'Catalog assistant: what follows an import relaunched', $id);
        $running = $asked ? 'The products are being taken offline already: reload this page in a moment.' : 'What follows the import is running already: reload this page in a moment.';

        try {
            $ran = $this->absenceApplier->apply((int) $deposit->importJobId);
        } catch (SupplierBusy) {
            return $back($running);
        } catch (\Throwable $failure) {
            Tlog::getInstance()->error(\sprintf('Catalog assistant: what follows the import job %d stopped: %s', $deposit->importJobId, $failure));

            return $back($asked ? 'Taking the products offline failed again: the log of the shop says why.' : 'What follows the import failed again: the log of the shop says why.', 'danger');
        }

        if (!$ran) {
            return $back($running);
        }

        // A later import asked while it ran stops it
        if (null !== $left = $this->absenceApplier->retryOf($deposit)) {
            return $back($refusal($left));
        }

        if ($this->absenceApplier->withdrawalRefused($deposit)) {
            return $back('More products are absent from the files than the number shown when the import was asked: no further product was taken offline. Make a new deposit of these files, simulate it again, then import with the box ticked.');
        }

        return $back($asked ? 'The products absent from the files are taken offline' : 'The withdrawn products back in the files are to review: nothing was taken offline', 'success');
    }

    /**
     * Cancelling takes the right and the token of what the preparation prepares.
     */
    private function cancelled(Request $request, int $id, bool $dryRun, string $access): Response
    {
        try {
            $latest = $this->preparations->latestOfDeposit($id);

            if ($dryRun !== $latest?->dryRun) {
                throw new DepositRefused(DepositImportLauncher::NOT_CANCELLABLE);
            }

            $this->preparations->cancel($latest->runId);
        } catch (DepositRefused $refused) {
            return $this->importRefused($request, $id, $refused);
        }

        $this->access->log($access, 'Catalog assistant: preparation cancelled', $id);

        return $this->feedback->back($request, 'catalogassistant.deposit.show', ['id' => $id], 'The preparation is cancelled', [], 'success');
    }

    /**
     * The preparation of this kind that waits: the right asked for is the one of what it prepares.
     *
     * @throws DepositRefused
     */
    private function resumed(int $id, bool $dryRun): ImportRunProgress
    {
        $latest = $this->preparations->latestOfDeposit($id);

        if ($dryRun !== $latest?->dryRun) {
            throw new DepositRefused(DepositImportLauncher::NOT_WAITING);
        }

        return $this->preparations->resume($latest->runId);
    }

    /**
     * A preparation waits for its worker. In a shop without a queue it is over already, and its status says how.
     */
    private function asked(Request $request, ImportRunProgress $preparation): RedirectResponse
    {
        $parameters = ['id' => $preparation->depositId];

        if (ImportRunStatus::Failed->value === $preparation->status) {
            return $this->feedback->back($request, 'catalogassistant.deposit.show', $parameters, $this->presenter->failureOf($preparation));
        }

        if (ImportRunStatus::Done->value === $preparation->status) {
            [$message, $type] = match (true) {
                $preparation->jobStarted => [$preparation->dryRun ? 'The simulation is running: this page follows it' : 'The import is running: this page follows it', 'success'],
                default => [$preparation->dryRun ? 'The simulation is waiting: no worker took it yet' : 'The import is waiting: no worker took it yet', 'warning'],
            };
        } elseif ($preparation->started) {
            [$message, $type] = [$preparation->dryRun ? 'The simulation is being prepared: this page follows it' : 'The import is being prepared: this page follows it', 'success'];
        } else {
            [$message, $type] = ['The preparation is waiting: no worker took it yet', 'warning'];
        }

        return $this->feedback->back($request, 'catalogassistant.deposit.show', $parameters, $message, [], $type);
    }

    /**
     * The language the merchant reads the back office in: the analysis writes its reasons in it.
     */
    private function adminLocale(Request $request): string
    {
        $session = $request->hasSession() ? $request->getSession() : null;

        return $session instanceof Session ? $session->getAdminLang()->getLocale() : Lang::getDefaultLanguage()->getLocale();
    }

    /**
     * The categories the merchant keeps out of the analysis of a new supplier, when the form says them (a form that
     * leaves the choice out keeps what the deposit holds). A deposit of a known supplier keeps the exclusions of its model.
     *
     * @return list<string>|null
     */
    private function exclusionsOf(Deposit $deposit, Request $request): ?array
    {
        if (null !== $deposit->supplierModelId || '1' !== $request->request->get('exclusions_sent')) {
            return null;
        }

        return $this->categories->chosen($request->request->all()['exclusions'] ?? [], $deposit->categoryExclusions);
    }

    /**
     * What the pages announce is what the server takes: the limits of the module lowered to the ones of PHP, written
     * with the units and the decimal mark of the language of the interface.
     *
     * @return array<string, mixed>
     */
    private function limitsForTheTemplate(): array
    {
        return [
            'drop_zone' => $this->limits->forTheZone(),
            'max_per_send' => $this->limits->filesPerSend(),
            'post_max_size' => $this->sizes->format($this->limits->bytesPerSend(), 2),
            'max_file_megabytes' => $this->sizes->megabytes($this->limits->bytesPerFile()),
            'max_deposit_megabytes' => $this->sizes->megabytes(DepositStore::MAX_DEPOSIT_BYTES),
        ];
    }

    /**
     * The drop zone asks for JSON: it chains the sends itself, so a refusal is said in the answer, not in a message kept
     * for the next page.
     */
    private function wantsJson(Request $request): bool
    {
        return str_contains((string) $request->headers->get('Accept', ''), 'application/json');
    }

    /**
     * @param array<string, scalar> $routeParameters
     * @param array<string, scalar> $messageParameters
     */
    private function refused(Request $request, string $route, array $routeParameters, string $message, array $messageParameters = [], int $status = Response::HTTP_UNPROCESSABLE_ENTITY): Response
    {
        if (!$this->wantsJson($request)) {
            return $this->feedback->back($request, $route, $routeParameters, $message, $messageParameters);
        }

        return $this->json(['ok' => false, 'message' => $this->feedback->reason($message, $messageParameters)], $status);
    }

    private function accepted(int $depositId, int $files, int $added, int $ignored): JsonResponse
    {
        return $this->json([
            'ok' => true,
            'deposit' => $depositId,
            'files' => $files,
            'added' => $added,
            'ignored' => $ignored,
            'addUrl' => $this->urls->generate('catalogassistant.deposit.files.add', ['id' => $depositId]),
            'showUrl' => $this->urls->generate('catalogassistant.deposit.show', ['id' => $depositId]),
        ], Response::HTTP_OK);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function json(array $payload, int $status): JsonResponse
    {
        $response = new JsonResponse($payload, $status);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    private function flashWhenTheLastPacket(Request $request, string $message): void
    {
        if ('1' === $request->request->get('last')) {
            $this->feedback->flash($request, 'success', $message);
        }
    }

    /**
     * The packets before this one told what they added and left out: the page of the deposit says it for the whole send.
     */
    private function flashTheLastPacketOfAnAdd(Request $request, int $added, int $ignored): void
    {
        if ('1' !== $request->request->get('last')) {
            return;
        }

        $added += max(0, $request->request->getInt('added'));
        $ignored += max(0, $request->request->getInt('ignored'));

        if ('1' === $request->request->get('created') && 0 === $ignored) {
            $this->feedback->flash($request, 'success', 'The files are deposited');

            return;
        }

        $this->feedback->flash($request, $added > 0 ? 'success' : 'warning', '%added% file(s) added, %ignored% identical file(s) already in the deposit left out', ['%added%' => $added, '%ignored%' => $ignored]);
    }

    /**
     * @return list<UploadedFile>
     */
    private function uploadedFiles(Request $request): array
    {
        $uploaded = $request->files->get('files');

        return array_values(array_filter(\is_array($uploaded) ? $uploaded : [$uploaded], static fn (mixed $file): bool => $file instanceof UploadedFile));
    }

    /**
     * A body larger than post_max_size reaches the application empty, token included: said as it is, it is not taken
     * for a bad token.
     */
    private function sendIsTooLarge(Request $request): bool
    {
        $limit = $this->limits->postMaxBytes();

        return $limit > 0 && $request->server->getInt('CONTENT_LENGTH') > $limit && [] === $request->request->all() && [] === $request->files->all();
    }

    private function tokenRefused(Request $request, int $id): RedirectResponse
    {
        return $this->feedback->back($request, 'catalogassistant.deposit.show', ['id' => $id], 'The security token is not valid: reload the page and try again');
    }

    /**
     * The refusals a request can give without reading a file: the others are told by the preparation.
     */
    private function importRefused(Request $request, int $id, DepositRefused|InvalidSupplierModel $refused): RedirectResponse
    {
        if ($refused instanceof DepositRefused) {
            return $this->feedback->back($request, 'catalogassistant.deposit.show', ['id' => $id], $refused->getMessage(), $refused->parameters);
        }

        return $this->feedback->back($request, 'catalogassistant.deposit.show', ['id' => $id], 'The supplier model cannot be imported: %reason%', ['%reason%' => $this->feedback->reason($refused->getMessage())]);
    }
}
