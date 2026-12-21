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
 * a sheet and a fixed envelope a call, stated below. A translation also reads, as vocabulary, what the product already
 * holds in the language (at most the length of a reference): that is counted from the texts held, whoever wrote them.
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
        $waiting = $this->sheets->waitingByKind($supplierModelId, $extraLocales);
        $toWrite = $waiting['write'];
        $mode = $model->writing->mode;
        $sheets = \count($toWrite) + \count($waiting['translate']);

        // A sheet already written only pays for the languages it lacks; a sheet to write pays for the writing and every ticked language
        $sheetsByLocale = array_fill_keys($extraLocales, \count($toWrite));
        $idsByLocale = array_fill_keys($extraLocales, $toWrite);

        foreach ($waiting['translate'] as $productId => $locales) {
            foreach ($locales as $locale) {
                ++$sheetsByLocale[$locale];
                $idsByLocale[$locale][] = $productId;
            }
        }

        $writingUnits = WritingMode::Rewrite === $mode ? \count($toWrite) : 0;
        $translationUnits = array_sum($sheetsByLocale) + (WritingMode::Translate === $mode ? \count($toWrite) : 0);

        $calls = (WritingMode::Verbatim === $mode ? 0 : (int) ceil(\count($toWrite) / WritingRunner::WRITING_BATCH_SIZE))
            + array_sum(array_map(static fn (int $count): int => self::translationCalls($count), $sheetsByLocale));

        $cost = $this->cost($supplierModelId, $writingUnits, $translationUnits);

        if (null === $cost) {
            $cost = $this->estimatedCost($model, $toWrite, $sheetsByLocale, $idsByLocale);

            return new WritingEstimate($sheets, 1 + \count($extraLocales), $calls, $cost, null !== $cost);
        }

        return new WritingEstimate($sheets, 1 + \count($extraLocales), $calls, $cost);
    }

    /**
     * @param list<int>                $toWrite
     * @param array<string, int>       $sheetsByLocale the sheets to translate into each ticked language
     * @param array<string, list<int>> $idsByLocale    the same sheets, by product id
     */
    private function estimatedCost(SupplierModelDefinition $model, array $toWrite, array $sheetsByLocale, array $idsByLocale): ?string
    {
        $sheets = \count($toWrite);
        $writingPrice = WritingMode::Verbatim === $model->writing->mode ? null : $this->prices->of(WritingMode::Rewrite === $model->writing->mode ? SheetAuthor::class : SheetTranslator::class);
        $translationPrice = [] === $sheetsByLocale ? null : $this->prices->of(SheetTranslator::class);

        if ((WritingMode::Verbatim !== $model->writing->mode && 0 < $sheets && null === $writingPrice) || ([] !== $sheetsByLocale && null === $translationPrice)) {
            return null;
        }

        $sampleIds = \array_slice($toWrite, 0, self::SAMPLE_SIZE);
        $characters = 0;

        foreach ($this->sheets->sourcesOf($sampleIds) as $source) {
            $characters += $source->contentLength();
        }

        $dataTokens = [] === $sampleIds ? 0 : (int) ceil($sheets * ($characters / \count($sampleIds)) / self::CHARACTERS_PER_TOKEN);
        $styleTokens = (int) ceil((mb_strlen($model->instruction) + array_sum(array_map('mb_strlen', $model->writing->examples))) / self::CHARACTERS_PER_TOKEN);
        $total = '0';

        if (null !== $writingPrice && 0 < $sheets) {
            $rewrite = WritingMode::Rewrite === $model->writing->mode;
            $calls = (int) ceil($sheets / WritingRunner::WRITING_BATCH_SIZE);
            $input = $dataTokens + $calls * (self::ENVELOPE_TOKENS_PER_CALL + ($rewrite ? $styleTokens : 0));
            $total = bcadd($total, $this->priced($writingPrice, $input, $sheets * self::ANSWER_TOKENS_PER_SHEET), 10);
        }

        if (null !== $translationPrice) {
            foreach ($sheetsByLocale as $locale => $count) {
                $answerTokens = $count * self::ANSWER_TOKENS_PER_SHEET;
                $vocabularyTokens = (int) ceil($this->sheets->referenceLength($idsByLocale[$locale] ?? [], (string) $locale) / self::CHARACTERS_PER_TOKEN);
                $input = $answerTokens + $vocabularyTokens + self::translationCalls($count) * self::ENVELOPE_TOKENS_PER_CALL;
                $total = bcadd($total, $this->priced($translationPrice, $input, $answerTokens), 10);
            }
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

    /**
     * @param int $writingUnits     the sheets to write
     * @param int $translationUnits the translations of a sheet into a language
     */
    private function cost(int $supplierModelId, int $writingUnits, int $translationUnits): ?string
    {
        if (0 === $writingUnits + $translationUnits) {
            return '0.000000';
        }

        $all = $this->costs->averagePerUnit($supplierModelId);
        $writing = $this->costs->averagePerUnit($supplierModelId, WritingCostRepository::WRITING) ?? $all;
        $translation = $this->costs->averagePerUnit($supplierModelId, WritingCostRepository::TRANSLATION) ?? $all;

        if ((0 < $writingUnits && null === $writing) || (0 < $translationUnits && null === $translation)) {
            return null;
        }

        $total = bcadd(
            bcmul((string) $writingUnits, $writing ?? '0', 10),
            bcmul((string) $translationUnits, $translation ?? '0', 10),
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
