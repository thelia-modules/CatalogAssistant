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

namespace CatalogAssistant\Import;

use CatalogAssistant\Profile\ProfileGenerator;
use CatalogAssistant\Supplier\InvalidSupplierModel;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CsvImporter\Admin\JobStarter;
use CsvImporter\Admin\UploadRefused;
use CsvImporter\Admin\UploadStore;
use CsvImporter\Import\ImportMode;
use CsvImporter\Job\ImportJobRepository;
use CsvImporter\Mapping\ImportMapping;
use CsvImporter\Model\CsvImporterJob;
use CsvImporter\Profile\ImportProfile;
use CsvImporter\Profile\ProfileRepository;
use CsvImporter\Reader\CsvFormula;
use CsvImporter\Report\ReportMessage;
use Thelia\Log\Tlog;

/**
 * Starts the import of a work file by the profile of its supplier model, through the services of
 * CsvImporter: the profile is saved under the name of the model, the work file is staged where the import screens
 * recognize it, the job is created on that copy, then handed to its queue.
 */
final readonly class ImportLauncher
{
    public const NOT_PREPARED = 'The import of this supplier model could not be prepared. The detail is in the log of the shop.';

    private const PROFILE_PREFIX = 'Catalog assistant: ';
    private const SAMPLE_LINES = 20;

    public function __construct(
        private ProfileGenerator $generator,
        private ProfileRepository $profiles,
        private ImportJobRepository $jobs,
        private JobStarter $starter,
        private SupplierModelRepository $models,
        private UploadStore $uploads,
    ) {
    }

    /**
     * @param list<string>|null                   $workColumns the columns of the work file
     * @param \Closure(CsvImporterJob): void|null $beforeStart records the job before a worker may take it
     *
     * @return array{job: CsvImporterJob, started: bool} a job that could not be started stays queued
     *
     * @throws UploadRefused        when the work file is not one the import accepts
     * @throws InvalidSupplierModel when the model cannot be imported; the work file is then left where it is
     */
    public function launch(SupplierModelDefinition $model, string $workFilePath, bool $dryRun, ?int $adminId = null, ?array $workColumns = null, ?\Closure $beforeStart = null): array
    {
        $mapping = $this->mappingOf($model, $workFilePath, $workColumns);
        $staged = $this->uploads->stageFromPath($workFilePath, basename($workFilePath));

        try {
            $profile = $this->profiles->save($this->profileOf($model, $mapping));

            if (null !== $model->id && $model->profileId !== $profile->id) {
                $this->models->linkProfile($model->id, $profile->id);
            }

            $job = $this->jobs->create($profile->id, $staged['path'], $staged['name'], ImportMode::CreateOrUpdate, $dryRun, $adminId);
        } catch (\Throwable $failure) {
            $this->uploads->discard($staged['path']);

            // What the database says is for whoever looks after the shop, not for the screen of the merchant
            Tlog::getInstance()->error(\sprintf('Catalog assistant: the import of the supplier model "%s" could not be prepared: %s', $model->name, $failure));

            throw new InvalidSupplierModel(self::NOT_PREPARED, 0, $failure);
        }

        @unlink($workFilePath);

        try {
            if (null !== $beforeStart) {
                $beforeStart($job);
            }

            $started = $this->starter->start($job);
        } catch (\Throwable $failure) {
            // Nothing took the job: it is ended, so that what recorded it can ask again
            $this->jobs->markFailed($job, new ReportMessage('The job was abandoned'));

            throw $failure;
        }

        return ['job' => $job, 'started' => $started];
    }

    /**
     * The mapping the import reads the work file with.
     *
     * @param list<string>|null $workColumns the columns of the work file
     *
     * @throws InvalidSupplierModel when the model cannot be imported
     */
    public function mappingOf(SupplierModelDefinition $model, string $workFilePath, ?array $workColumns = null): ImportMapping
    {
        return ImportMapping::fromJson($this->generator->generate($model, $workColumns, $this->sampleOf($workFilePath)));
    }

    /**
     * The profile of the model: the one it is linked to keeps its name and gets the new mapping; a model that has
     * none yet, or whose profile was deleted, gets a new one under a free name.
     */
    private function profileOf(SupplierModelDefinition $model, ImportMapping $mapping): ImportProfile
    {
        $linkedId = $model->profileId ?? (null === $model->id ? null : $this->models->find($model->id)?->profileId);
        $linked = null === $linkedId ? null : $this->profiles->find($linkedId);

        return new ImportProfile($linked?->id, $linked?->name ?? $this->freeProfileName($model->name), ';', 'UTF-8', $model->decimalSeparator, $mapping);
    }

    /**
     * A profile of the model's own: its name is never one a profile created by hand already holds.
     */
    private function freeProfileName(string $modelName): string
    {
        $name = mb_substr(self::PROFILE_PREFIX.$modelName, 0, 100);

        for ($attempt = 2; null !== $this->profiles->findByName($name); ++$attempt) {
            $name = mb_substr(self::PROFILE_PREFIX.$modelName, 0, 90).' ('.$attempt.')';
        }

        return $name;
    }

    /**
     * @return list<array<string, string>>|null the first lines of the work file by column, null when it cannot be read
     */
    private function sampleOf(string $path): ?array
    {
        $handle = is_file($path) && is_readable($path) ? fopen($path, 'r') : false;

        if (false === $handle) {
            return null;
        }

        try {
            $header = fgetcsv($handle, null, ';', '"', '');

            if (!\is_array($header)) {
                return null;
            }

            $header = array_map(static fn (?string $cell): string => CsvFormula::release((string) $cell), $header);
            $sample = [];

            while (\count($sample) < self::SAMPLE_LINES && false !== ($line = fgetcsv($handle, null, ';', '"', ''))) {
                $cells = [];

                foreach ($header as $position => $column) {
                    $cells[$column] = CsvFormula::release((string) ($line[$position] ?? ''));
                }

                $sample[] = $cells;
            }

            return $sample;
        } finally {
            fclose($handle);
        }
    }
}
