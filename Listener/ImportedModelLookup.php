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

namespace CatalogAssistant\Listener;

use CatalogAssistant\Supplier\SupplierModelRepository;
use CsvImporter\Job\ImportJobRepository;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Tells whether an import runs a profile that belongs to a supplier model. An import started by hand from
 * CsvImporter is none of the module's business. The answer is kept for the run of one job, by job and by
 * profile, so that the run of a large file does not ask the database for each field it writes.
 */
final class ImportedModelLookup implements ResetInterface
{
    /** @var array<int, int|null> */
    private array $modelOfProfile = [];

    /** @var array<int, int|null> */
    private array $profileOfJob = [];

    /** @var array<int, true> */
    private array $createdProducts = [];

    private ?int $currentJobId = null;

    public function __construct(
        private readonly SupplierModelRepository $models,
        private readonly ImportJobRepository $jobs,
    ) {
    }

    public function modelOfProfile(int $profileId, int $jobId): ?int
    {
        $this->forget($jobId);

        if (!\array_key_exists($profileId, $this->modelOfProfile)) {
            $this->modelOfProfile[$profileId] = $this->models->findByProfileId($profileId)?->id;
        }

        return $this->modelOfProfile[$profileId];
    }

    public function modelOfJob(int $jobId): ?int
    {
        $this->forget($jobId);

        if (!\array_key_exists($jobId, $this->profileOfJob)) {
            $this->profileOfJob[$jobId] = $this->jobs->find($jobId)?->getProfileId();
        }

        $profileId = $this->profileOfJob[$jobId];

        return null === $profileId ? null : $this->modelOfProfile($profileId, $jobId);
    }

    public function noteCreated(int $productId, int $jobId): void
    {
        $this->forget($jobId);
        $this->createdProducts[$productId] = true;
    }

    /**
     * Whether this run of the import created the product: the next lines of it are about a product nobody typed.
     */
    public function wasCreatedBy(int $productId, int $jobId): bool
    {
        $this->forget($jobId);

        return isset($this->createdProducts[$productId]);
    }

    public function reset(): void
    {
        $this->createdProducts = [];
        $this->modelOfProfile = [];
        $this->profileOfJob = [];
        $this->currentJobId = null;
    }

    /**
     * A worker lives through many imports: what was learned during another job may be out of date.
     */
    private function forget(int $jobId): void
    {
        if ($jobId !== $this->currentJobId) {
            $this->reset();
            $this->currentJobId = $jobId;
        }
    }
}
