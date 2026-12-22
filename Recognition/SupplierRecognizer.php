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

namespace CatalogAssistant\Recognition;

use CatalogAssistant\Supplier\SupplierModelDefinition;

/**
 * Finds the supplier model of a deposit. The headers of a model are compared with those of the
 * files as sets (Jaccard similarity), so a column added or dropped by the supplier does not lose the model.
 * A model that names file patterns is considered only when every pattern matches a file of the deposit.
 */
final readonly class SupplierRecognizer
{
    public const DEFAULT_THRESHOLD = 0.8;
    public const AMBIGUITY_GAP = 0.05;

    /** Between the patterns of a definition that stands for a group of files: no file name holds it. */
    public const PATTERN_SEPARATOR = '/';

    public function __construct(private HeaderNormalizer $normalizer = new HeaderNormalizer())
    {
    }

    /**
     * @param list<SupplierModelDefinition> $models
     * @param list<DepositFile>             $files
     */
    public function recognize(array $models, array $files, float $threshold = self::DEFAULT_THRESHOLD): Recognition
    {
        $candidates = [];

        foreach ($models as $model) {
            $score = $this->scoreOf($model, $files);

            if (null !== $score && $score >= $threshold) {
                $candidates[] = new RecognitionCandidate($model->id, $model->name, $score);
            }
        }

        usort($candidates, static fn (RecognitionCandidate $left, RecognitionCandidate $right): int => $right->score <=> $left->score ?: strcmp($left->modelName, $right->modelName));

        if ([] === $candidates) {
            return new Recognition(RecognitionStatus::Unknown, []);
        }

        if (isset($candidates[1]) && round($candidates[0]->score - $candidates[1]->score, 6) < self::AMBIGUITY_GAP) {
            return new Recognition(RecognitionStatus::Ambiguous, [$candidates[0], $candidates[1]]);
        }

        return new Recognition(RecognitionStatus::Recognized, [$candidates[0]]);
    }

    /**
     * @param array<string> $left
     * @param array<string> $right
     */
    public function similarity(array $left, array $right): float
    {
        $left = array_unique($left);
        $right = array_unique($right);
        $union = \count(array_unique([...$left, ...$right]));

        return 0 === $union ? 0.0 : \count(array_intersect($left, $right)) / $union;
    }

    /**
     * @param list<DepositFile> $files
     */
    private function scoreOf(SupplierModelDefinition $model, array $files): ?float
    {
        foreach ($model->filePatterns() as $pattern) {
            if (!$this->anyFileMatches($pattern, $files)) {
                return null;
            }
        }

        if ([] === $model->headers) {
            return [] === $model->filePatterns() ? null : 1.0;
        }

        if ($this->standsForAGroup($model)) {
            return $this->scoreOfTheGroup($model, $files);
        }

        $best = 0.0;

        foreach ($files as $file) {
            $best = max($best, $this->similarity($model->headers, $this->headersOf($model, $file)));
        }

        return $best;
    }

    /**
     * Whether the main file of the model stands for a group of files, one per family of products for instance.
     */
    public function standsForAGroup(SupplierModelDefinition $model): bool
    {
        return null !== ($model->files[0]->seenColumns ?? null);
    }

    /**
     * Whether the files would be recognised as the group the main definition of the model stands for. False for a
     * model whose main definition is not a group.
     *
     * @param list<DepositFile> $files
     */
    public function holdsTheGroup(SupplierModelDefinition $model, array $files, float $threshold = self::DEFAULT_THRESHOLD): bool
    {
        return $this->standsForAGroup($model) && ($this->scoreOf($model, $files) ?? 0.0) >= $threshold;
    }

    /**
     * The columns every file of a group holds are too few to tell a supplier: any file of another one may hold them.
     * So each file the pattern takes is also compared with the columns the group was seen with, and scores the lower
     * of the share of the common columns it holds and the share of its own columns the group knows. The mean over the
     * files lets one family drop a column, or bring new ones, without losing the whole deposit.
     *
     * @param list<DepositFile> $files
     */
    private function scoreOfTheGroup(SupplierModelDefinition $model, array $files): float
    {
        $main = $model->files[0];
        $scores = [];

        foreach ($files as $file) {
            if (null !== $main->pattern && !self::matches($main->pattern, $file->name)) {
                continue;
            }

            $headers = $this->headersOf($model, $file);
            $scores[] = [] === $headers ? 0.0 : min(
                \count(array_intersect($model->headers, $headers)) / \count($model->headers),
                \count(array_intersect($headers, $main->seenColumns ?? [])) / \count($headers),
            );
        }

        return [] === $scores ? 0.0 : array_sum($scores) / \count($scores);
    }

    /**
     * @return list<string> the normalised headers of a file, read with as many header lines as the main file of the model
     */
    private function headersOf(SupplierModelDefinition $model, DepositFile $file): array
    {
        $twoLines = 2 === ($model->files[0]->headerLines ?? 1);

        return $this->normalizer->normalizeAll($twoLines && null !== $file->twoLineHeaders ? $file->twoLineHeaders : $file->headers);
    }

    /**
     * @param list<DepositFile> $files
     */
    private function anyFileMatches(string $pattern, array $files): bool
    {
        foreach ($files as $file) {
            if (self::matches($pattern, $file->name)) {
                return true;
            }
        }

        return false;
    }

    public static function matches(string $pattern, string $fileName): bool
    {
        $name = mb_strtolower(basename(str_replace('\\', '/', $fileName)));

        foreach (explode(self::PATTERN_SEPARATOR, mb_strtolower($pattern)) as $alternative) {
            if ('' !== $alternative && fnmatch($alternative, $name)) {
                return true;
            }
        }

        return false;
    }
}
