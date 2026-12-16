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

        $best = 0.0;

        $twoLines = 2 === ($model->files[0]->headerLines ?? 1);

        foreach ($files as $file) {
            $headers = $twoLines && null !== $file->twoLineHeaders ? $file->twoLineHeaders : $file->headers;
            $best = max($best, $this->similarity($model->headers, $this->normalizer->normalizeAll($headers)));
        }

        return $best;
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
        return fnmatch(mb_strtolower($pattern), mb_strtolower(basename(str_replace('\\', '/', $fileName))));
    }
}
