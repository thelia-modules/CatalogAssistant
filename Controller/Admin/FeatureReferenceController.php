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

use CatalogAssistant\Admin\DropZoneLimits;
use CatalogAssistant\Admin\Presenter\DepositFeedback;
use CatalogAssistant\Admin\Presenter\FeaturePresenter;
use CatalogAssistant\Admin\ScreenAccess;
use CatalogAssistant\Admin\ScreenRenderer;
use CatalogAssistant\Admin\SizeFormatter;
use CatalogAssistant\Deposit\Deposit;
use CatalogAssistant\Deposit\DepositRepository;
use CatalogAssistant\FeatureReference\FeatureProposalRepository;
use CatalogAssistant\FeatureReference\FeatureReferenceService;
use CatalogAssistant\FeatureReference\InvalidFeatureProposal;
use CatalogAssistant\FeatureReference\InvalidMappingTable;
use CatalogAssistant\FeatureReference\MappingTableStore;
use CatalogAssistant\FeatureReference\Run\FeatureRunLauncher;
use CatalogAssistant\FeatureReference\Run\FeatureRunRefused;
use CatalogAssistant\FeatureReference\StoredFeatureProposal;
use CatalogAssistant\Referential\ShopReferential;
use CatalogAssistant\Supplier\InvalidSupplierModel;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CatalogAssistant\Writing\ShopLanguages;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Thelia\Core\Security\AccessManager;

/**
 * The feature reference of a supplier model: which features of the supplier files to keep, how they are named in the shop
 * and in each language. The AI proposes, the merchant corrects and applies. Showing the page calls no AI and writes
 * nothing.
 *
 * @phpstan-import-type Entry from \CatalogAssistant\FeatureReference\FeatureProposal
 */
