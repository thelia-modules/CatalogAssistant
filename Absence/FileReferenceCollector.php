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

namespace CatalogAssistant\Absence;

use CatalogAssistant\Deposit\Deposit;
use CatalogAssistant\Deposit\DepositedFile;
use CatalogAssistant\Deposit\Run\ImportRunLost;
use CatalogAssistant\Deposit\WorkbookSheets;
use CatalogAssistant\Merge\WorkSourceOpener;
use CatalogAssistant\Recognition\SupplierRecognizer;
use CatalogAssistant\Supplier\FileDefinition;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CsvImporter\Lookup\SaleElementLocator;
use CsvImporter\Mapping\CatalogField;
use CsvImporter\Mapping\ImportMapping;
use CsvImporter\Reader\ReaderFactory;
use CsvImporter\Reader\UnreadableFileException;
use CsvImporter\Rule\RuleSet;
use CsvImporter\Rule\RuleSetFactory;
use Thelia\Log\Tlog;

/**
 * Lists every reference the files of a deposit hold, to tell which products of a supplier a new file no longer has.
 *
 * The report of an import cannot tell it: a line a rule filters out is recorded under the reference as the file writes
 * it, not as the shop knows it. So the files themselves are read, then the merged file the import reads. A reference in
 * doubt is listed: listing one too many keeps a product online, missing one takes it offline.
 */
