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

use CatalogAssistant\Deposit\DepositRefused;
use CatalogAssistant\Deposit\DepositRepository;
use CatalogAssistant\Model\DepositQuery;

final class DepositStoreTest extends DepositTestCase
{
    private function assertRefused(string $message, callable $action, array $parameters = []): void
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

    public function testTheFilesAreKeptInAFolderOfTheirOwnUnderNamesNobodyChooses(): void
    {
        $model = $this->savedModel();
        $price = "Ref;Name\nA1;Chair\n";
        $deposit = $this->store()->store([
            $this->upload('tarif.csv', $price),
            $this->workbookUpload('Stock 2026.xlsx', [['Ref', 'Stock'], ['A1', 5]]),
        ], $model->id, null, 7);

        self::assertSame($model->id, $deposit->supplierModelId);
        self::assertNull($deposit->modelName);
        self::assertCount(2, $deposit->files);
        self::assertSame(['tarif.csv', 'Stock 2026.xlsx'], array_map(static fn ($file): string => $file->name, $deposit->files));
        self::assertEquals($deposit, (new DepositRepository())->find($deposit->id));

        $folders = $this->folders();
        self::assertCount(1, $folders);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', basename($folders[0]));
        self::assertSame(0o700, fileperms($folders[0]) & 0o777);

        foreach ($deposit->files as $position => $file) {
            self::assertSame($folders[0], \dirname($file->path));
            self::assertMatchesRegularExpression('/^[a-f0-9]{32}\.(csv|xlsx)$/', basename($file->path));
            self::assertSame(0 === $position ? 'csv' : 'xlsx', pathinfo($file->path, \PATHINFO_EXTENSION));
            self::assertSame(0o600, fileperms($file->path) & 0o777);
            self::assertSame(filesize($file->path), $file->size);
            self::assertSame(hash_file('sha256', $file->path), $file->sha256);
        }

        self::assertSame($price, file_get_contents($deposit->files[0]->path));
        self::assertSame(array_map(static fn ($file): string => $file->path, $deposit->files), $deposit->paths());
        self::assertSame(['tarif.csv', 'Stock 2026.xlsx'], array_map(static fn ($input): string => $input->name, $deposit->inputs()));
        self::assertSame($deposit->paths(), array_map(static fn ($input): string => $input->path, $deposit->inputs()));
        self::assertSame(7, DepositQuery::create()->findPk($deposit->id)->getAdminId());
    }

    public function testTheNameAMerchantGaveAFileIsNeverPartOfItsPath(): void
    {
        $deposit = $this->store()->store([$this->upload("../../../evil\x00\n.csv", "Ref\nA1\n"), $this->upload('..\\..\\up\\second.tsv', "Ref\tName\nA1\tB\n")], null, 'Acme', null);

        self::assertSame(['evil .csv', 'second.tsv'], array_map(static fn ($file): string => $file->name, $deposit->files));

        foreach ($deposit->files as $file) {
            self::assertStringStartsWith($this->depositsDirectory().'/', $file->path);
            self::assertSame(2, substr_count(substr($file->path, \strlen($this->depositsDirectory())), '/'));
        }
    }

    public function testTheDisplayNameIsBounded(): void
    {
        $deposit = $this->store()->store([$this->upload(str_repeat('é', 200).'.csv', "Ref\nA1\n")], null, 'Acme', null);

        self::assertSame(120, mb_strlen($deposit->files[0]->name));
    }

    public function testNoFileAndAHundredAndOneFilesAreRefused(): void
    {
        $this->assertRefused('Choose between 1 and %max% files', fn () => $this->store()->store([], null, 'Acme', null), ['%max%' => '100']);

        $tooMany = [];

        for ($file = 1; $file <= 101; ++$file) {
            $tooMany[] = $this->upload("f$file.csv", "Ref\nA1\n");
        }

        $this->assertRefused('Choose between 1 and %max% files', fn () => $this->store()->store($tooMany, null, 'Acme', null), ['%max%' => '100']);
    }

    public function testAHundredFilesAreAccepted(): void
    {
        $hundred = [];

        for ($file = 1; $file <= 100; ++$file) {
            $hundred[] = $this->upload("f$file.csv", "Ref\nA1\n");
        }

        self::assertCount(100, $this->store()->store($hundred, null, 'Acme', null)->files);
    }

    public function testAnExtensionOutsideTheListIsRefusedBeforeAnythingIsCopied(): void
    {
        $this->assertRefused(
            'The file "%name%" must be a .csv, .tsv, .txt or .xlsx file',
            fn () => $this->store()->store([$this->upload('a.csv', "Ref\nA1\n"), $this->upload('b.pdf', '%PDF')], null, 'Acme', null),
            ['%name%' => 'b.pdf'],
        );
    }

    public function testAnUnreadableFileIsRefusedAndTheFilesKeptBeforeItGoWithIt(): void
    {
        $this->assertRefused(
            'The file "%name%" cannot be read: %reason%',
            fn () => $this->store()->store([$this->upload('a.csv', "Ref\nA1\n"), $this->upload('broken.xlsx', 'this is not a workbook')], null, 'Acme', null),
            ['%name%' => 'broken.xlsx'],
        );
    }

    public function testAnEmptyFileIsRefused(): void
    {
        $this->assertRefused('The file "%name%" cannot be read: %reason%', fn () => $this->store()->store([$this->upload('empty.csv', '')], null, 'Acme', null), ['%name%' => 'empty.csv']);
    }

