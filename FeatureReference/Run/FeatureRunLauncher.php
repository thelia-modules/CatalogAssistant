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

namespace CatalogAssistant\FeatureReference\Run;

use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The entry of the background preparation of the feature reference: creates the run of a model, hands it to the heavy
 * queue, starts it again when it failed, and tells where it stands.
 */
final readonly class FeatureRunLauncher
{
    public function __construct(
        private FeatureRunRepository $runs,
        private MessageBusInterface $bus,
    ) {
    }

    /**
     * Creates a run for the model and queues it. A queue that refuses the run leaves it waiting: the progress says it did
     * not start, and resume() hands it out again.
     *
     * @param list<string> $locales      the languages besides the default one
     * @param string|null  $mappingTable the path of the table of correspondence of the merchant, kept by MappingTableStore
     *
     * @throws FeatureRunRefused
     */
    public function launch(int $supplierModelId, int $depositId, array $locales, ?int $adminId, ?string $mappingTable = null): FeatureRunProgress
    {
        $run = $this->runs->create($supplierModelId, $depositId, $locales, $adminId, $mappingTable);
        $started = $this->dispatch($run->getId());

        return $this->progressOf($run->getId())->withStarted($started);
    }

    public function progress(int $runId): ?FeatureRunProgress
    {
        return $this->runs->progress($runId);
    }

    public function latestOfModel(int $supplierModelId): ?FeatureRunProgress
    {
        return $this->runs->latestOfModel($supplierModelId);
    }

    /**
     * Hands out again a run that waits or has failed, and says whether the queue took it.
     *
     * @throws FeatureRunRefused
     */
    public function resume(int $runId): bool
    {
        if (null === $this->runs->find($runId)) {
            throw new FeatureRunRefused('There is no preparation with this number.');
        }

        if (!$this->runs->requeue($runId)) {
            throw new FeatureRunRefused('Only a preparation that waits or has failed can be started again.');
        }

        return $this->dispatch($runId);
    }

    private function dispatch(int $runId): bool
    {
        try {
            $this->bus->dispatch(new PrepareFeatures($runId));
        } catch (\Throwable) {
            return false;
        }

        return true;
    }

    private function progressOf(int $runId): FeatureRunProgress
    {
        return $this->runs->progress($runId) ?? throw new \LogicException('A run that was just created is missing.');
    }
}
