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

use CatalogAssistant\Model\SupplierModel;
use CatalogAssistant\Model\SupplierModelQuery;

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
            ->setDictionaries($this->encode($definition->dictionaries))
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

    private function toDefinition(SupplierModel $row): SupplierModelDefinition
    {
        $settings = null === $row->getSettings() || '' === $row->getSettings() ? [] : $this->decode($row->getSettings());

        return SupplierModelDefinition::fromArray($settings + [
            'name' => $row->getName(),
            'version' => $row->getVersion(),
            'recognition' => ['headers' => $this->decode($row->getHeaders())],
            'joinKey' => $row->getJoinKey(),
            'decimalSeparator' => $row->getDecimalSeparator(),
            'files' => $this->decode($row->getFiles()),
            'dictionaries' => $this->decode($row->getDictionaries()),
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
