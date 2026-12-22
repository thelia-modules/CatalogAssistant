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

namespace CatalogAssistant\Listener;

use CatalogAssistant\Event\ProductSheetWrittenEvent;
use CatalogAssistant\Fingerprint\FingerprintOrigin;
use CatalogAssistant\Fingerprint\FingerprintRepository;
use CatalogAssistant\Sheet\SheetStateRepository;
use CatalogAssistant\Sheet\SheetStatus;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CatalogAssistant\Writing\HtmlText;
use CatalogAssistant\Writing\SheetTexts;
use CatalogAssistant\Writing\ShopLanguages;
use CatalogAssistant\Writing\TextColumns;
use CatalogAssistant\Writing\WritingSheetRepository;
use CsvImporter\Event\FieldWriteEvent;
use CsvImporter\Event\RowWrittenEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Model\Map\ProductTableMap;
use Thelia\Model\ProductQuery;

/**
 * Respects what was corrected by hand. After each row the import wrote, the fingerprint of every guarded value
 * is kept; before the next import overwrites one, the value in the database is compared with its fingerprint:
 * a different value was edited since, and the field is left alone. A text the assistant wrote is left alone too: the
 * file only gets the field back through a new writing, which the module asks for when the text of the file changed.
 *
 * A field the module never wrote has no fingerprint: what the shop holds in it was typed by someone, or came from
 * elsewhere, and is kept. Only an empty one is filled from the file, and its fingerprint then lets it follow the file.
 * A value the file gives as the shop already holds it is not announced by the import, so nothing is learned from it:
 * the field is kept when the file changes.
 */
final readonly class ManualEditGuard implements EventSubscriberInterface
{
    public const GUARDED_FIELDS = ['title', 'chapo', 'description', 'meta_title', 'meta_description', 'meta_keywords', 'feature', 'category', 'brand', 'template'];
    public const REFUSAL = 'manually edited';
    public const WRITTEN_BY_THE_ASSISTANT = 'written by the assistant';
    public const ALREADY_FILLED = 'already filled in the shop';

    /** The fields whose value is HTML: an editor leaves an empty paragraph in a field emptied by hand */
    private const HTML_FIELDS = ['chapo', 'description'];

    public function __construct(
        private FingerprintRepository $fingerprints,
        private SheetStateRepository $sheets,
        private ImportedModelLookup $imports,
        private EventDispatcherInterface $dispatcher,
        private WritingSheetRepository $writingSheets,
        private SupplierModelRepository $models,
        private ShopLanguages $languages,
        private TextColumns $textColumns,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            RowWrittenEvent::class => 'onRowWritten',
            FieldWriteEvent::class => 'onFieldWrite',
        ];
    }

    public function onFieldWrite(FieldWriteEvent $event): void
    {
        $modelId = \in_array($event->field, self::GUARDED_FIELDS, true) ? $this->imports->modelOfJob($event->jobId) : null;

        if (null === $modelId) {
            return;
        }

        $fingerprint = $this->fingerprints->find($event->productId, $event->productSaleElementsId, $event->field, $event->name, $event->locale);

        $refusal = null;

        if (null !== $fingerprint && !hash_equals($fingerprint, $this->fingerprints->hashOf($event->storedValue))) {
            $refusal = self::REFUSAL;
        } elseif (FingerprintOrigin::Writing === $this->fingerprints->originOf($event->productId, $event->productSaleElementsId, $event->field, $event->name, $event->locale)) {
            $refusal = self::WRITTEN_BY_THE_ASSISTANT;
        } elseif (null === $fingerprint && $this->isFilled($event->field, $event->storedValue) && !$this->imports->wasCreatedBy($event->productId, $event->jobId)) {
            $refusal = self::ALREADY_FILLED;
        }

        if (null === $refusal) {
            return;
        }

        if (self::WRITTEN_BY_THE_ASSISTANT === $refusal) {
            $event->keep($refusal);
        } else {
            $event->refuse($refusal);
        }

        // Following the file needs what it last said, which only a fingerprint keeps: a field the module never wrote has none.
        if (self::ALREADY_FILLED !== $refusal && !$event->dryRun && \in_array($event->field, SheetTexts::FIELDS, true)) {
            $this->followTheFile($event, $modelId);
        }
    }

    private function isFilled(string $field, ?string $value): bool
    {
        if (null === $value) {
            return false;
        }

        return \in_array($field, self::HTML_FIELDS, true) ? !HtmlText::isBlank($value) : '' !== trim($value);
    }

    /**
     * The row of the file may change nothing else than a text the import leaves alone (written by the assistant, or
     * corrected by hand): the import then counts the row as unchanged and announces nothing. The new text of the file
     * is handed to the sheet here, so that the other texts of the sheet are written again from it.
     */
    private function followTheFile(FieldWriteEvent $event, int $modelId): void
    {
        $source = $this->fingerprints->sourceOf($event->productId, $event->productSaleElementsId, $event->field, $event->name, $event->locale);

        if (null !== $source && hash_equals($source, $this->fingerprints->hashOf($event->newValue))) {
            return;
        }

        $this->fingerprints->noteSource($event->productId, $event->productSaleElementsId, $event->field, $event->name, $event->locale, $event->newValue);

        if (($event->locale ?? $this->languages->defaultLocale()) !== $this->languages->defaultLocale()) {
            return;
        }

        $profile = $this->models->find($modelId)?->profile ?? [];
        $header = $this->textColumns->headerOf($profile, $event->field, $this->languages->defaultLocale());

        if (null !== $header) {
            $this->writingSheets->refreshText($event->productId, $header, $event->field, (string) $event->newValue);
        }
    }

    public function onRowWritten(RowWrittenEvent $event): void
    {
        $modelId = $this->imports->modelOfProfile($event->profileId, $event->jobId);

        if (null === $modelId) {
            return;
        }

        // The project's own subscribers run first: if one raises, the row is rolled back and nothing of the module
        // was written, whatever the transaction around the dispatch.
        $this->dispatcher->dispatch(new ProductSheetWrittenEvent($event->productId, $event->productSaleElementsId, $event->productCreated, $event->cells, $modelId));

        foreach ($event->writtenFields as $written) {
            if (\in_array($written['field'], self::GUARDED_FIELDS, true)) {
                $this->fingerprints->record($event->productId, null, $written['field'], $written['name'] ?? null, $written['locale'] ?? null, $written['value'] ?? null);
            }
        }

        if ($event->productCreated) {
            $this->imports->noteCreated($event->productId, $event->jobId);
            $this->sheets->set($event->productId, SheetStatus::Imported, null, $modelId);
            $this->sheets->noteOrigin($event->productId, $modelId);
            ProductQuery::create()->filterById($event->productId)->update(['Visible' => 0]);
            ProductTableMap::clearInstancePool();
        }
    }
}
