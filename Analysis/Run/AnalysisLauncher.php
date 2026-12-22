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

namespace CatalogAssistant\Analysis\Run;

use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The entry of the background analysis: creates the run of a deposit, hands it to the heavy queue, starts it again when
 * it failed, and tells where it stands.
 */
final readonly class AnalysisLauncher
{
    public function __construct(
        private AnalysisRunRepository $runs,
        private MessageBusInterface $bus,
    ) {
    }

    /**
     * Creates a run for the deposit and queues it. A queue that refuses the run leaves it waiting: the progress says it
     * did not start, and resume() hands it out again. The categories to keep out of the analysis of a new supplier, when
     * given, are kept on the deposit; null leaves what the deposit already holds.
     *
     * @param list<string>|null $exclusions
     *
     * @throws AnalysisRefused
     */
    public function launch(int $depositId, string $locale, ?int $adminId, ?array $exclusions = null): AnalysisProgress
    {
        $run = $this->runs->create($depositId, $locale, $adminId, $exclusions);
        $started = $this->dispatch($run->getId());

        return $this->progressOf($run->getId())->withStarted($started);
    }

    public function progress(int $runId): ?AnalysisProgress
    {
        return $this->runs->progress($runId);
    }

    public function latestOfDeposit(int $depositId): ?AnalysisProgress
    {
        return $this->runs->latestOfDeposit($depositId);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function outcomesOfSeries(int $seriesId): array
    {
        return $this->runs->outcomesOfSeries($seriesId);
    }

    /**
     * Hands out again a run that waits or has failed, and says whether the queue took it.
     *
     * @throws AnalysisRefused
     */
    public function resume(int $runId): bool
    {
        if (null === $this->runs->find($runId)) {
            throw new AnalysisRefused('There is no analysis with this number.');
        }

        if (!$this->runs->requeue($runId)) {
            throw new AnalysisRefused('Only an analysis that waits or has failed can be started again.');
        }

        return $this->dispatch($runId);
    }

    private function dispatch(int $runId): bool
    {
        try {
            $this->bus->dispatch(new RunAnalysis($runId));
        } catch (\Throwable) {
            return false;
        }

        return true;
    }

    private function progressOf(int $runId): AnalysisProgress
    {
        return $this->runs->progress($runId) ?? throw new \LogicException('A run that was just created is missing.');
    }
}
