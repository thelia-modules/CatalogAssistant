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

namespace CatalogAssistant\Admin\Presenter;

use CatalogAssistant\Absence\AbsenceApplier;
use CatalogAssistant\Absence\AbsentProducts;
use CatalogAssistant\Absence\FileListRepository;
use CatalogAssistant\Absence\WithdrawnProducts;
use CatalogAssistant\Deposit\Deposit;
use CsvImporter\Job\ImportJobRepository;
use CsvImporter\Job\JobStatus;

/**
 * What the page of a deposit says about the products of the supplier its files no longer hold: before the import, how
 * many could be taken offline; after it, how many were.
 */
final readonly class AbsencePresenter
{
    public function __construct(
        private FileListRepository $lists,
        private AbsentProducts $absent,
        private WithdrawnProducts $withdrawn,
        private ImportJobRepository $jobs,
        private AbsenceApplier $applier,
    ) {
    }

    /**
     * @return array{
     *     offer: array{count: int, online: int, examples: list<string>}|null,
     *     unreadable_lines: int,
     *     empty_reference_lines: int,
     *     withdraw_asked: bool,
     *     returning: int,
     *     unknown_origin: int,
     *     outcome: array{withdrawn: int, returned: int}|null,
     *     refused: bool,
     *     not_applied: string|null,
     *     withdrawn_total: int
     * }|null null for a deposit without a supplier model
     */
    public function ofDeposit(Deposit $deposit): ?array
    {
        $modelId = $deposit->supplierModelId;

        if (null === $modelId) {
            return null;
        }

        $view = ['offer' => null, 'unreadable_lines' => 0, 'empty_reference_lines' => 0, 'withdraw_asked' => $this->applier->withdrawalAsked($deposit), 'returning' => 0, 'unknown_origin' => 0, 'outcome' => null, 'refused' => false, 'not_applied' => null, 'withdrawn_total' => $this->withdrawn->count($modelId)];
        $import = null === $deposit->importJobId ? null : $this->jobs->find($deposit->importJobId);
        $importDone = null !== $import && JobStatus::Done->value === $import->getStatus();

        if ($importDone) {
            $list = $this->lists->ofJob((int) $deposit->importJobId);

            if (true === $list?->applied) {
                $view['outcome'] = ['withdrawn' => $list->withdrawnCount, 'returned' => $list->returnedCount];
                $view['refused'] = $list->withdrawalRefused;
            } else {
                $view['not_applied'] = $this->applier->retryOf($deposit)?->value;
            }

            return $view;
        }

        $list = $this->lists->shownBy($deposit);

        if (null === $list) {
            return $view;
        }

        $view['returning'] = $this->absent->returningCount($list->id, $modelId);
        $view['unknown_origin'] = $this->absent->unknownOriginCount($list->id, $modelId);
        $count = $this->absent->count($list->id, $modelId);

        if (0 === $count) {
            return $view;
        }

        if ($list->unreadableLines > 0) {
            $view['unreadable_lines'] = $list->unreadableLines;

            return $view;
        }

        $view['empty_reference_lines'] = $list->emptyReferenceLines;
        $view['offer'] = ['count' => $count, 'online' => $this->absent->onlineCount($modelId), 'examples' => $this->absent->examples($list->id, $modelId)];

        return $view;
    }
}
