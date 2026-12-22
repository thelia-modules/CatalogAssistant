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

namespace CatalogAssistant\Absence;

use CatalogAssistant\Model\Map\SupplierModelTableMap;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CsvImporter\Job\JobStatus;
use CsvImporter\Model\CsvImporterJob;
use CsvImporter\Model\CsvImporterJobQuery;
use Propel\Runtime\ActiveQuery\Criteria;

/**
 * The imports of a supplier, as CsvImporter records them: what was read from the files of one is out of date once a later
 * one was asked.
 */
final readonly class SupplierImports
{
    public function __construct(private SupplierModelRepository $models)
    {
    }

    /**
     * @param int|null $exceptJobId an import that does not count
     *
     * @return bool true when a real import of the supplier was asked after this job, run or not, and when no profile
     *              tells which imports are its own
     */
    public function askedAfter(CsvImporterJob $job, int $supplierModelId, ?int $exceptJobId = null): bool
    {
        SupplierModelTableMap::clearInstancePool();
        // The profile of the job, and the one the model has now: a deleted profile is made again under another number
        $profiles = array_values(array_unique(array_filter([$job->getProfileId(), $this->models->find($supplierModelId)?->profileId])));

        if ([] === $profiles) {
            return true;
        }

        $later = CsvImporterJobQuery::create()
            ->filterByProfileId($profiles, Criteria::IN)
            ->filterByDryRun(0)
            ->filterByStatus(JobStatus::Draft->value, Criteria::NOT_EQUAL)
            ->filterById($job->getId(), Criteria::GREATER_THAN);

        if (null !== $exceptJobId) {
            $later->filterById($exceptJobId, Criteria::NOT_EQUAL);
        }

        return $later->count() > 0;
    }
}
