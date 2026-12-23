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

use CatalogAssistant\Analysis\Run\AnalysisRunRepository;

/**
 * A series of questions does not know the deposit it was asked about: the analysis run that produced it does. Once the
 * series is finished, the deposit of a new supplier belongs to the model it just made, so that it can be simulated.
 */
final readonly class SeriesDeposits
{
    public function __construct(private AnalysisRunRepository $runs, private DepositRepository $deposits)
    {
    }

    public function depositOf(int $seriesId): ?Deposit
    {
        $depositId = $this->runs->depositIdOfSeries($seriesId);

        return null === $depositId ? null : $this->deposits->find($depositId);
    }

    public function link(int $depositId, int $seriesId): void
    {
        $this->runs->linkSeries($depositId, $seriesId);
    }

    public function attachFinishedModel(int $seriesId, int $supplierModelId): void
    {
        $depositId = $this->runs->depositIdOfSeries($seriesId);

        if (null !== $depositId) {
            $this->deposits->attachModel($depositId, $supplierModelId);
        }
    }
}
