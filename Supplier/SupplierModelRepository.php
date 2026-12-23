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

namespace CatalogAssistant\Supplier;

use CatalogAssistant\Analysis\Run\AnalysisRunRepository;
use CatalogAssistant\Deposit\Run\ImportRunRepository;
use CatalogAssistant\FeatureReference\Run\FeatureRunRepository;
use CatalogAssistant\Model\Map\SupplierModelTableMap;
use CatalogAssistant\Model\SupplierModel;
use CatalogAssistant\Model\SupplierModelQuery;
use CatalogAssistant\Writing\WritingRunRepository;
use CatalogAssistant\Writing\WritingStatus;
use CsvImporter\Model\CsvImporterProfileQuery;
use CsvImporter\Model\Map\CsvImporterJobTableMap;
use CsvImporter\Model\Map\CsvImporterProfileTableMap;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;

final readonly class SupplierModelRepository
{
    public function save(SupplierModelDefinition $definition): SupplierModelDefinition
    {
        $row = null === $definition->id ? new SupplierModel() : (SupplierModelQuery::create()->findPk($definition->id) ?? new SupplierModel());

        $row
            ->setName($definition->name)
            ->setVersion($definition->version)
            ->setHeaders($this->encode($definition->headers))
            ->setFilePatterns($this->encode($definition->filePatterns()))
            ->setFiles($this->encode(array_map(static fn (FileDefinition $file): array => $file->toArray(), $definition->files)))
            ->setJoinKey($definition->joinKey)
            ->setDecimalSeparator($definition->decimalSeparator)
            ->setProfileId($definition->profileId)
            ->setProfile($this->encode($definition->profile))
            ->setDictionaries($this->encode($definition->dictionaries + ([] === $definition->unmatched ? [] : ['unmatched' => $definition->unmatched])))
            ->setInstruction($definition->instruction)
            ->setSettings($this->encode([
                'certaintyThreshold' => $definition->certaintyThreshold,
                'defaultCategory' => $definition->defaultCategory,
                'categoryExclusions' => $definition->categoryExclusions,
                'writing' => $definition->writing->toArray(),
            ]))
            ->save();

        return $this->toDefinition($row);
    }

    /**
     * Writes the profile of a model and nothing else: the model the caller holds may be older than the one stored, and
     * a model removed since it was read stays removed.
     */
    public function linkProfile(int $id, int $profileId): void
    {
        SupplierModelQuery::create()->filterById($id)->update(['ProfileId' => $profileId]);
        SupplierModelTableMap::clearInstancePool();
    }

    /**
     * Deletes the model with what hangs from it (analysis series, review marks, writing runs and sheets, costs, feature
     * proposals go with it, the state of the sheets loses its model). The CsvImporter profile it was linked to goes too,
     * in the same transaction: kept, it would let an import started from CsvImporter write over what the merchant
     * corrected by hand, since the guard of the corrections only knows the profiles of a model. The jobs that used the
     * profile are kept, without profile.
     *
     * The row is locked first: a run created meanwhile has to take a lock on its parent row, so it waits for this
     * transaction instead of slipping in between the check and the delete.
     *
     * @throws ModelInUse
     */
    public function delete(int $id): void
    {
        $connection = Propel::getConnection();
        $connection->beginTransaction();
        $inUse = false;

        try {
            $locked = $connection->prepare('SELECT `id`, `profile_id` FROM `catalog_assistant_supplier_model` WHERE `id` = ? FOR UPDATE');
            $locked->execute([$id]);
            $found = $locked->fetch(\PDO::FETCH_ASSOC);

            if (\is_array($found)) {
                $profileId = null === $found['profile_id'] || '' === $found['profile_id'] ? null : (int) $found['profile_id'];
                $inUse = $this->isInUse($id, $profileId);

                if (!$inUse) {
                    SupplierModelQuery::create()->filterById($id)->delete($connection);
                    SupplierModelTableMap::clearInstancePool();
                    $this->deleteProfile($connection, $profileId);
                }
            }

            // A refusal writes nothing: the transaction ends the normal way, so that a caller that already holds one
            // is not left with a transaction that can no longer commit.
            $connection->commit();
        } catch (\Throwable $exception) {
            $connection->rollBack();

            throw $exception;
        }

        if ($inUse) {
            throw ModelInUse::of($id);
        }
    }

    /**
     * Changes a model that nothing works on. The row is locked first, like a delete does, and read again under the lock:
     * what a worker saved a moment ago is the base of the change, and a run created meanwhile waits for this transaction.
     * The callback gets the model as it is and returns the one to keep, or refuses by throwing; nothing is written then.
     *
     * @param \Closure(SupplierModelDefinition): SupplierModelDefinition $change
     *
     * @return SupplierModelDefinition|null the model as kept, null when it does not exist
     *
     * @throws ModelInUse
     */
    public function changeWhenIdle(int $id, \Closure $change): ?SupplierModelDefinition
    {
        $connection = Propel::getConnection();
        $connection->beginTransaction();
        $inUse = false;
        $kept = null;

        try {
            $locked = $connection->prepare('SELECT `id`, `profile_id` FROM `catalog_assistant_supplier_model` WHERE `id` = ? FOR UPDATE');
            $locked->execute([$id]);
            $found = $locked->fetch(\PDO::FETCH_ASSOC);

            if (\is_array($found)) {
                $inUse = $this->isInUse($id, null === $found['profile_id'] || '' === $found['profile_id'] ? null : (int) $found['profile_id']);

                if (!$inUse) {
                    SupplierModelTableMap::clearInstancePool();
                    $current = $this->find($id);
                    $kept = null === $current ? null : $this->save($change($current));
                }
            }

            $connection->commit();
        } catch (\Throwable $exception) {
            $connection->rollBack();

            throw $exception;
        }

        if ($inUse) {
            throw ModelInUse::forChange($id);
        }

        return $kept;
    }

    public function find(int $id): ?SupplierModelDefinition
    {
        $row = SupplierModelQuery::create()->findPk($id);

        return null === $row ? null : $this->toDefinition($row);
    }

    public function findByName(string $name): ?SupplierModelDefinition
    {
        $row = SupplierModelQuery::create()->findOneByName($name);

        return null === $row ? null : $this->toDefinition($row);
    }

    public function findByProfileId(int $profileId): ?SupplierModelDefinition
    {
        $row = SupplierModelQuery::create()->filterByProfileId($profileId)->findOne();

        return null === $row ? null : $this->toDefinition($row);
    }

    /**
     * @return list<SupplierModelDefinition>
     */
    public function all(): array
    {
        return array_map($this->toDefinition(...), SupplierModelQuery::create()->orderByName()->find()->getData());
    }

    /**
     * A model is in use while a writing run, an analysis run or the preparation of a simulation or an import of one of
     * its deposits waits or runs with a worker still
     * beating (a run that says it runs and has not beaten for too long lost its worker and holds nothing), or while an
     * import started from one of its deposits, or with its import profile, waits or runs.
     */
    private function isInUse(int $id, ?int $profileId): bool
    {
        $writingLimit = WritingRunRepository::staleLimit();
        $analysisLimit = AnalysisRunRepository::staleLimit();
        $featureLimit = FeatureRunRepository::staleLimit();
        $statement = Propel::getConnection()->prepare(
            'SELECT'
            .' EXISTS(SELECT 1 FROM `catalog_assistant_writing_run` WHERE `supplier_model_id` = :model'
            .' AND (`status` = :queued OR (`status` = :running AND `heartbeat_at` IS NOT NULL AND `heartbeat_at` >= :writing_limit)))'
            .' OR EXISTS(SELECT 1 FROM `catalog_assistant_analysis_run` AS `analysis`'
            .' INNER JOIN `catalog_assistant_deposit` AS `deposit` ON `deposit`.`id` = `analysis`.`deposit_id`'
            .' WHERE `deposit`.`supplier_model_id` = :model'
            .' AND (`analysis`.`status` = :queued OR (`analysis`.`status` = :running AND `analysis`.`heartbeat_at` IS NOT NULL AND `analysis`.`heartbeat_at` >= :analysis_limit)))'
            .' OR EXISTS(SELECT 1 FROM `catalog_assistant_import_run` AS `preparation`'
            .' INNER JOIN `catalog_assistant_deposit` AS `deposit` ON `deposit`.`id` = `preparation`.`deposit_id`'
            .' WHERE `deposit`.`supplier_model_id` = :model'
            .' AND (`preparation`.`status` = :queued OR (`preparation`.`status` = :running AND `preparation`.`heartbeat_at` IS NOT NULL AND `preparation`.`heartbeat_at` >= :preparation_limit)))'
            .' OR EXISTS(SELECT 1 FROM `catalog_assistant_feature_run` WHERE `supplier_model_id` = :model'
            .' AND (`status` = :queued OR (`status` = :running AND `heartbeat_at` IS NOT NULL AND `heartbeat_at` >= :feature_limit)))'
            .' OR EXISTS(SELECT 1 FROM `catalog_assistant_deposit` AS `deposit`'
            .' INNER JOIN `csv_importer_job` AS `job` ON `job`.`id` = `deposit`.`import_job_id`'
            .' WHERE `deposit`.`supplier_model_id` = :model AND `job`.`status` IN (:queued, :running))'
            .' OR EXISTS(SELECT 1 FROM `csv_importer_job` AS `profile_job`'
            .' WHERE `profile_job`.`profile_id` = :profile AND `profile_job`.`status` IN (:queued, :running))',
        );
        $statement->execute([
            'model' => $id,
            'profile' => $profileId,
            'queued' => WritingStatus::Queued->value,
            'running' => WritingStatus::Running->value,
            'writing_limit' => $writingLimit,
            'analysis_limit' => $analysisLimit,
            'feature_limit' => $featureLimit,
            'preparation_limit' => ImportRunRepository::staleLimit(),
        ]);

        return 1 === (int) $statement->fetchColumn();
    }

    /**
     * Only the profile no other model points at: a model never shares its profile, the check keeps a hand-made link safe.
     */
    private function deleteProfile(ConnectionInterface $connection, ?int $profileId): void
    {
        if (null === $profileId || SupplierModelQuery::create()->filterByProfileId($profileId)->exists($connection)) {
            return;
        }

        CsvImporterProfileQuery::create()->filterById($profileId)->delete($connection);
        CsvImporterProfileTableMap::clearInstancePool();
        CsvImporterJobTableMap::clearInstancePool();
    }

    private function toDefinition(SupplierModel $row): SupplierModelDefinition
    {
        $settings = null === $row->getSettings() || '' === $row->getSettings() ? [] : $this->decode($row->getSettings());

        $dictionaries = $this->decode($row->getDictionaries());

        return SupplierModelDefinition::fromArray($settings + [
            'name' => $row->getName(),
            'version' => $row->getVersion(),
            'recognition' => ['headers' => $this->decode($row->getHeaders())],
            'joinKey' => $row->getJoinKey(),
            'decimalSeparator' => $row->getDecimalSeparator(),
            'files' => $this->decode($row->getFiles()),
            'dictionaries' => $dictionaries,
            'unmatched' => $dictionaries['unmatched'] ?? [],
            'instruction' => (string) $row->getInstruction(),
            'profile' => $this->decode($row->getProfile()),
        ], $row->getId(), $row->getProfileId());
    }

    private function encode(array $value): string
    {
        return json_encode($value, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_PRESERVE_ZERO_FRACTION);
    }

    private function decode(string $json): array
    {
        return json_decode($json, true, 32, \JSON_THROW_ON_ERROR);
    }
}
