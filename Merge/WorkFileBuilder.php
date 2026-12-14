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

namespace CatalogAssistant\Merge;

use CatalogAssistant\Recognition\SupplierRecognizer;
use CatalogAssistant\Supplier\InvalidSupplierModel;
use CatalogAssistant\Supplier\SupplierModelDefinition;

/**
 * From the files of a deposit to the work file: the one table the profile of the supplier model reads.
 */
final readonly class WorkFileBuilder
{
    public function __construct(
        private DepositMerger $merger,
        private WorkTable $table,
        private WorkFileStore $store,
    ) {
    }

    /**
     * @param list<string>                                         $paths   the files of the deposit
     * @param array<string, \Closure(array<string, string>): bool> $filters by role of file: false leaves the row out
     */
    public function build(SupplierModelDefinition $model, array $paths, array $filters = []): BuiltDeposit
    {
        $sources = [];

        foreach ($model->files as $definition) {
            $matching = array_values(array_filter($paths, static fn (string $path): bool => null === $definition->pattern || SupplierRecognizer::matches($definition->pattern, $path)));

            if ([] === $matching) {
                throw new InvalidSupplierModel(\sprintf('No file of the deposit matches "%s"', (string) $definition->pattern));
            }

            foreach ($matching as $path) {
                $sources[] = new DepositSource($path, $definition, $filters[$definition->role] ?? null);
            }
        }

        $batch = $this->table->newBatch();

        try {
            $report = $this->merger->merge($batch, $model->joinKey, $sources, $model->decimalSeparator);
            $path = $this->store->pathFor($batch);
            $exported = $this->table->export($batch, $path, $report->columns, $model->joinKey);
        } finally {
            $this->table->purge($batch);
        }

        return new BuiltDeposit($path, $report, $exported['articles'], $exported['withoutRequiredColumn']);
    }
}