    public function testAWorkbookWhoseFormulaHasNoResultIsRefused(): void
    {
        $this->assertRefused(
            'The file "%name%" cannot be read: %reason%',
            fn () => $this->store()->store([$this->workbookUpload('formula.xlsx', [['price', 'net'], [40, '=A2*1.8']])], null, 'Acme', null),
            ['%reason%' => 'The cell B2 holds a formula without a result: open the workbook in a spreadsheet program and save it again'],
        );
    }

    public function testTwoHundredColumnsAreAccepted(): void
    {
        self::assertCount(1, $this->store()->store([$this->upload('wide.csv', $this->header(200))], null, 'Acme', null)->files);
    }

    public function testTwoHundredAndOneColumnsAreRefused(): void
    {
        $this->assertRefused('The file "%name%" has more than %max% columns', fn () => $this->store()->store([$this->upload('wide.csv', $this->header(201))], null, 'Acme', null), ['%max%' => '200']);
    }

    private function header(int $columns): string
    {
        return implode(';', array_map(static fn (int $position): string => "C$position", range(1, $columns)))."\n";
    }

    public function testASupplierModelXorANewNameIsRequired(): void
    {
        $model = $this->savedModel();
        $file = fn () => [$this->upload('a.csv', "Ref\nA1\n")];

        $this->assertRefused('Choose a known supplier or give the name of a new one', fn () => $this->store()->store($file(), null, null, null));
        $this->assertRefused('Choose a known supplier or give the name of a new one', fn () => $this->store()->store($file(), null, "  \x01 ", null));
        $this->assertRefused('Choose either a known supplier or the name of a new one, not both', fn () => $this->store()->store($file(), $model->id, 'Another', null));
        $this->assertRefused('The supplier model does not exist', fn () => $this->store()->store($file(), 999999, null, null));
    }

    public function testTheNameOfANewSupplierIsCleanedBoundedAndUnique(): void
    {
        $this->savedModel();
        $file = fn () => [$this->upload('a.csv', "Ref\nA1\n")];

        $this->assertRefused('A supplier model is already named "%name%"', fn () => $this->store()->store($file(), null, 'Acme Distribution', null), ['%name%' => 'Acme Distribution']);
        $this->assertRefused('A supplier model is already named "%name%"', fn () => $this->store()->store($file(), null, "  Acme Distribution\n", null));
        $this->assertRefused('The name of a supplier has at most %max% characters', fn () => $this->store()->store($file(), null, str_repeat('n', 101), null), ['%max%' => '100']);

        $deposit = $this->store()->store($file(), null, "  Beta\tSud \n", null);

        self::assertSame('Beta Sud', $deposit->modelName);
        self::assertNull($deposit->supplierModelId);
        self::assertSame('Beta Sud', (new DepositRepository())->find($deposit->id)->modelName);
        self::assertSame(100, mb_strlen($this->store()->store($file(), null, str_repeat('é', 100), null)->modelName));
    }

    public function testAnEmptyNameBesideAKnownSupplierIsNoName(): void
    {
        $model = $this->savedModel();

        self::assertSame($model->id, $this->store()->store([$this->upload('a.csv', "Ref\nA1\n")], $model->id, '', null)->supplierModelId);
    }

    public function testDiscardingRemovesTheFilesTheFolderAndTheRow(): void
    {
        $deposit = $this->store()->store([$this->upload('a.csv', "Ref\nA1\n"), $this->upload('b.csv', "Ref\nA2\n")], null, 'Acme', null);
        $other = $this->store()->store([$this->upload('c.csv', "Ref\nA3\n")], null, 'Beta', null);

        $this->store()->discard($deposit->id);

        self::assertNull((new DepositRepository())->find($deposit->id));

        foreach ($deposit->files as $file) {
            self::assertFileDoesNotExist($file->path);
            self::assertDirectoryDoesNotExist(\dirname($file->path));
        }

        self::assertFileExists($other->files[0]->path, 'another deposit is left alone');
        $this->store()->discard($deposit->id);
        $this->store()->discard(999999);
    }

    public function testAPathOutsideTheStoreIsNeverRemoved(): void
    {
        $outside = $this->writeFile('outside.csv', "Ref\nA1\n");
        $deposit = (new DepositRepository())->create(null, 'Acme', [new \CatalogAssistant\Deposit\DepositedFile($outside, 'outside.csv', 10, str_repeat('a', 64))], null);

        $lookalike = $this->directory().'/'.bin2hex(random_bytes(16));
        mkdir($lookalike);
        file_put_contents($lookalike.'/kept.csv', "Ref\nA1\n");
        $second = (new DepositRepository())->create(null, 'Beta', [new \CatalogAssistant\Deposit\DepositedFile($lookalike.'/kept.csv', 'kept.csv', 10, str_repeat('a', 64))], null);

        $this->store()->discard($deposit->id);
        $this->store()->discard($second->id);

        self::assertNull((new DepositRepository())->find($deposit->id));
        self::assertNull((new DepositRepository())->find($second->id));
        self::assertFileExists($outside);
        self::assertFileExists($lookalike.'/kept.csv', 'a folder named like a deposit folder, elsewhere, is not one');

        unlink($lookalike.'/kept.csv');
        rmdir($lookalike);
    }

    public function testDiscardingAlsoRemovesTheReportAndTheTemporaryCopyOfAKilledProcess(): void
    {
        $deposit = $this->store()->store([$this->upload('a.csv', "Ref\nA1\n")], null, 'Acme', null);
        $folder = \dirname($deposit->files[0]->path);
        file_put_contents($folder.'/collisions.json', '{}');
        file_put_contents($folder.'/collisions.json.0a1b2c3d.tmp', '{');

        $this->store()->discard($deposit->id);

        self::assertDirectoryDoesNotExist($folder);
    }
}