final readonly class FeatureReferenceController
{
    public function __construct(
        private ScreenAccess $access,
        private ScreenRenderer $screens,
        private DepositFeedback $feedback,
        private FeaturePresenter $presenter,
        private SupplierModelRepository $models,
        private DepositRepository $deposits,
        private FeatureReferenceService $service,
        private FeatureRunLauncher $runs,
        private FeatureProposalRepository $proposals,
        private ShopReferential $shop,
        private ShopLanguages $languages,
        private MappingTableStore $tables,
        private DropZoneLimits $limits,
        private SizeFormatter $sizes,
    ) {
    }

    #[Route('/admin/catalog-assistant/model/{id}/features', name: 'catalogassistant.features.show', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function show(int $id, Request $request): Response
    {
        if ($denied = $this->access->check(AccessManager::VIEW)) {
            return $denied;
        }

        $model = $this->models->find($id);

        if (!$model instanceof SupplierModelDefinition) {
            return $this->feedback->notFound();
        }

        return $this->screens->render('CatalogAssistant/features/show.html.twig', $this->presenter->show($model, max(0, $request->query->getInt('round'))) + [
            'can_create' => $this->access->can(AccessManager::CREATE),
            'max_table_megabytes' => $this->sizes->megabytes($this->limits->bytesPerFile()),
        ]);
    }

    #[Route('/admin/catalog-assistant/model/{id}/features/prepare', name: 'catalogassistant.features.prepare', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function prepare(int $id, Request $request): Response
    {
        if ($denied = $this->access->check(AccessManager::CREATE)) {
            return $denied;
        }

        if (!$this->feedback->tokenIsValid($request)) {
            return $this->tokenRefused($request, $id);
        }

        $model = $this->models->find($id);

        if (!$model instanceof SupplierModelDefinition) {
            return $this->feedback->notFound();
        }

        if ('1' === $request->request->get('resume')) {
            return $this->resumed($id, $request);
        }

        $deposit = $this->deposits->find($request->request->getInt('deposit'));

        if (!$deposit instanceof Deposit || $deposit->supplierModelId !== $id) {
            return $this->feedback->back($request, 'catalogassistant.features.show', ['id' => $id], 'Choose a deposit of this supplier');
        }

        $default = $this->languages->defaultLocale();
        $locales = array_values(array_intersect(array_diff($this->languages->activeLocales(), [$default]), array_map('strval', $request->request->all('locales'))));

        $table = null;
        $upload = $request->files->get('mapping_table');

        if ($upload instanceof UploadedFile) {
            try {
                $table = $this->tables->keep($upload, $deposit, $this->limits->bytesPerFile());
            } catch (InvalidMappingTable $refused) {
                return $this->feedback->back($request, 'catalogassistant.features.show', ['id' => $id], $refused->template, $refused->parameters);
            }
        }

        try {
            $started = $this->runs->launch($id, $deposit->id, $locales, $this->access->adminId(), $table)->started;
        } catch (FeatureRunRefused $refused) {
            $this->tables->discard($table);

            return $this->feedback->back($request, 'catalogassistant.features.show', ['id' => $id], $refused->getMessage());
        } catch (\Throwable $failure) {
            $this->tables->discard($table);

            throw $failure;
        }

        return $this->asked($request, $id, $started);
    }

    private function resumed(int $id, Request $request): Response
    {
        try {
            $run = $this->runs->latestOfModel($id) ?? throw new FeatureRunRefused('There is no preparation with this number.');
            $started = $this->runs->resume($run->runId);
        } catch (FeatureRunRefused $refused) {
            return $this->feedback->back($request, 'catalogassistant.features.show', ['id' => $id], $refused->getMessage());
        }

        return $this->asked($request, $id, $started);
    }

    private function asked(Request $request, int $id, bool $started): Response
    {
        $this->access->log(AccessManager::CREATE, 'Catalog assistant: feature reference preparation asked', $id);

        return $started
            ? $this->feedback->back($request, 'catalogassistant.features.show', ['id' => $id], 'The preparation is asked: this page follows it', [], 'success')
            : $this->feedback->back($request, 'catalogassistant.features.show', ['id' => $id], 'The preparation is waiting: no worker took it yet', [], 'warning');
    }

    #[Route('/admin/catalog-assistant/model/{id}/features/save', name: 'catalogassistant.features.save', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function save(int $id, Request $request): Response
    {
        if ($denied = $this->access->check(AccessManager::CREATE)) {
            return $denied;
        }

        if (!$this->feedback->tokenIsValid($request)) {
            return $this->tokenRefused($request, $id);
        }

        if (!$this->models->find($id) instanceof SupplierModelDefinition) {
            return $this->feedback->notFound();
        }

        $stored = $this->pendingOf($id, $request);

        if (!$stored instanceof StoredFeatureProposal) {
            return $this->feedback->back($request, 'catalogassistant.features.show', ['id' => $id], 'The proposal does not exist or is not waiting for a validation any more');
        }

        $proposal = $stored->proposal;
        $posted = $request->request->all('entries');
        $snapshot = $this->shop->snapshot($this->languages->defaultLocale());
        $shopFeatures = array_column($snapshot->features, 'id');
        $shopTemplates = array_column($snapshot->templates, 'id');

        foreach (array_keys($proposal->entries) as $index => $name) {
            $current = $proposal->entries[$name];
            $form = $posted[$index] ?? null;

            if (!\is_array($form)) {
                continue;
            }

            $keep = '1' === ($form['keep'] ?? null);
            $featureId = $this->identifier($form['feature'] ?? null, $shopFeatures, $current['featureId']);
            $candidate = [
                'keep' => $keep,
                'featureId' => $featureId,
                'names' => $this->texts($form['names'] ?? null, $proposal->locales),
                'separator' => $keep ? ($current['separator'] ?? '|') : $current['separator'],
                'values' => $this->values($current['values'], $form['values'] ?? null, $proposal->locales),
                'templateIds' => $this->templates($form['templates'] ?? null, $shopTemplates, $current['templateIds']),
                'origin' => $current['origin'],
            ];

            if ($this->normalised($candidate) !== $this->normalised($current)) {
                $proposal = $proposal->withEntry((string) $name, $candidate);
            }
        }

        try {
            $this->proposals->replace($stored->id, $proposal);
        } catch (InvalidFeatureProposal $refused) {
            return $this->feedback->back($request, 'catalogassistant.features.show', ['id' => $id], 'The proposal cannot be saved: %reason%', ['%reason%' => $this->feedback->reason($refused->getMessage())]);
        }

        $this->access->log(AccessManager::CREATE, 'Catalog assistant: feature reference corrected', $id);

        return $this->feedback->back($request, 'catalogassistant.features.show', ['id' => $id], 'The corrections are saved', [], 'success');
    }

    #[Route('/admin/catalog-assistant/model/{id}/features/apply', name: 'catalogassistant.features.apply', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function apply(int $id, Request $request): Response
    {
        if ($denied = $this->access->check(AccessManager::CREATE)) {
            return $denied;
        }

        if (!$this->feedback->tokenIsValid($request)) {
            return $this->tokenRefused($request, $id);
        }

        if (!$this->models->find($id) instanceof SupplierModelDefinition) {
            return $this->feedback->notFound();
        }

        $stored = $this->pendingOf($id, $request);

        if (!$stored instanceof StoredFeatureProposal) {
            return $this->feedback->back($request, 'catalogassistant.features.show', ['id' => $id], 'The proposal does not exist or is not waiting for a validation any more');
        }

        try {
            $this->service->apply($stored->id);
        } catch (InvalidFeatureProposal|InvalidSupplierModel $refused) {
            return $this->feedback->back($request, 'catalogassistant.features.show', ['id' => $id], 'The proposal cannot be applied: %reason%', ['%reason%' => $this->feedback->reason($refused->getMessage())]);
        }

        $this->access->log(AccessManager::CREATE, 'Catalog assistant: feature reference applied', $id);

        return $this->feedback->back($request, 'catalogassistant.features.show', ['id' => $id], 'The features are applied to the supplier model', [], 'success');
    }

    private function tokenRefused(Request $request, int $id): Response
    {
        return $this->feedback->back($request, 'catalogassistant.features.show', ['id' => $id], 'The security token is not valid: reload the page and try again');
    }

    /**
     * The pending proposal the form names, when it is one of this model.
     */
    private function pendingOf(int $modelId, Request $request): ?StoredFeatureProposal
    {
        $stored = $this->proposals->find($request->request->getInt('proposal'));

        return $stored instanceof StoredFeatureProposal && $stored->supplierModelId === $modelId && StoredFeatureProposal::PENDING === $stored->status ? $stored : null;
    }

    /**
     * @param list<int> $known the identifiers the shop holds
     */
    private function identifier(mixed $posted, array $known, ?int $current): ?int
    {
        if (!\is_string($posted)) {
            return $current;
        }

        if ('' === $posted) {
            return null;
        }

        $identifier = ctype_digit($posted) ? (int) $posted : null;

        return null !== $identifier && (\in_array($identifier, $known, true) || $identifier === $current) ? $identifier : $current;
    }

    /**
     * @param list<string> $locales
     *
     * @return array<string, string>
     */
    private function texts(mixed $posted, array $locales): array
    {
        $texts = [];

        foreach ($locales as $locale) {
            $text = \is_array($posted) && isset($posted[$locale]) && \is_string($posted[$locale]) ? trim($posted[$locale]) : '';

            if ('' !== $text) {
                $texts[$locale] = $text;
            }
        }

        return $texts;
    }

    /**
     * @param array<string, array<string, string>> $current
     * @param list<string>                         $locales
     *
     * @return array<string, array<string, string>>
     */
    private function values(array $current, mixed $posted, array $locales): array
    {
        $values = [];

        foreach (array_keys($current) as $index => $value) {
            $form = \is_array($posted) ? ($posted[$index] ?? null) : null;
            $values[(string) $value] = \is_array($form) ? $this->texts($form, $locales) : $current[$value];
        }

        return $values;
    }

    /**
     * @param list<int> $known
     * @param list<int> $current
     *
     * @return list<int>
     */
    private function templates(mixed $posted, array $known, array $current): array
    {
        if (!\is_array($posted)) {
            return [];
        }

        $kept = [];

        foreach ($posted as $template) {
            if (\is_string($template) && ctype_digit($template) && (\in_array((int) $template, $known, true) || \in_array((int) $template, $current, true))) {
                $kept[] = (int) $template;
            }
        }

        return array_values(array_unique($kept));
    }

    /**
     * @param Entry $entry
     *
     * @return Entry
     */
    private function normalised(array $entry): array
    {
        sort($entry['templateIds']);
        ksort($entry['names']);

        foreach ($entry['values'] as &$texts) {
            ksort($texts);
        }

        unset($texts);

        return $entry;
    }
}
