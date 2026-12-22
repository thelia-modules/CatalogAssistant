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

use CatalogAssistant\Ai\AiCallFailed;
use CatalogAssistant\Ai\AiFailureReason;
use CatalogAssistant\Model\WritingItem;
use CatalogAssistant\Model\WritingRun;
use CatalogAssistant\Sheet\SheetStateRepository;
use CatalogAssistant\Sheet\SheetStatus;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CatalogAssistant\Supplier\WritingMode;

/**
 * Writes the texts of the sheets of a run, a few sheets at a time: the default language first, written by the AI,
 * translated from the file or taken from the file as the model says, then each language chosen at the launch. What is
 * written stays written whatever happens next. A refusal that a later try can change (budget, rate limit, provider
 * down) pauses the run; any other refusal stops it with the reason. An answer the AI gets wrong twice for some sheets
 * of a batch keeps the sheets it got right, asks again for each wrong one alone, and sends to review the ones that
 * fail again; the run goes on. The run has an owner: the worker beats before each call of the AI, and a worker whose run was taken by another one
 * stops at its next beat, its next progress write or its next cost, writing nothing more. A run whose worker died can be taken again.
 */
final readonly class WritingRunner
{
    public const WRITING_BATCH_SIZE = 5;
    public const TRANSLATION_BATCH_SIZE = 8;
    public const UNEXPECTED_ERROR = 'The writing stopped on an unexpected error. Try again, and tell the person who looks after the shop if it lasts.';
    public const MISSING_DATA = 'The file gives no data to write this sheet from.';

    public function __construct(
        private SupplierModelRepository $models,
        private WritingRunRepository $runs,
        private WritingSheetRepository $sheets,
        private SheetAuthor $author,
        private SheetTranslator $translator,
        private ProductTextWriter $writer,
        private SheetOutput $output,
        private WritingCostRepository $costs,
        private SheetStateRepository $states,
        private ShopLanguages $languages,
        private int $writingBatchSize = self::WRITING_BATCH_SIZE,
        private int $translationBatchSize = self::TRANSLATION_BATCH_SIZE,
    ) {
    }

    public function run(int $runId): void
    {
        $run = $this->runs->claim($runId);

        if (null === $run) {
            return;
        }

        try {
            $this->process($run);
        } catch (RunLost) {
            return;
        } catch (AiCallFailed $failure) {
            $this->stop($run, $failure->retryLater ? WritingStatus::Paused : WritingStatus::Failed, $failure->getMessage());

            return;
        } catch (\Throwable $exception) {
            $this->stop($run, WritingStatus::Failed, self::UNEXPECTED_ERROR);

            throw $exception;
        }

        $this->stop($run, WritingStatus::Done);
    }

    /**
     * A worker that lost its run has no status to write: the run is the new worker's.
     */
    private function stop(WritingRun $run, WritingStatus $status, ?string $message = null): void
    {
        try {
            $this->runs->stop($run, $status, $message);
        } catch (RunLost) {
        }
    }

    private function process(WritingRun $run): void
    {
        $model = $this->models->find($run->getSupplierModelId());

        if (null === $model) {
            return;
        }

        $extraLocales = $this->runs->localesOf($run);

        foreach (array_chunk($this->runs->pendingItems($run), $this->writingBatchSize) as $items) {
            $this->runs->beat($run);
            $this->writeChunk($run, $model, $items, $extraLocales);
        }
    }

    /**
     * @param list<WritingItem> $items
     * @param list<string>      $extraLocales
     */
    private function writeChunk(WritingRun $run, SupplierModelDefinition $model, array $items, array $extraLocales): void
    {
        $default = $this->languages->defaultLocale();
        $sources = [];
        $fingerprints = [];
        $live = [];

        foreach ($items as $item) {
            // Withdrawn since the run was launched: nothing is paid to write a product taken offline
            if (SheetStatus::Withdrawn === $this->states->statusOf($item->getProductId())) {
                $this->runs->finish($run, $item);

                continue;
            }

            $sheet = $this->sheets->find($item->getProductId());

            if (null === $sheet) {
                $this->review($run, $item, $model, self::MISSING_DATA);

                continue;
            }

            if ($sheet->getWrittenFingerprint() === $sheet->getSourceFingerprint()) {
                $lacking = array_filter($extraLocales, fn (string $locale): bool => [] !== $this->sheets->missingTexts($item->getProductId(), $locale));

                if ([] === $lacking) {
                    $this->finish($run, $item, $model);

                    continue;
                }

                // Written already: only the ticked languages that have no text yet are asked for.
                $this->runs->localeDone($run, $item, $default);

                foreach (array_diff($extraLocales, $lacking) as $locale) {
                    $this->runs->localeDone($run, $item, $locale);
                }
            }

            $sources[$item->getProductId()] = SheetSource::fromJson($sheet->getSource());
            $fingerprints[$item->getProductId()] = $sheet->getSourceFingerprint();
            $live[$item->getProductId()] = $item;
        }

        $live = $this->writeDefaultLanguage($run, $model, $live, $sources, $default);

        foreach ($extraLocales as $locale) {
            $live = $this->translate($run, $model, $live, $default, $locale);
        }

        $this->runs->beat($run);

        foreach ($live as $productId => $item) {
            $this->finish($run, $item, $model);
            $this->sheets->markWritten($productId, $fingerprints[$productId]);
        }
    }

    /**
     * @param array<int, WritingItem> $live
     * @param array<int, SheetSource> $sources
     *
     * @return array<int, WritingItem> the sheets still going
     */
    private function writeDefaultLanguage(WritingRun $run, SupplierModelDefinition $model, array $live, array $sources, string $default): array
    {
        $needed = array_filter($live, fn (WritingItem $item): bool => !\in_array($default, $this->runs->localesDone($item), true));
        $texts = [];
        $refused = [];

        if (WritingMode::Rewrite === $model->writing->mode) {
            foreach ($needed as $productId => $item) {
                if (null === $sources[$productId]->content($productId)) {
                    $this->review($run, $item, $model, self::MISSING_DATA);
                    unset($needed[$productId], $live[$productId]);
                }
            }

            if ([] === $needed) {
                return $live;
            }

            [$texts, $refused] = $this->obtain(
                $run,
                $model,
                WritingCostRepository::WRITING,
                array_intersect_key($sources, $needed),
                fn (array $batch): AuthoredTexts => $this->author->author($batch, $model, $default, $this->correlationOf($run)),
            );
        } elseif (WritingMode::Translate === $model->writing->mode) {
            $files = [];

            foreach ($needed as $productId => $item) {
                $cleaned = $this->output->verbatim($sources[$productId]->texts);

                if ([] !== $cleaned) {
                    $files[$productId] = $cleaned;
                }
            }

            if ([] !== $files) {
                [$texts, $refused] = $this->obtain(
                    $run,
                    $model,
                    WritingCostRepository::TRANSLATION,
                    $files,
                    fn (array $batch): AuthoredTexts => $this->translator->translate($batch, null, $default, $this->correlationOf($run)),
                );
            }
        } else {
            foreach ($needed as $productId => $item) {
                $texts[$productId] = $this->output->verbatim($sources[$productId]->texts);
            }
        }

        foreach ($refused as $productId => $reason) {
            $this->review($run, $needed[$productId], $model, $reason);
            unset($needed[$productId], $live[$productId]);
        }

        foreach ($needed as $productId => $item) {
            $write = $this->writer->write($productId, $default, $texts[$productId] ?? [], $this->output->verbatim($sources[$productId]->texts));
            $this->afterWrite($run, $item, $model, $default, $write);
            $this->runs->localeDone($run, $item, $default);
        }

        return $live;
    }

    /**
     * @param array<int, WritingItem> $live
     *
     * @return array<int, WritingItem>
     */
    private function translate(WritingRun $run, SupplierModelDefinition $model, array $live, string $default, string $locale): array
    {
        $needed = array_filter($live, fn (WritingItem $item): bool => !\in_array($locale, $this->runs->localesDone($item), true));

        foreach (array_chunk($needed, $this->translationBatchSize, true) as $group) {
            $sourceTexts = [];
            $references = [];

            foreach ($group as $productId => $item) {
                $current = $this->writer->current($productId, $default);

                if ([] === $current) {
                    $this->runs->localeDone($run, $item, $locale);
                } else {
                    $sourceTexts[$productId] = $current;
                    $references[$productId] = $this->writer->importedTexts($productId, $locale);
                }
            }

            if ([] === $sourceTexts) {
                continue;
            }

            [$translated, $refused] = $this->obtain(
                $run,
                $model,
                WritingCostRepository::TRANSLATION,
                $sourceTexts,
                fn (array $batch): AuthoredTexts => $this->translator->translate($batch, $default, $locale, $this->correlationOf($run), $references),
            );

            foreach ($refused as $productId => $reason) {
                $this->review($run, $group[$productId], $model, $reason);
                unset($live[$productId], $sourceTexts[$productId]);
            }

            foreach ($sourceTexts as $productId => $defaultTexts) {
                $retitle = WritingMode::Rewrite === $model->writing->mode && $this->writer->isWrittenByTheModule($productId, $default, SheetTexts::TITLE);
                $write = $this->writer->write($productId, $locale, $translated[$productId] ?? [], [], true, $retitle);
                $this->afterWrite($run, $group[$productId], $model, $locale, $write, $this->leftEmpty($productId, $locale, $write, $defaultTexts));
                $this->runs->localeDone($run, $group[$productId], $locale);
            }
        }

        return $live;
    }

    /**
     * Asks the AI for the texts of several sheets. When the answer is wrong twice for some sheets only, the right ones
     * are kept and each wrong one is asked for again, alone. Everything the calls cost is recorded, failed calls included.
     *
     * @param array<int, mixed>                          $inputs by product id
     * @param callable(array<int, mixed>): AuthoredTexts $call
     *
     * @return array{0: array<int, array<string, string>>, 1: array<int, string>} the texts by product, and the reason of each sheet the AI could not get right
     *
     * @throws AiCallFailed a refusal that is not about the answer
     */
    private function obtain(WritingRun $run, SupplierModelDefinition $model, string $kind, array $inputs, callable $call): array
    {
        $texts = [];
        $refused = [];

        try {
            $authored = $this->ask($run, $call, $inputs);
            $this->spend($run, $model, $kind, \count($inputs), $authored->cost);
            $texts = $this->valuesOf($authored);
        } catch (SheetsRefused $partial) {
            $this->spend($run, $model, $kind, \count($partial->valid->texts), $partial->failure->cost);
            $texts = $this->valuesOf($partial->valid);

            foreach ($partial->faulty as $productId) {
                try {
                    $authored = $this->ask($run, $call, [$productId => $inputs[$productId]]);
                    $this->spend($run, $model, $kind, 1, $authored->cost);
                    $texts += $this->valuesOf($authored);
                } catch (AiCallFailed $failure) {
                    $this->spend($run, $model, $kind, 0, $failure->cost);

                    if (AiFailureReason::InvalidOutput !== $failure->reason) {
                        throw $failure;
                    }

                    $refused[$productId] = $failure->getMessage();
                }
            }
        } catch (AiCallFailed $failure) {
            $this->spend($run, $model, $kind, 0, $failure->cost);

            if (AiFailureReason::InvalidOutput !== $failure->reason) {
                throw $failure;
            }

            $refused = array_fill_keys(array_keys($inputs), $failure->getMessage());
        }

        return [$texts, $refused];
    }

    /**
     * Beats before the call, so that a call that takes long is not taken for a dead worker, and so that a worker that
     * lost its run stops here, before it spends anything.
     *
     * @param array<int, mixed>                          $inputs
     * @param callable(array<int, mixed>): AuthoredTexts $call
     *
     * @throws RunLost
     */
    private function ask(WritingRun $run, callable $call, array $inputs): AuthoredTexts
    {
        $this->runs->beat($run);

        return $call($inputs);
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function valuesOf(AuthoredTexts $authored): array
    {
        return array_map(static fn (SheetTexts $sheetTexts): array => $sheetTexts->values, $authored->texts);
    }

    /**
     * The texts the default language holds and the translation left empty in the language: the sheet is not offered
     * again for them while the text of the default language stays what it was. A text refused by the writer is already
     * remembered with its reason.
     *
     * @param array<string, string> $defaultTexts the texts of the default language the translation started from
     *
     * @return array<string, string> the reason to remember, by field
     */
    private function leftEmpty(int $productId, string $locale, TextWrite $write, array $defaultTexts): array
    {
        $empty = [];

        foreach ($this->sheets->emptyTexts($productId, $locale) as $field) {
            if (!isset($write->kept[$field])) {
                $empty[$field] = WritingSheetRepository::leftEmptyReason($defaultTexts[$field] ?? '');
            }
        }

        return $empty;
    }

    /**
     * @param array<string, string> $remembered what a translation left empty: remembered, but not a reason to review the sheet
     */
    private function afterWrite(WritingRun $run, WritingItem $item, SupplierModelDefinition $model, string $locale, TextWrite $write, array $remembered = []): void
    {
        $this->runs->keep($run, $item, $locale, $write->kept + $remembered);

        if ([] === $write->kept) {
            return;
        }

        $reasons = [];

        foreach ($write->kept as $field => $reason) {
            $reasons[$locale.'.'.$field] = $reason;
        }

        $this->flag($item->getProductId(), $model, $reasons);
    }

    /**
     * The sheet is written: the reason an earlier writing failed no longer holds.
     */
    private function finish(WritingRun $run, WritingItem $item, SupplierModelDefinition $model): void
    {
        $this->runs->finish($run, $item);
        $reasons = $this->states->reasonsOf($item->getProductId());

        if (!isset($reasons['writing']) || SheetStatus::ToReview !== $this->states->statusOf($item->getProductId())) {
            return;
        }

        unset($reasons['writing']);
        $this->states->set($item->getProductId(), [] === $reasons ? SheetStatus::Imported : SheetStatus::ToReview, [] === $reasons ? null : $reasons, $model->id);
    }

    private function review(WritingRun $run, WritingItem $item, SupplierModelDefinition $model, string $reason): void
    {
        $this->runs->review($run, $item, $reason);
        $this->flag($item->getProductId(), $model, ['writing' => $reason]);
    }

    /**
     * A sheet that was already validated or put online keeps its state: the reason stays on the item of the run.
     *
     * @param array<string, string> $reasons
     */
    private function flag(int $productId, SupplierModelDefinition $model, array $reasons): void
    {
        $status = $this->states->statusOf($productId);

        if (null !== $status && SheetStatus::Imported !== $status && SheetStatus::ToReview !== $status) {
            return;
        }

        $this->states->set($productId, SheetStatus::ToReview, $reasons + $this->states->reasonsOf($productId), $model->id);
    }

    private function spend(WritingRun $run, SupplierModelDefinition $model, string $kind, int $units, string $cost): void
    {
        if (0 === $units && 0 === bccomp($cost, '0', 6)) {
            return;
        }

        $this->costs->record((int) $model->id, $kind, $units, $cost);
        $this->runs->addCost($run, $cost);
    }

    private function correlationOf(WritingRun $run): string
    {
        return 'catalog-assistant-writing-'.$run->getId();
    }
}
