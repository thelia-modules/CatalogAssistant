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

namespace CatalogAssistant\Admin\Presenter;

use CatalogAssistant\Deposit\Deposit;
use CatalogAssistant\Deposit\DepositRepository;
use CatalogAssistant\FeatureReference\FeatureProposalRepository;
use CatalogAssistant\FeatureReference\Run\FeatureRunLauncher;
use CatalogAssistant\FeatureReference\Run\FeatureRunProgress;
use CatalogAssistant\FeatureReference\StoredFeatureProposal;
use CatalogAssistant\Model\DepositQuery;
use CatalogAssistant\Referential\ShopReferential;
use CatalogAssistant\Supplier\FileLayout;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Writing\ShopLanguages;
use Propel\Runtime\ActiveQuery\Criteria;

/**
 * What the page of the feature reference of a supplier model shows: the proposal waiting for a validation, one line per
 * feature of the supplier, with the names and the values to correct. Reading it calls no AI and writes nothing.
 */
final readonly class FeaturePresenter
{
    private const DEPOSITS_OFFERED = 20;

    public function __construct(
        private FeatureProposalRepository $proposals,
        private ShopReferential $shop,
        private ShopLanguages $languages,
        private DepositRepository $deposits,
        private FeatureRunLauncher $runs,
        private DepositFeedback $feedback,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function show(SupplierModelDefinition $model, int $round = 0): array
    {
        $default = $this->languages->defaultLocale();
        $snapshot = $this->shop->snapshot($default);
        $pending = null === $model->id ? null : $this->proposals->pendingFor($model->id);
        $features = $model->dictionaries['features'];
        $preparation = $this->preparation($model);
        $moving = null !== $preparation && \in_array($preparation['status'], ['queued', 'running'], true) && !$preparation['stale'];

        return [
            'model' => $model,
            'default_locale' => $default,
            'extra_locales' => array_values(array_diff($this->languages->activeLocales(), [$default])),
            'deposits' => $this->depositsOf($model),
            'preparation' => $preparation,
            'refresh_seconds' => DepositPresenter::REFRESH_SECONDS,
            'refresh_round' => $moving && $round < DepositPresenter::MAX_REFRESH_ROUNDS ? $round + 1 : null,
            'max_refresh_round' => DepositPresenter::MAX_REFRESH_ROUNDS,
            'console_command' => DepositPresenter::CONSOLE_COMMAND,
            'proposal' => $pending,
            'entries' => $pending instanceof StoredFeatureProposal ? $this->entries($pending, $model->certaintyThreshold) : [],
            'proposal_locales' => $pending?->proposal->locales ?? [],
            'proposal_cost' => $pending?->proposal->cost,
            'has_feature_source' => $this->hasFeatureSource($model),
            'shop_features' => array_map(static fn (array $feature): array => ['id' => $feature['id'], 'title' => $feature['title']], $snapshot->features),
            'shop_templates' => $snapshot->templates,
            'kept_features' => \count(array_filter($features, static fn (array $entry): bool => $entry['keep'])),
            'dropped_features' => \count(array_filter($features, static fn (array $entry): bool => !$entry['keep'])),
        ];
    }

    /**
     * True when the model reads features from somewhere: a column marked as a feature, a feature the model already decided
     * about, or a file in long layout (one line per feature of an article).
     */
    private function hasFeatureSource(SupplierModelDefinition $model): bool
    {
        if ([] !== $model->dictionaries['features']) {
            return true;
        }

        foreach ($model->files as $definition) {
            if (FileLayout::Long === $definition->layout) {
                return true;
            }
        }

        foreach (\is_array($model->profile['columns'] ?? null) ? $model->profile['columns'] : [] as $target) {
            if (\is_array($target) && 'feature' === ($target['field'] ?? null)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Where the last preparation of the features of the model stands.
     *
     * @return array{run_id: int, deposit_id: int, status: string, living: bool, stale: bool, not_started: bool, error: ?string, error_parameters: array<string, scalar>, retry_later: bool, proposal_id: ?int}|null
     */
    private function preparation(SupplierModelDefinition $model): ?array
    {
        $progress = null === $model->id ? null : $this->runs->latestOfModel($model->id);

        if (!$progress instanceof FeatureRunProgress) {
            return null;
        }

        $age = null === $progress->createdAt ? 0 : max(0, time() - $progress->createdAt->getTimestamp());
        $parameters = [];

        foreach ($progress->errorParameters as $name => $value) {
            $parameters[(string) $name] = '%reason%' === $name ? $this->feedback->reason((string) $value) : $value;
        }

        return [
            'run_id' => $progress->runId,
            'deposit_id' => $progress->depositId,
            'status' => $progress->status,
            'living' => $progress->isLiving(),
            'stale' => $progress->stale,
            'not_started' => 'queued' === $progress->status && $age > DepositPresenter::WAITING_SECONDS,
            'error' => $progress->error,
            'error_parameters' => $parameters,
            'retry_later' => $progress->retryLater,
            'proposal_id' => $progress->proposalId,
        ];
    }

    /**
     * @return list<Deposit>
     */
    private function depositsOf(SupplierModelDefinition $model): array
    {
        $ids = DepositQuery::create()->filterBySupplierModelId($model->id)->orderById(Criteria::DESC)->limit(self::DEPOSITS_OFFERED)->select('Id')->find()->toArray();
        $deposits = [];

        foreach ($ids as $id) {
            $deposit = $this->deposits->find((int) $id);

            if ($deposit instanceof Deposit) {
                $deposits[] = $deposit;
            }
        }

        return $deposits;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function entries(StoredFeatureProposal $stored, float $threshold): array
    {
        $proposal = $stored->proposal;
        $review = array_flip($proposal->needsReview($threshold));
        $view = [];

        foreach (array_keys($proposal->entries) as $index => $name) {
            $entry = $proposal->entries[$name];
            $values = [];

            foreach (array_keys($entry['values']) as $valueIndex => $value) {
                $values[] = ['index' => $valueIndex, 'value' => (string) $value, 'texts' => $entry['values'][$value]];
            }

            $view[] = [
                'index' => $index,
                'name' => (string) $name,
                'keep' => $entry['keep'],
                'feature_id' => $entry['featureId'],
                'names' => $entry['names'],
                'values' => $values,
                'template_ids' => $entry['templateIds'],
                'origin' => $entry['origin'],
                'certainty_percent' => isset($proposal->details[$name]) ? (int) round($proposal->details[$name]['certainty'] * 100) : null,
                'reason' => $proposal->details[$name]['reason'] ?? null,
                'needs_review' => isset($review[$name]),
            ];
        }

        return $view;
    }
}
