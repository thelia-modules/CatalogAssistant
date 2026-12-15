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

namespace CatalogAssistant\Writing;

use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CatalogAssistant\Supplier\WritingMode;

/**
 * Sheets waiting x languages x the mean cost of a sheet in a language, measured on the last calls of the model. The
 * writing and the translation have their own mean once the model has called both; a kind never called takes the
 * mean of all the calls.
 *
 * A model that never called the AI has nothing to measure: the cost is then estimated, without any call, from the
 * characters of the data of a sample of the waiting sheets (four characters a token) and the prices of the AI model
 * assigned to each usage, and marked as estimated. The answer is taken as long as the data: a fixed number of tokens
 * a sheet and a fixed envelope a call, stated below.
 */
final readonly class WritingEstimator
{
    public const CHARACTERS_PER_TOKEN = 4;
    public const ANSWER_TOKENS_PER_SHEET = 400;
    public const ENVELOPE_TOKENS_PER_CALL = 500;
    private const SAMPLE_SIZE = 30;

    public function __construct(
        private SupplierModelRepository $models,
        private WritingSheetRepository $sheets,
        private WritingCostRepository $costs,
        private UsagePriceReader $prices,
    ) {
    }

    /**
     * @param list<string> $extraLocales
     */
    public function estimate(int $supplierModelId, array $extraLocales): WritingEstimate
    {
        $model = $this->models->find($supplierModelId) ?? throw new WritingRefused('This supplier model does not exist.');
        $waiting = $this->sheets->waitingFor($supplierModelId);
        $sheets = \count($waiting);
        $mode = $model->writing->mode;
        $writingUnits = WritingMode::Rewrite === $mode ? 1 : 0;
        $translationUnits = \count($extraLocales) + (WritingMode::Translate === $mode ? 1 : 0);

        $calls = (WritingMode::Verbatim === $mode ? 0 : (int) ceil($sheets / WritingRunner::WRITING_BATCH_SIZE))
            + \count($extraLocales) * self::translationCalls($sheets);

        $cost = $this->cost($supplierModelId, $sheets, $writingUnits, $translationUnits);

        if (null === $cost) {
            $cost = $this->estimatedCost($model, $waiting, $extraLocales);

            return new WritingEstimate($sheets, 1 + \count($extraLocales), $calls, $cost, null !== $cost);
        }

        return new WritingEstimate($sheets, 1 + \count($extraLocales), $calls, $cost);
    }

    /**
     * @param list<int>    $waiting
     * @param list<string> $extraLocales
     */
    private function estimatedCost(SupplierModelDefinition $model, array $waiting, array $extraLocales): ?string
    {
        $sheets = \count($waiting);
        $writingPrice = WritingMode::Verbatim === $model->writing->mode ? null : $this->prices->of(WritingMode::Rewrite === $model->writing->mode ? SheetAuthor::class : SheetTranslator::class);
        $translationPrice = [] === $extraLocales ? null : $this->prices->of(SheetTranslator::class);

        if ((WritingMode::Verbatim !== $model->writing->mode && null === $writingPrice) || ([] !== $extraLocales && null === $translationPrice)) {
            return null;
        }

        $sampleIds = \array_slice($waiting, 0, self::SAMPLE_SIZE);
        $characters = 0;

        foreach ($this->sheets->sourcesOf($sampleIds) as $source) {
            $characters += $source->contentLength();
        }

        $dataTokens = [] === $sampleIds ? 0 : (int) ceil($sheets * ($characters / \count($sampleIds)) / self::CHARACTERS_PER_TOKEN);
        $styleTokens = (int) ceil((mb_strlen($model->instruction) + array_sum(array_map('mb_strlen', $model->writing->examples))) / self::CHARACTERS_PER_TOKEN);
        $answerTokens = $sheets * self::ANSWER_TOKENS_PER_SHEET;
        $total = '0';

        if (null !== $writingPrice) {
            $rewrite = WritingMode::Rewrite === $model->writing->mode;
            $calls = (int) ceil($sheets / WritingRunner::WRITING_BATCH_SIZE);
            $input = $dataTokens + $calls * (self::ENVELOPE_TOKENS_PER_CALL + ($rewrite ? $styleTokens : 0));
            $total = bcadd($total, $this->priced($writingPrice, $input, $answerTokens), 10);
        }

        if (null !== $translationPrice && [] !== $extraLocales) {
            $calls = self::translationCalls($sheets);
            $input = $answerTokens + $calls * self::ENVELOPE_TOKENS_PER_CALL;
            $total = bcadd($total, bcmul((string) \count($extraLocales), $this->priced($translationPrice, $input, $answerTokens), 10), 10);
        }

        return bcadd($total, '0.0000005', 6);
    }

    /**
     * @param array{input: string, output: string} $price per million tokens
     */
    private function priced(array $price, int $inputTokens, int $outputTokens): string
    {
        return bcdiv(bcadd(bcmul((string) $inputTokens, $price['input'], 10), bcmul((string) $outputTokens, $price['output'], 10), 10), '1000000', 10);
    }

    private function cost(int $supplierModelId, int $sheets, int $writingUnits, int $translationUnits): ?string
    {
        if (0 === $sheets || 0 === $writingUnits + $translationUnits) {
            return '0.000000';
        }

        $all = $this->costs->averagePerUnit($supplierModelId);
        $writing = $this->costs->averagePerUnit($supplierModelId, WritingCostRepository::WRITING) ?? $all;
        $translation = $this->costs->averagePerUnit($supplierModelId, WritingCostRepository::TRANSLATION) ?? $all;

        if ((0 < $writingUnits && null === $writing) || (0 < $translationUnits && null === $translation)) {
            return null;
        }

        $total = bcadd(
            bcmul((string) ($sheets * $writingUnits), $writing ?? '0', 10),
            bcmul((string) ($sheets * $translationUnits), $translation ?? '0', 10),
            10,
        );

        return bcadd($total, '0.0000005', 6);
    }

    /**
     * Each batch of the writing is translated on its own, so a language costs one call per translation batch of
     * each writing batch, never one per translation batch of all the sheets.
     */
    private static function translationCalls(int $sheets): int
    {
        $full = intdiv($sheets, WritingRunner::WRITING_BATCH_SIZE);
        $rest = $sheets % WritingRunner::WRITING_BATCH_SIZE;
        $perFullBatch = (int) ceil(WritingRunner::WRITING_BATCH_SIZE / WritingRunner::TRANSLATION_BATCH_SIZE);

        return $full * $perFullBatch + (int) ceil($rest / WritingRunner::TRANSLATION_BATCH_SIZE);
    }
}
