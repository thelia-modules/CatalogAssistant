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

use CatalogAssistant\Analysis\DepositInput;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * The files a merchant dropped for one supplier, kept until they are imported or purged.
 */
#[Exclude]
final readonly class Deposit
{
    /**
     * @param list<DepositedFile> $files
     * @param bool                $importStarting     an import claimed the deposit and has not recorded its job yet
     * @param list<string>        $categoryExclusions names of shop categories the merchant keeps out of the analysis of a new supplier
     */
    public function __construct(
        public int $id,
        public ?int $supplierModelId,
        public ?string $modelName,
        public array $files,
        public ?int $simulationJobId,
        public ?int $importJobId,
        public \DateTimeImmutable $createdAt,
        public ?string $simulationFingerprint = null,
        public ?\DateTimeImmutable $simulatedAt = null,
        public ?int $adminId = null,
        public bool $importStarting = false,
        public ?\DateTimeImmutable $updatedAt = null,
        public array $categoryExclusions = [],
    ) {
    }

    /**
     * @return list<DepositInput> the files under the name the merchant gave them
     */
    public function inputs(): array
    {
        return array_map(static fn (DepositedFile $file): DepositInput => new DepositInput($file->path, $file->name), $this->files);
    }

    /**
     * @return list<string>
     */
    public function paths(): array
    {
        return array_map(static fn (DepositedFile $file): string => $file->path, $this->files);
    }
}
