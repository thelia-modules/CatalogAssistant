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

use CatalogAssistant\Model\Map\WritingSheetTableMap;
use CatalogAssistant\Model\WritingItemQuery;
use CatalogAssistant\Model\WritingSheet;
use CatalogAssistant\Model\WritingSheetQuery;
use Propel\Runtime\ActiveQuery\Criteria;

/**
 * What the supplier file said about each sheet the last time a model imported it, and the data the texts were
 * last written from. A sheet is waiting for its texts while the two differ.
 */
final readonly class WritingSheetRepository
{
    public const MAXIMUM_ROWS = 200;
    private const MAXIMUM_CELL_LENGTH = 4000;

    /**
     * Keeps what a row of the file says about a product. A product the module never saw and that is only updated
     * is taken as it is: its texts are not written, only a later change of its data asks for new ones.
     *
     * @param array<string, string> $cells
     * @param array<string, string> $texts
     */
    public function capture(int $productId, int $supplierModelId, int $productSaleElementsId, array $cells, array $texts, bool $created): void
    {
        $sheet = WritingSheetQuery::create()->findOneByProductId($productId);
        $stored = null === $sheet ? new SheetSource([], []) : SheetSource::fromJson($sheet->getSource());

        $rows = $stored->rows;

        if (isset($rows[$productSaleElementsId]) || \count($rows) < self::MAXIMUM_ROWS) {
            $rows[$productSaleElementsId] = $cells;
        }

        $source = new SheetSource($rows, array_replace($stored->texts, $texts));

        if (null === $sheet) {
            (new WritingSheet())
                ->setProductId($productId)
                ->setSupplierModelId($supplierModelId)
                ->setSource($source->toJson())
                ->setSourceFingerprint($source->fingerprint())
                ->setWrittenFingerprint($created ? null : $source->fingerprint())
                ->save();

            return;
        }

        if ($sheet->getSourceFingerprint() === $source->fingerprint() && $sheet->getSupplierModelId() === $supplierModelId) {
            return;
        }

        $sheet
            ->setSupplierModelId($supplierModelId)
            ->setSource($source->toJson())
            ->setSourceFingerprint($source->fingerprint())
            ->save();
    }

    /**
     * Takes into account a text of the file that an import did not write, because the assistant wrote that text: the
     * sheet then waits for a new writing from what the file says now. An empty text takes the field out.
     */
    public function refreshText(int $productId, string $header, string $field, string $text): void
    {
        $sheet = WritingSheetQuery::create()->findOneByProductId($productId);

        if (null === $sheet) {
            return;
        }

        $stored = SheetSource::fromJson($sheet->getSource());
        $text = mb_substr(trim($text), 0, self::MAXIMUM_CELL_LENGTH);
        $rows = $stored->rows;
        ksort($rows);
        $holders = array_keys(array_filter($rows, static fn (array $row): bool => isset($row[$header])));

        if ('' === $text) {
            foreach ($holders as $key) {
                unset($rows[$key][$header]);
            }
        } else {
            foreach ([] === $holders ? \array_slice(array_keys($rows), 0, 1) : $holders as $key) {
                $rows[$key][$header] = $text;
            }
        }

        $texts = array_diff_key($stored->texts, [$field => true]);

        if ('' !== $text) {
            $texts[$field] = $text;
        }

        $source = new SheetSource($rows, $texts);

        if ($sheet->getSourceFingerprint() !== $source->fingerprint()) {
            $sheet->setSource($source->toJson())->setSourceFingerprint($source->fingerprint())->save();
        }
    }

    /**
     * @param list<int> $productIds
     *
     * @return list<SheetSource>
     */
    public function sourcesOf(array $productIds): array
    {
        if ([] === $productIds) {
            return [];
        }

        return array_map(
            static fn (WritingSheet $sheet): SheetSource => SheetSource::fromJson($sheet->getSource()),
            array_values(WritingSheetQuery::create()->filterByProductId($productIds, Criteria::IN)->find()->getData()),
        );
    }

    public function find(int $productId): ?WritingSheet
    {
        return WritingSheetQuery::create()->findOneByProductId($productId);
    }

    /**
     * The sheets of a model whose texts are not written from their current data, and that no waiting, paused or
     * running run already holds, by the order in which the files showed them. A run that says it runs but has not
     * beaten for a long time (its worker died) holds nothing.
     *
     * @return list<int> product ids
     */
    public function waitingFor(int $supplierModelId): array
    {
        $held = WritingItemQuery::create()
            ->filterByStatus(WritingItemStatus::Pending->value)
            ->useWritingRunQuery()
                ->filterBySupplierModelId($supplierModelId)
                ->where(
                    '(catalog_assistant_writing_run.status IN (?, ?) OR (catalog_assistant_writing_run.status = ? AND catalog_assistant_writing_run.heartbeat_at >= ?))',
                    [WritingStatus::Queued->value, WritingStatus::Paused->value, WritingStatus::Running->value, WritingRunRepository::staleLimit()],
                )
            ->endUse()
            ->select('ProductId')
            ->find()
            ->toArray();

        $query = WritingSheetQuery::create()
            ->filterBySupplierModelId($supplierModelId)
            ->where('(catalog_assistant_writing_sheet.written_fingerprint IS NULL OR catalog_assistant_writing_sheet.written_fingerprint <> catalog_assistant_writing_sheet.source_fingerprint)')
            ->orderById();

        if ([] !== $held) {
            $query->filterByProductId($held, Criteria::NOT_IN);
        }

        return array_map('intval', $query->select('ProductId')->find()->toArray());
    }

    public function markWritten(int $productId, string $fingerprint): void
    {
        WritingSheetQuery::create()->filterByProductId($productId)->update(['WrittenFingerprint' => $fingerprint]);
        WritingSheetTableMap::clearInstancePool();
    }
}
