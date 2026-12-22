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

namespace CatalogAssistant\Deposit;

/**
 * Removes the deposits kept longer than the retention of the module, with their files.
 */
final readonly class DepositPurger
{
    public function __construct(
        private DepositRepository $deposits,
        private DepositStore $store,
        private DepositRetention $retention,
    ) {
    }

    /**
     * A deposit something still works on (an analysis, a preparation of the features, an import) is kept, however old: it
     * goes with a later purge.
     *
     * @return int the number of deposits removed; 0 when the retention is 0, which keeps every deposit
     */
    public function purge(?\DateTimeImmutable $now = null): int
    {
        $days = $this->retention->days();

        if (0 === $days) {
            return 0;
        }

        $limit = ($now ?? new \DateTimeImmutable())->modify('-'.$days.' days');
        $removed = 0;

        foreach ($this->deposits->createdBefore($limit) as $deposit) {
            try {
                $removed += $this->deposits->underLock($deposit->id, fn (Deposit $held): int => $this->discardUnlessBusy($held->id));
            } catch (DepositRefused) {
                // Removed by someone else meanwhile: there is nothing left to purge
                continue;
            }
        }

        return $removed;
    }

    /**
     * Told under the lock of the deposit: what starts to work on it takes the same lock first.
     */
    private function discardUnlessBusy(int $depositId): int
    {
        if ($this->deposits->isBusy($depositId)) {
            return 0;
        }

        $this->store->discard($depositId);

        return 1;
    }
}
