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

namespace CatalogAssistant\Writing;

use CatalogAssistant\Supplier\SupplierModelRepository;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The entry of the writing: estimates a run, creates it with the sheets of a model that wait for their texts, hands it
 * to the heavy queue, starts it again when it paused, and tells where it stands.
 */
final readonly class WritingLauncher
{
    public function __construct(
        private SupplierModelRepository $models,
        private WritingSheetRepository $sheets,
        private WritingRunRepository $runs,
        private WritingEstimator $estimator,
        private ShopLanguages $languages,
        private MessageBusInterface $bus,
    ) {
    }

    /**
     * @param list<string> $extraLocales active languages to translate into besides the default one, none by default
     *
     * @throws WritingRefused
     */
    public function estimate(int $supplierModelId, array $extraLocales = []): WritingEstimate
    {
        return $this->estimator->estimate($supplierModelId, $this->checkedLocales($extraLocales));
    }

    /**
     * Creates a run for the sheets of the model that wait for their texts and are in no other run, and queues it.
     * Nothing waiting gives a run that is already done.
     *
     * @param list<string> $extraLocales
     *
     * @throws WritingRefused
     */
    public function launch(int $supplierModelId, array $extraLocales = [], ?int $adminId = null): WritingLaunch
    {
        if (null === $this->models->find($supplierModelId)) {
            throw new WritingRefused('This supplier model does not exist.');
        }

        $locales = $this->checkedLocales($extraLocales);
        $run = $this->runs->create($supplierModelId, $locales, $this->sheets->waitingFor($supplierModelId, $locales), $adminId);
        $started = WritingStatus::Done->value === $run->getStatus() || $this->dispatch($run->getId());

        return new WritingLaunch($this->progressOf($run->getId()), $started);
    }

    /**
     * Starts again a run that waits, paused or failed: only the sheets still waiting are written.
     *
     * @throws WritingRefused
     */
    public function resume(int $runId): bool
    {
        if (null === $this->runs->find($runId)) {
            throw new WritingRefused('There is no writing run with this number.');
        }

        if (!$this->runs->requeue($runId)) {
            throw new WritingRefused('Only a writing run that waits, is paused or has failed can be started again.');
        }

        return $this->dispatch($runId);
    }

    public function progress(int $runId): ?WritingProgress
    {
        return $this->runs->progress($runId);
    }

    /**
     * Where the last run of the model stands, whatever its state; null when the model never had one.
     */
    public function latestOfModel(int $supplierModelId): ?WritingProgress
    {
        $run = $this->runs->latestOfModel($supplierModelId);

        return null === $run ? null : $this->runs->progress($run->getId());
    }

    /**
     * @param list<string> $extraLocales
     *
     * @return list<string>
     */
    private function checkedLocales(array $extraLocales): array
    {
        $extraLocales = array_values(array_unique($extraLocales));

        if ([] !== array_diff($extraLocales, array_diff($this->languages->activeLocales(), [$this->languages->defaultLocale()]))) {
            throw new WritingRefused('The languages to translate into must be active languages of the shop, other than its default language.');
        }

        return $extraLocales;
    }

    private function dispatch(int $runId): bool
    {
        try {
            $this->bus->dispatch(new RunWriting($runId));
        } catch (\Throwable) {
            return false;
        }

        return true;
    }

    private function progressOf(int $runId): WritingProgress
    {
        return $this->runs->progress($runId) ?? throw new \LogicException('A run that was just created is missing.');
    }
}
