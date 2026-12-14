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
use CatalogAssistant\Fingerprint\FingerprintRepository;
use CatalogAssistant\Sheet\SheetStateRepository;
use CatalogAssistant\Sheet\SheetStatus;
use CsvImporter\Event\FieldWriteEvent;
use CsvImporter\Event\RowWrittenEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Model\Map\ProductTableMap;
use Thelia\Model\ProductQuery;

/**
 * Respects what was corrected by hand. After each row the import wrote, the fingerprint of every guarded value
 * is kept; before the next import overwrites one, the value in the database is compared with its fingerprint:
 * a different value was edited since, and the field is left alone.
 */
final readonly class ManualEditGuard implements EventSubscriberInterface
{
    public const GUARDED_FIELDS = ['title', 'chapo', 'description', 'meta_title', 'meta_description', 'meta_keywords', 'feature', 'category'];
    public const REFUSAL = 'manually edited';

    public function __construct(
        private FingerprintRepository $fingerprints,
        private SheetStateRepository $sheets,
        private ImportedModelLookup $imports,
        private EventDispatcherInterface $dispatcher,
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
        if (!\in_array($event->field, self::GUARDED_FIELDS, true) || null === $this->imports->modelOfJob($event->jobId)) {
            return;
        }

        $fingerprint = $this->fingerprints->find($event->productId, $event->productSaleElementsId, $event->field, $event->name, $event->locale);

        if (null !== $fingerprint && !hash_equals($fingerprint, $this->fingerprints->hashOf($event->storedValue))) {
            $event->refuse(self::REFUSAL);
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
            $this->sheets->set($event->productId, SheetStatus::Imported, null, $modelId);
            ProductQuery::create()->filterById($event->productId)->update(['Visible' => 0]);
            ProductTableMap::clearInstancePool();
        }
    }
}
