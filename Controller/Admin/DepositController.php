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
use CatalogAssistant\Admin\Presenter\DepositPresenter;
use CatalogAssistant\Admin\ScreenAccess;
use CatalogAssistant\Admin\ScreenRenderer;
use CatalogAssistant\Analysis\Run\AnalysisLauncher;
use CatalogAssistant\Analysis\Run\AnalysisRefused;
use CatalogAssistant\Analysis\Run\AnalysisRunner;
use CatalogAssistant\Deposit\Deposit;
use CatalogAssistant\Deposit\DepositImport;
use CatalogAssistant\Deposit\DepositRefused;
use CatalogAssistant\Deposit\DepositRepository;
use CatalogAssistant\Deposit\DepositStore;
use CatalogAssistant\Supplier\InvalidSupplierModel;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CsvImporter\Admin\UploadRefused;
use CsvImporter\Reader\UnreadableFileException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Model\Lang;

/**
 * Dropping the files of a supplier, analysing them, simulating the import and importing. Showing a page calls no AI and
 * writes nothing; every write is a POST with the token of the session.
 */
final readonly class DepositController
{
    private const CSV_IMPORTER_DOMAIN = 'csvimporter.bo.default-twig';

    public function __construct(
        private ScreenAccess $access,
        private ScreenRenderer $screens,
        private DepositFeedback $feedback,
        private DepositPresenter $presenter,
        private UrlGeneratorInterface $urls,
        private DepositStore $store,
        private DepositRepository $deposits,
        private SupplierModelRepository $models,
        private AnalysisLauncher $analyses,
        private DepositImport $imports,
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
            'max_per_send' => $this->filesPerSend(),
            'post_max_size' => $this->postMaxSize(),
            'max_file_megabytes' => DepositStore::MAX_FILE_BYTES / 1024 / 1024,
            'max_deposit_megabytes' => DepositStore::MAX_DEPOSIT_BYTES / 1024 / 1024,
            'max_name_length' => DepositStore::MAX_MODEL_NAME_LENGTH,
        ]);
    }

    #[Route('/admin/catalog-assistant/deposit', name: 'catalogassistant.deposit.create', methods: ['POST'])]
    public function create(Request $request): Response
    {
        if ($denied = $this->access->check(AccessManager::CREATE)) {
            return $denied;
        }

        if ($this->sendIsTooLarge($request)) {
            return $this->feedback->back($request, 'catalogassistant.deposit.new', [], 'The files sent together are larger than the server accepts (%limit%): send fewer files at a time', ['%limit%' => $this->postMaxSize()]);
        }

        if (!$this->feedback->tokenIsValid($request)) {
            return $this->feedback->back($request, 'catalogassistant.deposit.new', [], 'The security token is not valid: reload the page and try again');
        }

        $supplier = (string) $request->request->get('supplier', '');
        $modelId = ctype_digit($supplier) && '' !== $supplier ? (int) $supplier : null;
        $name = 'new' === $supplier ? trim((string) $request->request->get('model_name', '')) : null;

        if (null === $modelId && null === $name) {
            return $this->feedback->back($request, 'catalogassistant.deposit.new', [], 'Choose a known supplier or give the name of a new one');
        }

        try {
            $deposit = $this->store->store($this->uploadedFiles($request), $modelId, $name, $this->access->adminId());
        } catch (DepositRefused $refused) {
            return $this->feedback->back($request, 'catalogassistant.deposit.new', [], $refused->getMessage(), $refused->parameters);
        }

        $this->access->log(AccessManager::CREATE, \sprintf('Catalog assistant: %d file(s) deposited', \count($deposit->files)), $deposit->id);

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
            'max_per_send' => $this->filesPerSend(),
            'post_max_size' => $this->postMaxSize(),
            'max_file_megabytes' => DepositStore::MAX_FILE_BYTES / 1024 / 1024,
            'max_deposit_megabytes' => DepositStore::MAX_DEPOSIT_BYTES / 1024 / 1024,
        ]);
    }

    #[Route('/admin/catalog-assistant/deposit/{id}/files', name: 'catalogassistant.deposit.files.add', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function addFiles(int $id, Request $request): Response
    {
        if ($denied = $this->access->check(AccessManager::CREATE)) {
            return $denied;
        }

        if ($this->sendIsTooLarge($request)) {
            return $this->feedback->back($request, 'catalogassistant.deposit.show', ['id' => $id], 'The files sent together are larger than the server accepts (%limit%): send fewer files at a time', ['%limit%' => $this->postMaxSize()]);
        }

        if (!$this->feedback->tokenIsValid($request)) {
            return $this->tokenRefused($request, $id);
        }

        $before = $this->deposits->find($id);

        if (!$before instanceof Deposit) {
            return $this->feedback->notFound();
        }

        $uploads = $this->uploadedFiles($request);

        try {
            $after = $this->store->add($id, $uploads);
        } catch (DepositRefused $refused) {
            return $this->feedback->back($request, 'catalogassistant.deposit.show', ['id' => $id], $refused->getMessage(), $refused->parameters);
        }

        $added = \count($after->files) - \count($before->files);
        $this->access->log(AccessManager::CREATE, \sprintf('Catalog assistant: %d file(s) added to the deposit', $added), $id);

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

        if (!$this->deposits->find($id) instanceof Deposit) {
            return $this->feedback->notFound();
        }

        try {
            if ('1' === $request->request->get('resume')) {
                $run = $this->analyses->latestOfDeposit($id) ?? throw new AnalysisRefused('There is no analysis with this number.');
                $started = $this->analyses->resume($run->runId);
            } else {
                $started = $this->analyses->launch($id, Lang::getDefaultLanguage()->getLocale(), $this->access->adminId())->started;
            }
        } catch (AnalysisRefused $refused) {
            return $this->feedback->back($request, 'catalogassistant.deposit.show', ['id' => $id], $refused->getMessage());
        }

        $this->access->log(AccessManager::CREATE, 'Catalog assistant: analysis asked', $id);

        return $started
            ? $this->feedback->back($request, 'catalogassistant.deposit.show', ['id' => $id], 'The analysis is asked: this page follows it', [], 'success')
            : $this->feedback->back($request, 'catalogassistant.deposit.show', ['id' => $id], 'The analysis is waiting: no worker took it yet', [], 'warning');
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

        $this->keepWorking();

        try {
            $launched = $this->imports->simulate($id, $this->access->adminId());
        } catch (\Throwable $failure) {
            return $this->importRefused($request, $id, $failure);
        }

        $this->access->log(AccessManager::CREATE, 'Catalog assistant: simulation asked', $id);

        return $launched['started']
            ? $this->feedback->back($request, 'catalogassistant.deposit.show', ['id' => $id], 'The simulation is running: this page follows it', [], 'success')
            : $this->feedback->back($request, 'catalogassistant.deposit.show', ['id' => $id], 'The simulation is waiting: no worker took it yet', [], 'warning');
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

        if ('1' !== $request->request->get('confirm')) {
            return $this->feedback->back($request, 'catalogassistant.deposit.show', ['id' => $id], 'Tick the box to confirm that the catalog may be changed');
        }

        $this->keepWorking();

        try {
            $launched = $this->imports->import($id, $this->access->adminId());
        } catch (\Throwable $failure) {
            return $this->importRefused($request, $id, $failure);
        }

        $this->access->log(AccessManager::UPDATE, 'Catalog assistant: import asked', $id);

        return $launched['started']
            ? $this->feedback->back($request, 'catalogassistant.deposit.show', ['id' => $id], 'The import is running: this page follows it', [], 'success')
            : $this->feedback->back($request, 'catalogassistant.deposit.show', ['id' => $id], 'The import is waiting: no worker took it yet', [], 'warning');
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
     * What PHP lets through in one request: more files than this are dropped without a word.
     */
    private function filesPerSend(): int
    {
        $limit = (int) \ini_get('max_file_uploads');

        return $limit > 0 ? $limit : 20;
    }

    private function postMaxSize(): string
    {
        return (string) \ini_get('post_max_size');
    }

    /**
     * A body larger than post_max_size reaches the application empty, token included: said as it is, it is not taken
     * for a bad token.
     */
    private function sendIsTooLarge(Request $request): bool
    {
        $limit = self::bytesOf($this->postMaxSize());

        return $limit > 0 && $request->server->getInt('CONTENT_LENGTH') > $limit && [] === $request->request->all() && [] === $request->files->all();
    }

    private static function bytesOf(string $setting): int
    {
        $number = (int) $setting;

        return match (strtolower(substr(trim($setting), -1))) {
            'g' => $number * 1024 ** 3,
            'm' => $number * 1024 ** 2,
            'k' => $number * 1024,
            default => $number,
        };
    }

    private function tokenRefused(Request $request, int $id): RedirectResponse
    {
        return $this->feedback->back($request, 'catalogassistant.deposit.show', ['id' => $id], 'The security token is not valid: reload the page and try again');
    }

    /**
     * The files of the deposit are merged in the request, which takes as long as the files are long: it must neither be
     * stopped by the time limit of the server nor by a merchant who closes the page, since a merge cut short after the
     * import claimed the deposit leaves nothing to show for it.
     */
    private function keepWorking(): void
    {
        ignore_user_abort(true);
        set_time_limit(0);
    }

    /**
     * Only the refusals the services give are shown; anything else is a defect and goes up.
     */
    private function importRefused(Request $request, int $id, \Throwable $failure): RedirectResponse
    {
        if ($failure instanceof DepositRefused) {
            return $this->feedback->back($request, 'catalogassistant.deposit.show', ['id' => $id], $failure->getMessage(), $failure->parameters);
        }

        if ($failure instanceof UploadRefused) {
            $this->feedback->flash($request, 'error', $failure->getMessage(), $failure->parameters, self::CSV_IMPORTER_DOMAIN);

            return new RedirectResponse($this->urls->generate('catalogassistant.deposit.show', ['id' => $id]));
        }

        if ($failure instanceof UnreadableFileException) {
            return $this->feedback->back($request, 'catalogassistant.deposit.show', ['id' => $id], AnalysisRunner::UNREADABLE_FILE);
        }

        if ($failure instanceof InvalidSupplierModel) {
            return $this->feedback->back($request, 'catalogassistant.deposit.show', ['id' => $id], 'The supplier model cannot be imported: %reason%', ['%reason%' => $this->feedback->reason($failure->getMessage())]);
        }

        throw $failure;
    }
}
