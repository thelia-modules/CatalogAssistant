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

use CatalogAssistant\Event\ProductSheetWrittenEvent;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CsvImporter\Profile\ProfileRepository;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Keeps, for each sheet an import of a model writes, what the file says about it: the columns the profile maps to a
 * field of the product, those a rule produced for a mapped field included, and nothing else. The profile read is the one
 * the import runs, generated from the model, so the category column the module adds for a file that has no family
 * column is read too: a change of category asks for a new text, and the AI is told the category. A column the profile does
 * not map (a date of update, a stock level of the supplier) changes nothing the texts are written from. It only
 * records: the texts are written later, by a run, never inside the transaction of a row of the import.
 */
final class SheetCapture implements EventSubscriberInterface, ResetInterface
{
    /** What a price, a stock level or an image link says never changes a text */
    private const IGNORED_FIELDS = ['reference', 'product_reference', 'price', 'promo_price', 'stock', 'ean', 'image'];
    private const MAXIMUM_CELL_LENGTH = 4000;

    /** The catalogue keeps the weight in kilograms, whatever the header of the file says: the AI reads it under this name */
    public const WEIGHT_HEADER = 'Weight (kg)';

    /** @var array<int, SupplierModelDefinition|null> */
    private array $models = [];

    /** @var array<int, array<string, array{field?: mixed, locale?: mixed}>> */
    private array $columnsOfModel = [];

    public function __construct(
        private readonly SupplierModelRepository $modelRepository,
        private readonly ProfileRepository $profiles,
        private readonly WritingSheetRepository $sheets,
        private readonly ShopLanguages $languages,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [ProductSheetWrittenEvent::class => 'onSheetWritten'];
    }

    public function onSheetWritten(ProductSheetWrittenEvent $event): void
    {
        if (null === $event->supplierModelId) {
            return;
        }

        $model = $this->models[$event->supplierModelId] ??= $this->modelRepository->find($event->supplierModelId);

        if (null === $model) {
            return;
        }

        $columns = $this->columnsOfModel[$event->supplierModelId] ??= $this->columnsOf($model);
        $defaultLocale = $this->languages->defaultLocale();
        $useful = [];
        $texts = [];

        foreach ($columns as $header => $target) {
            $field = \is_array($target) ? ($target['field'] ?? null) : null;

            if (!\is_string($field) || \in_array($field, self::IGNORED_FIELDS, true)) {
                continue;
            }

            $useful[(string) $header] = 'weight' === $field ? self::WEIGHT_HEADER : (string) $header;

            $locale = $target['locale'] ?? null;

            if (\in_array($field, SheetTexts::FIELDS, true) && (null === $locale || $defaultLocale === $locale) && !isset($texts[$field])) {
                $text = trim((string) ($event->cells[$header] ?? ''));

                if ('' !== $text) {
                    $texts[$field] = mb_substr($text, 0, self::MAXIMUM_CELL_LENGTH);
                }
            }
        }

        $cells = [];

        foreach ($event->cells as $header => $value) {
            $value = trim((string) $value);

            if ('' !== $value && isset($useful[(string) $header])) {
                $cells[$useful[(string) $header]] = mb_substr($value, 0, self::MAXIMUM_CELL_LENGTH);
            }
        }

        $this->sheets->capture($event->productId, $model->id ?? $event->supplierModelId, $event->productSaleElementsId, $cells, $texts, $event->created);
    }

    /**
     * The columns of the profile the import of the model runs, with their field and language. The profile of the model
     * itself when no import has generated one yet.
     *
     * @return array<string, array{field?: mixed, locale?: mixed}>
     */
    private function columnsOf(SupplierModelDefinition $model): array
    {
        $generated = null === $model->profileId ? null : $this->profiles->find($model->profileId);

        if (null === $generated) {
            return \is_array($model->profile['columns'] ?? null) ? $model->profile['columns'] : [];
        }

        $columns = [];

        foreach ($generated->mapping->headers() as $header) {
            $target = $generated->mapping->targetOf($header);

            if (null !== $target) {
                $columns[$header] = ['field' => $target->field->value, 'locale' => $target->locale];
            }
        }

        return $columns;
    }

    public function reset(): void
    {
        $this->models = [];
        $this->columnsOfModel = [];
    }
}
