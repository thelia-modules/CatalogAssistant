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

namespace CatalogAssistant\Tests\Integration\Deposit;

use CatalogAssistant\Deposit\DepositedFile;
use CatalogAssistant\Deposit\DepositRefused;
use CatalogAssistant\Deposit\DepositRepository;
use CatalogAssistant\Model\DepositQuery;

/**
 * What the deposit reads of a workbook, once: every sheet an import could read, the headers and the sheets kept for the
 * pages.
 */
final class DepositSheetsTest extends DepositTestCase
{
    private const BAD_FORMULA = [['price', 'net'], [40, '=A2*1.8']];

    /**
     * @param array<string, string> $parameters
     */
    private function assertRefused(callable $action, string $message, array $parameters = []): void
    {
        try {
            $action();
            self::fail('The deposit should be refused');
        } catch (DepositRefused $refused) {
            self::assertSame($message, $refused->getMessage());

            foreach ($parameters as $key => $value) {
                self::assertSame($value, $refused->parameters[$key] ?? null);
            }
        }

        self::assertSame([], $this->folders(), 'nothing stays on disk after a refusal');
        self::assertSame(0, DepositQuery::create()->count(), 'nothing stays in the database after a refusal');
    }

    public function testEverySheetOfAWorkbookIsCheckedForANewSupplier(): void
    {
        $this->assertRefused(
            fn () => $this->store()->store([$this->sheetsUpload('tarif.xlsx', ['Tarif' => [['Ref', 'Price'], ['A1', 5]], 'Stock' => self::BAD_FORMULA])], null, 'Acme', null),
            'The file "%name%" cannot be read: %reason%',
            ['%name%' => 'tarif.xlsx', '%reason%' => 'The cell B2 holds a formula without a result: open the workbook in a spreadsheet program and save it again'],
        );
    }

    public function testASheetWithTooManyColumnsIsRefusedWhereverItIs(): void
    {
        $wide = [array_map(static fn (int $position): string => "C$position", range(1, 201)), array_fill(0, 201, 'x')];

        $this->assertRefused(
            fn () => $this->store()->store([$this->sheetsUpload('tarif.xlsx', ['Tarif' => [['Ref'], ['A1']], 'Notes' => [['Ref'], ['A1']], 'Wide' => $wide])], null, 'Acme', null),
            'The file "%name%" has more than %max% columns',
            ['%name%' => 'tarif.xlsx', '%max%' => '200'],
        );
    }

    public function testOnlyTheSheetTheModelReadsIsCheckedForAKnownSupplier(): void
    {
        $model = $this->savedModel();
        $deposit = $this->store()->store([$this->sheetsUpload('acme_tarif_2026.xlsx', ['Notes' => self::BAD_FORMULA, 'Tarif' => [['Référence', 'Prix'], ['A1', 5]]])], $model->id, null, null);

        self::assertSame(['Référence', 'Prix'], $deposit->files[0]->headers, 'the headers are the ones of the sheet the model reads, not of the first sheet');
        self::assertSame(['Notes', 'Tarif'], $deposit->files[0]->sheets);
    }

    public function testASheetTheModelReadsThatIsMissingIsRefused(): void
    {
        $model = $this->savedModel();

        $this->assertRefused(
            fn () => $this->store()->store([$this->sheetsUpload('acme_tarif_2026.xlsx', ['Prix' => [['Référence'], ['A1']]])], $model->id, null, null),
            'The file "%name%" cannot be read: %reason%',
            ['%name%' => 'acme_tarif_2026.xlsx', '%reason%' => 'The sheet "Tarif" is not in the workbook, which holds: "Prix"'],
        );
    }

    public function testASheetOfAKnownSupplierThatIsReadByNoDefinitionIsReadFromItsFirstSheet(): void
    {
        $model = $this->savedModel();

        $this->assertRefused(
            fn () => $this->store()->store([$this->sheetsUpload('other.xlsx', ['Anything' => self::BAD_FORMULA])], $model->id, null, null),
            'The file "%name%" cannot be read: %reason%',
        );
    }

    public function testTheHeadersAndTheSheetsAreKeptWithTheFilesAndReadBack(): void
    {
        $deposit = $this->store()->store([
            $this->upload('tarif.csv', "Ref;Name\nA1;Chair\n"),
            $this->sheetsUpload('stock.xlsx', ['First' => [['Sku', 'Qty'], ['A1', 5]], 'Second' => [['Other'], ['x']]]),
        ], null, 'Acme', null);

        $read = (new DepositRepository())->find($deposit->id);

        self::assertSame(['Ref', 'Name'], $read->files[0]->headers);
        self::assertSame([], $read->files[0]->sheets, 'a text file has no sheet');
        self::assertSame(['Sku', 'Qty'], $read->files[1]->headers, 'a new supplier is read from the first sheet');
        self::assertSame(['First', 'Second'], $read->files[1]->sheets);
    }

    public function testADepositMadeBeforeTheHeadersWereKeptIsReadBackWithoutThem(): void
    {
        $deposit = $this->store()->store([$this->upload('tarif.csv', "Ref;Name\nA1;Chair\n")], null, 'Acme', null);
        $row = DepositQuery::create()->findPk($deposit->id);
        $legacy = array_map(static fn (array $file): array => array_intersect_key($file, array_flip(['path', 'name', 'size', 'sha256'])), json_decode($row->getFiles(), true));
        $row->setFiles(json_encode($legacy, \JSON_THROW_ON_ERROR))->save();

        $read = (new DepositRepository())->find($deposit->id);

        self::assertInstanceOf(DepositedFile::class, $read->files[0]);
        self::assertNull($read->files[0]->headers);
        self::assertNull($read->files[0]->sheets);
        self::assertSame(['path', 'name', 'size', 'sha256'], array_keys($read->files[0]->toArray()), 'what was never read is not written');
    }
}
