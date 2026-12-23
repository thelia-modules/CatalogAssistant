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

namespace CatalogAssistant\Analysis;

use CatalogAssistant\Listener\ImportedModelLookup;
use CatalogAssistant\Sheet\SheetStateRepository;
use CatalogAssistant\Sheet\SheetStatus;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CsvImporter\Event\RowWrittenEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * A line of an import of a supplier model that holds a value passed without the merchant's answer (or comes from a file
 * whose analysis was not confirmed) makes its sheet "to review", with the reason. It runs after the guard of manual
 * edits, which gives a new sheet the state "imported": the later state wins.
 */
final class ReviewMarker implements EventSubscriberInterface, ResetInterface
{
    /** Lower than the default priority of the guard of manual edits. */
    public const PRIORITY = -10;

    /** @var array<int, list<array{column: string, value: ?string, reason: string}>> */
    private array $marks = [];

    /** @var array<int, SupplierModelDefinition|null> */
    private array $models = [];

    private ?int $currentJobId = null;

    public function __construct(
        private readonly ReviewMarkRepository $repository,
        private readonly ImportedModelLookup $imports,
        private readonly SheetStateRepository $sheets,
        private readonly SupplierModelRepository $supplierModels,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [RowWrittenEvent::class => ['onRowWritten', self::PRIORITY]];
    }

    public function onRowWritten(RowWrittenEvent $event): void
    {
        $modelId = $this->imports->modelOfProfile($event->profileId, $event->jobId);

        if (null === $modelId) {
            return;
        }

        if ($event->jobId !== $this->currentJobId) {
            $this->reset();
            $this->currentJobId = $event->jobId;
        }

        $marks = $this->marks[$modelId] ??= $this->repository->forModel($modelId);
        $reasons = [];

        foreach ($marks as $mark) {
            if (ReviewMarkRepository::EVERY_LINE === $mark['column'] || $this->valueOf($modelId, $mark['column'], $event->cells) === $mark['value']) {
                $reasons[$mark['column']] = $mark['reason'];
            }
        }

        if ([] === $reasons) {
            return;
        }

        $status = $this->sheets->statusOf($event->productId);

        if (\in_array($status, [SheetStatus::Validated, SheetStatus::Online], true)) {
            return;
        }

        // A withdrawn product stays withdrawn until the import is over: the reasons wait with it
        $next = SheetStatus::Withdrawn === $status ? SheetStatus::Withdrawn : SheetStatus::ToReview;
        $this->sheets->set($event->productId, $next, $this->sheets->reasonsOf($event->productId) + $reasons, $modelId);
    }

    /**
     * @param array<string, string> $cells
     */
    private function valueOf(int $modelId, string $column, array $cells): string
    {
        if (ReviewMarkRepository::PARENT_REFERENCE !== $column) {
            return ReviewMarkRepository::keyOf((string) ($cells[$column] ?? ''));
        }

        $model = \array_key_exists($modelId, $this->models) ? $this->models[$modelId] : ($this->models[$modelId] = $this->supplierModels->find($modelId));

        return null === $model ? '' : ReviewMarkRepository::keyOf(ProfileRows::productReferenceOf($model, $cells));
    }

    public function reset(): void
    {
        $this->models = [];
        $this->marks = [];
        $this->currentJobId = null;
    }
}
