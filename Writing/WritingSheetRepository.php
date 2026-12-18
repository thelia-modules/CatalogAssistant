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
use Thelia\Model\Lang;
use Thelia\Model\ProductI18nQuery;
use Thelia\Model\ProductQuery;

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
     * beaten for a long time (its worker died) holds nothing. A sheet already written also waits when a ticked language
     * has no title for its product yet: it only lacks that translation.
     *
     * @param list<string> $extraLocales the languages ticked besides the default one
     *
     * @return list<int> product ids
     */
    public function waitingFor(int $supplierModelId, array $extraLocales = []): array
    {
        $waiting = $this->waitingByKind($supplierModelId, $extraLocales);
        $ids = [...$waiting['write'], ...array_keys($waiting['translate'])];
        sort($ids);

        return $ids;
    }

    /**
     * What waitingFor lists, told apart by what each sheet will cost: the sheets to write (and translate into every
     * ticked language), and the sheets already written that only lack some ticked languages.
     *
     * @param list<string> $extraLocales the languages ticked besides the default one
     *
     * @return array{write: list<int>, translate: array<int, list<string>>} product ids to write; languages still to translate by product id
     */
    public function waitingByKind(int $supplierModelId, array $extraLocales = []): array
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
            ->orderById();

        if ([] !== $held) {
            $query->filterByProductId($held, Criteria::NOT_IN);
        }

        $write = [];
        $written = [];

        foreach ($query->select(['ProductId', 'WrittenFingerprint', 'SourceFingerprint'])->find()->toArray() as $sheet) {
            if ($sheet['WrittenFingerprint'] === $sheet['SourceFingerprint']) {
                $written[] = (int) $sheet['ProductId'];
            } else {
                $write[] = (int) $sheet['ProductId'];
            }
        }

        sort($write);
        $translate = $this->lackingALanguage($written, $extraLocales);
        ksort($translate);

        return ['write' => $write, 'translate' => $translate];
    }

    /**
     * Among the sheets already written, those that lack a text in one of the languages (see missingTexts), unless the
     * last writing of the sheet was refused for those very texts and nothing it was refused for has changed: asking
     * for the translation again would pay for a text the writer refuses again.
     *
     * @param list<int>    $productIds
     * @param list<string> $locales
     *
     * @return array<int, list<string>> the languages each of these products still lacks, by product id
     */
    private function lackingALanguage(array $productIds, array $locales): array
    {
        if ([] === $productIds || [] === $locales) {
            return [];
        }

        $default = Lang::getDefaultLanguage()->getLocale();
        $lacking = [];

        foreach (array_chunk($productIds, 500) as $chunk) {
            $inDefault = $this->heldTexts($chunk, $default);
            $missing = [];

            foreach ($locales as $locale) {
                $held = $this->heldTexts($chunk, $locale);

                foreach ($chunk as $productId) {
                    $absent = self::absent($inDefault[$productId] ?? [], $held[$productId] ?? []);

                    if ([] !== $absent) {
                        $missing[$productId][$locale] = $absent;
                    }
                }
            }

            $refused = $this->refusedTexts(array_keys($missing));

            foreach ($missing as $productId => $absentByLocale) {
                foreach ($absentByLocale as $locale => $absent) {
                    if ([] !== array_diff($absent, $refused[$productId][$locale] ?? [])) {
                        $lacking[$productId][] = (string) $locale;
                    }
                }
            }
        }

        return $lacking;
    }

    /**
     * The texts a sheet lacks in a language: the title when the language has none, and each text the default language
     * holds that the language does not (the short and long descriptions and the texts for search engines).
     *
     * @return list<string> fields
     */
    public function missingTexts(int $productId, string $locale): array
    {
        return self::absent($this->heldTexts([$productId], Lang::getDefaultLanguage()->getLocale())[$productId] ?? [], $this->heldTexts([$productId], $locale)[$productId] ?? []);
    }

    /**
     * @param list<string> $inDefault fields the default language holds
     * @param list<string> $held      fields the language holds
     *
     * @return list<string>
     */
    private static function absent(array $inDefault, array $held): array
    {
        $absent = [];

        foreach (SheetTexts::FIELDS as $field) {
            if (!\in_array($field, $held, true) && (SheetTexts::TITLE === $field || \in_array($field, $inDefault, true))) {
                $absent[] = $field;
            }
        }

        return $absent;
    }

    /**
     * @param list<int> $productIds
     *
     * @return array<int, list<string>> the fields that hold a text in the language, by product id
     */
    private function heldTexts(array $productIds, string $locale): array
    {
        $held = [];
        $columns = [SheetTexts::TITLE => 'Title', SheetTexts::CHAPO => 'Chapo', SheetTexts::DESCRIPTION => 'Description', SheetTexts::META_TITLE => 'MetaTitle', SheetTexts::META_DESCRIPTION => 'MetaDescription'];

        foreach (ProductI18nQuery::create()->filterById($productIds, Criteria::IN)->filterByLocale($locale)->select(['Id', ...array_values($columns)])->find()->toArray() as $row) {
            $held[(int) $row['Id']] = array_keys(array_filter($columns, static fn (string $column): bool => '' !== (string) $row[$column]));
        }

        return $held;
    }

    /**
     * The texts the last writing of each product refused, by language, that it still refuses: the sheet was written, so
     * its data has not changed since, and a product with no category still has none.
     *
     * @param list<int> $productIds
     *
     * @return array<int, array<string, list<string>>> fields by language by product id
     */
    private function refusedTexts(array $productIds): array
    {
        if ([] === $productIds) {
            return [];
        }

        $latest = [];

        foreach (WritingItemQuery::create()->filterByProductId($productIds, Criteria::IN)->orderById(Criteria::DESC)->select(['ProductId', 'Kept'])->find()->toArray() as $item) {
            $latest[(int) $item['ProductId']] ??= $item['Kept'];
        }

        $refused = [];

        foreach ($latest as $productId => $kept) {
            if (null === $kept) {
                continue;
            }

            foreach (json_decode($kept, true, 4, \JSON_THROW_ON_ERROR) as $locale => $fields) {
                foreach ($fields as $field => $reason) {
                    if (ProductTextWriter::NO_CATEGORY === $reason && 0 !== (ProductQuery::create()->findPk($productId)?->getDefaultCategoryId() ?? 0)) {
                        continue;
                    }

                    $refused[$productId][(string) $locale][] = (string) $field;
                }
            }
        }

        return $refused;
    }

    public function markWritten(int $productId, string $fingerprint): void
    {
        WritingSheetQuery::create()->filterByProductId($productId)->update(['WrittenFingerprint' => $fingerprint]);
        WritingSheetTableMap::clearInstancePool();
    }
}
