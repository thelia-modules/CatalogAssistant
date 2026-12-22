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

use CatalogAssistant\Deposit\DepositFolders;
use CatalogAssistant\Supplier\SupplierModelDefinition;

/**
 * Keeps the column collisions, the repeated references, the lines of labels left out and the files no file of the model reads, of the last merge of the files of a deposit by a model, in the folder of the deposit in
 * the store (so that they go with the deposit when it is removed; a file kept anywhere else is never written next to),
 * so that a screen can show them without merging again. What is
 * kept is read back only for the same files, as they are now, and the same model: otherwise it describes another merge
 * and is ignored.
 */
final readonly class CollisionStore
{
    public const FILE = 'collisions.json';

    public function __construct(
        private DepositFolders $folders,
    ) {
    }

    /**
     * Removes what the store keeps in the folder of a deposit: the report, and the temporary copy a killed process left.
     */
    public static function remove(string $directory): void
    {
        @unlink($directory.'/'.self::FILE);

        foreach (glob($directory.'/'.self::FILE.'.*.tmp') ?: [] as $leftover) {
            @unlink($leftover);
        }
    }

    /**
     * @param list<string> $paths the files of the deposit, in the order given to the merge
     */
    public function remember(SupplierModelDefinition $model, array $paths, MergeReport $report): void
    {
        $file = $this->fileOf($paths);

        if (null === $file) {
            return;
        }

        $collisions = $report->collisions();
        $repeated = $report->repeatedReferences();
        $labelLines = $report->labelLines();
        $unmatched = $report->unmatchedFiles();

        if ([] === $collisions && [] === $repeated && [] === $labelLines && [] === $unmatched) {
            if (is_file($file)) {
                @unlink($file);
            }

            return;
        }

        $content = json_encode([
            'signature' => $this->signature($model, $paths),
            'collisions' => array_map(static fn (ColumnCollision $collision): array => $collision->toArray(), $collisions),
            'repeatedReferences' => array_map(static fn (RepeatedReferences $references): array => $references->toArray(), $repeated),
            'labelLines' => array_map(static fn (LabelLine $labels): array => $labels->toArray(), $labelLines),
            'unmatchedFiles' => array_map(static fn (string $name): array => ['file' => $name], $unmatched),
        ], \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE);

        $temporary = $file.'.'.bin2hex(random_bytes(4)).'.tmp';

        if (false !== $content && @touch($temporary) && @chmod($temporary, 0o600) && false !== @file_put_contents($temporary, $content) && @rename($temporary, $file)) {
            return;
        }

        @unlink($temporary);
    }

    /**
     * @param list<string> $paths
     *
     * @return list<ColumnCollision> empty when the last merge had none, or when none is known for these files and this model
     */
    public function recall(SupplierModelDefinition $model, array $paths): array
    {
        return array_values(array_map(
            static fn (array $collision): ColumnCollision => ColumnCollision::fromArray($collision),
            $this->entries($model, $paths, 'collisions'),
        ));
    }

    /**
     * @param list<string> $paths
     *
     * @return list<RepeatedReferences> same rule as `recall()`
     */
    public function recallRepeatedReferences(SupplierModelDefinition $model, array $paths): array
    {
        return array_values(array_map(
            static fn (array $references): RepeatedReferences => RepeatedReferences::fromArray($references),
            $this->entries($model, $paths, 'repeatedReferences'),
        ));
    }

    /**
     * @param list<string> $paths
     *
     * @return list<LabelLine> same rule as `recall()`
     */
    public function recallLabelLines(SupplierModelDefinition $model, array $paths): array
    {
        return array_values(array_map(
            static fn (array $labels): LabelLine => LabelLine::fromArray($labels),
            $this->entries($model, $paths, 'labelLines'),
        ));
    }

    /**
     * @param list<string> $paths
     *
     * @return list<string> the names of the files the model did not read; same rule as `recall()`
     */
    public function recallUnmatchedFiles(SupplierModelDefinition $model, array $paths): array
    {
        return array_map(static fn (array $entry): string => (string) ($entry['file'] ?? ''), $this->entries($model, $paths, 'unmatchedFiles'));
    }

    /**
     * @param list<string> $paths
     *
     * @return list<array<string, mixed>>
     */
    private function entries(SupplierModelDefinition $model, array $paths, string $key): array
    {
        $file = $this->fileOf($paths);
        $content = null !== $file && is_file($file) ? @file_get_contents($file) : false;
        $data = false === $content ? null : json_decode($content, true);

        if (!\is_array($data) || ($data['signature'] ?? null) !== $this->signature($model, $paths)) {
            return [];
        }

        return \is_array($data[$key] ?? null) ? array_values(array_filter($data[$key], \is_array(...))) : [];
    }

    /**
     * @param list<string> $paths
     *
     * @return string|null null when the files are in no folder of the store, or in several: nothing is kept for them
     */
    private function fileOf(array $paths): ?string
    {
        $directories = array_values(array_unique(array_filter(array_map($this->folders->ownDirectoryOf(...), $paths))));

        return 1 === \count($directories) && is_dir($directories[0]) ? $directories[0].'/'.self::FILE : null;
    }

    /**
     * @param list<string> $paths
     */
    private function signature(SupplierModelDefinition $model, array $paths): string
    {
        $files = [];

        foreach ($paths as $path) {
            $files[] = [$path, is_file($path) ? filesize($path) : null, is_file($path) ? filemtime($path) : null];
        }

        return hash('sha256', json_encode([$files, $model->toArray()], \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_PRESERVE_ZERO_FRACTION | \JSON_THROW_ON_ERROR));
    }
}