final readonly class FileReferenceCollector
{
    private const CHUNK = 1000;
    private const LINES_PER_BEAT = 1000;
    private const MAXIMUM_LENGTH = 255;

    public function __construct(
        private FileListRepository $lists,
        private WorkSourceOpener $opener,
        private ReaderFactory $readers,
        private RuleSetFactory $rules,
        private WorkbookSheets $workbooks = new WorkbookSheets(),
    ) {
    }

    /**
     * A list that cannot be made takes nothing offline: the simulation and the import are not stopped for it.
     *
     * @param string                    $workFile  the merged file the import reads
     * @param \Closure(): ImportMapping $mappingOf the mapping the import reads it with
     * @param \Closure(): void          $beat
     *
     * @return int|null the identifier of the list, to attach to the job of the simulation or the import; null when none could be made
     */
    public function collect(Deposit $deposit, SupplierModelDefinition $model, string $workFile, \Closure $mappingOf, \Closure $beat): ?int
    {
        try {
            return $this->read($deposit, $model, $workFile, $mappingOf(), $beat);
        } catch (ImportRunLost $lost) {
            throw $lost;
        } catch (\Throwable $failure) {
            Tlog::getInstance()->error(\sprintf('Catalog assistant: the references of the deposit %d could not be listed: %s', $deposit->id, $failure));

            return null;
        }
    }

    /**
     * @param \Closure(): void $beat
     */
    private function read(Deposit $deposit, SupplierModelDefinition $model, string $workFile, ImportMapping $mapping, \Closure $beat): int
    {
        $this->lists->forgetSuperseded($deposit->id, $deposit->importJobId);
        $listId = $this->lists->open($deposit->id);

        $rules = $this->rulesThatWrite($mapping);
        $columns = $this->referenceColumns($model, $mapping);
        $buffer = [];
        $unreadable = 0;
        $emptyReference = 0;
        $lines = 0;

        $keep = function (array $references) use (&$buffer, $listId): void {
            foreach ($references as $reference) {
                $reference = mb_substr(trim($reference), 0, self::MAXIMUM_LENGTH);

                if ('' !== $reference) {
                    $buffer[$reference] = true;
                }
            }

            if (\count($buffer) >= self::CHUNK) {
                $this->lists->add($listId, array_map(strval(...), array_keys($buffer)));
                $buffer = [];
            }
        };

        foreach ($deposit->files as $file) {
            foreach ($this->readingsOf($model, $file) as [$sheet, $headerLines, $definition, $optional]) {
                $beat();

                try {
                    $rows = $this->opener->open($file->path, $sheet, $model->decimalSeparator, $headerLines)->rows();

                    foreach ($rows as $row) {
                        0 === ++$lines % self::LINES_PER_BEAT && $beat();

                        if (null !== $row->problem) {
                            $optional || ++$unreadable;

                            continue;
                        }

                        $cells = array_map(strval(...), $row->cells);

                        // A file no definition reads: nothing says which column is its reference
                        if (null === $definition && !$optional) {
                            $keep(array_values($cells));
                        }

                        $key = ($definition ?? $model->files[0])->key;
                        $named = array_values(array_intersect_key($cells, array_flip([...$columns, $key])));
                        $keep($named);

                        // A line of a file the model reads that writes something, but no reference
                        if (null !== $definition && !$optional && '' === trim(implode('', $named)) && '' !== trim(implode('', $cells))) {
                            ++$emptyReference;
                        }

                        if (isset($cells[$key])) {
                            $cells[$model->joinKey] = $cells[$key];
                        }

                        $keep($this->referencesOf($cells, $mapping, $rules, $model->decimalSeparator));
                    }
                } catch (UnreadableFileException $exception) {
                    // A tab the model does not read may hold notes: a file the model reads may not be skipped
                    if (!$optional) {
                        throw $exception;
                    }
                }
            }
        }

        foreach ($this->readers->open($workFile, ';', 'UTF-8', null, $model->decimalSeparator)->rows() as $row) {
            0 === ++$lines % self::LINES_PER_BEAT && $beat();

            $keep($this->referencesOf(array_map(strval(...), $row->cells), $mapping, $rules, $model->decimalSeparator));
        }

        $this->lists->add($listId, array_map(strval(...), array_keys($buffer)));
        $this->lists->noteLines($listId, $unreadable, $emptyReference);

        return $listId;
    }

    /**
     * The ways a file of the deposit is read: by each definition of the model that names it, then, for a workbook, its
     * other tabs, where a product the supplier set aside may still be.
     *
     * @return list<array{0: ?string, 1: int, 2: ?FileDefinition, 3: bool}> tab, header lines, definition, whether the reading may fail
     */
    private function readingsOf(SupplierModelDefinition $model, DepositedFile $file): array
    {
        $readings = [];
        $read = [];

        foreach ($model->files as $definition) {
            if (null !== $definition->pattern && !SupplierRecognizer::matches($definition->pattern, $file->name)) {
                continue;
            }

            $readings[] = [$definition->sheet, $definition->headerLines, $definition, false];
            $read[] = $definition->sheet;
        }

        $matched = [] !== $readings;

        if (!str_ends_with(mb_strtolower($file->name), '.xlsx')) {
            return $matched ? $readings : [[null, 1, null, false]];
        }

        $sheets = $this->workbooks->of($file->path);

        foreach ($sheets as $position => $sheet) {
            if (\in_array($sheet, $read, true) || (0 === $position && \in_array(null, $read, true))) {
                continue;
            }

            $readings[] = [$sheet, 1, null, true];
        }

        if (!$matched) {
            // No definition names this file: every cell of every tab counts
            return array_map(static fn (string $sheet): array => [$sheet, 1, null, false], $sheets);
        }

        return $readings;
    }

    /**
     * @return list<string> the headers under which a file of the supplier writes a reference
     */
    private function referenceColumns(SupplierModelDefinition $model, ImportMapping $mapping): array
    {
        $columns = [$model->joinKey];

        foreach ($model->files as $definition) {
            $columns[] = $definition->key;
        }

        foreach ($model->profile['columns'] ?? [] as $header => $target) {
            if (\in_array($target['field'] ?? null, [CatalogField::Reference->value, CatalogField::ProductReference->value], true)) {
                $columns[] = (string) $header;
            }
        }

        if (null !== $mapping->grouping?->parentColumn) {
            $columns[] = $mapping->grouping->parentColumn;
        }

        return array_values(array_unique($columns));
    }

    /**
     * Every rule but the filters, one by one: a line a filter leaves out, or a rule cannot compute, still has to be known
     * under the reference the shop knows it by.
     *
     * @return list<RuleSet>
     */
    private function rulesThatWrite(ImportMapping $mapping): array
    {
        $rules = [];

        foreach ($mapping->rules as $rule) {
            if ('filter' !== ($rule['type'] ?? null)) {
                $rules[] = $this->rules->fromArray([$rule]);
            }
        }

        return $rules;
    }

    /**
     * The reference of the line and the one of its product, before and after the rules of the profile.
     *
     * @param array<string, string> $cells
     * @param list<RuleSet>         $rules
     *
     * @return list<string>
     */
    private function referencesOf(array $cells, ImportMapping $mapping, array $rules, ?string $decimalSeparator): array
    {
        $written = $cells;

        foreach ($rules as $rule) {
            $written = $rule->apply($written, $decimalSeparator)->cells ?? $written;
        }

        $references = [];
        $header = $mapping->headerFor(CatalogField::Reference);
        $parentHeader = $mapping->headerFor(CatalogField::ProductReference);

        foreach ([$cells, $written] as $line) {
            $reference = null === $header ? '' : trim($line[$header] ?? '');

            array_push(
                $references,
                $reference,
                null === $parentHeader ? '' : ($line[$parentHeader] ?? ''),
                SaleElementLocator::parentReference($mapping, $line, $reference),
            );
        }

        return $references;
    }
}
