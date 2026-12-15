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

use CatalogAssistant\Deposit\Deposit;
use CatalogAssistant\Deposit\DepositedFile;
use CatalogAssistant\Deposit\DepositRefused;
use CatalogAssistant\Deposit\DepositRepository;
use CatalogAssistant\Deposit\DepositStore;
use CatalogAssistant\Model\AnalysisRun;
use CatalogAssistant\Model\AnalysisRunQuery;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class DepositFilesTest extends DepositTestCase
{
    private const MEGABYTE = 1024 * 1024;

    /**
     * @param list<UploadedFile> $uploads
     */
    private function deposit(array $uploads = [], ?int $modelId = null): Deposit
    {
        return $this->store()->store([] === $uploads ? [$this->csv('first.csv', 'first')] : $uploads, $modelId, null === $modelId ? 'Acme' : null, null);
    }

    private function csv(string $name, string $marker, int $paddingBytes = 0): UploadedFile
    {
        $line = "A$marker;padding padding padding padding\n";

        return $this->upload($name, "Ref;Name\n$marker;x\n".str_repeat($line, (int) ceil($paddingBytes / \strlen($line))));
    }

    /**
     * A file that claims the size without taking it on disk: its first lines are a readable table, the rest is holes.
     */
    private function sparse(string $name, int $bytes): UploadedFile
    {
        $path = $this->directory().'/sparse-'.bin2hex(random_bytes(4));
        $handle = fopen($path, 'w');
        fwrite($handle, "Ref;Name\n".$name.";x\n");
        ftruncate($handle, $bytes);
        fclose($handle);

        return new UploadedFile($path, $name, null, null, true);
    }

    private function files(int $deposit): array
    {
        return array_map(static fn (DepositedFile $file): string => $file->name, (new DepositRepository())->find($deposit)->files);
    }

    private function filesOnDisk(): int
    {
        return \count(glob($this->depositsDirectory().'/*/*') ?: []);
    }

    private function assertRefused(string $message, callable $action, array $parameters = []): void
    {
        try {
            $action();
            self::fail('The change should be refused');
        } catch (DepositRefused $refused) {
            self::assertSame($message, $refused->getMessage());

            foreach ($parameters as $key => $value) {
                self::assertSame($value, $refused->parameters[$key] ?? null);
            }
        }
    }

    private function analysisRun(int $depositId, string $status, ?\DateTimeImmutable $heartbeat = null): void
    {
        (new AnalysisRun())->setDepositId($depositId)->setStatus($status)->setLocale('en_US')->setRetryLater(false)->setHeartbeatAt($heartbeat?->format('Y-m-d H:i:s'))->save();
    }

    public function testFiftyFourFilesOfThreeMegabytesAreDepositedInThreePackets(): void
    {
        $first = [];

        for ($number = 1; $number <= 20; ++$number) {
            $first[] = $this->csv("tariff-$number.csv", "a$number", 3 * self::MEGABYTE);
        }

        $deposit = $this->deposit($first);
        self::assertCount(20, $deposit->files);

        $second = [];

        for ($number = 21; $number <= 40; ++$number) {
            $second[] = $this->csv("tariff-$number.csv", "a$number", 3 * self::MEGABYTE);
        }

        $deposit = $this->store()->add($deposit->id, $second);
        self::assertCount(40, $deposit->files);

        $third = [];

        for ($number = 41; $number <= 54; ++$number) {
            $third[] = $this->csv("tariff-$number.csv", "a$number", 3 * self::MEGABYTE);
        }

        $deposit = $this->store()->add($deposit->id, $third);

        self::assertCount(54, $deposit->files);
        self::assertSame(54, $this->filesOnDisk());
        self::assertCount(1, $this->folders(), 'the added files join the folder of the deposit');
        self::assertSame(array_map(static fn (int $number): string => "tariff-$number.csv", range(1, 54)), $this->files($deposit->id), 'the order of the sends is kept');
        self::assertGreaterThanOrEqual(3 * self::MEGABYTE, $deposit->files[53]->size);
        self::assertEquals($deposit, (new DepositRepository())->find($deposit->id));
    }

    public function testAHundredFilesAreAcceptedAndTheHundredAndFirstIsRefusedWhateverTheWayItComes(): void
    {
        $hundred = [];

        for ($number = 1; $number <= 100; ++$number) {
            $hundred[] = $this->csv("f$number.csv", "m$number");
        }

        $deposit = $this->deposit($hundred);
        self::assertCount(100, $deposit->files);

        $this->assertRefused('Choose between 1 and %max% files', fn () => $this->store()->add($deposit->id, [$this->csv('one-more.csv', 'more')]), ['%max%' => '100']);
        self::assertCount(100, (new DepositRepository())->find($deposit->id)->files);
        self::assertSame(100, $this->filesOnDisk(), 'the refused file was not kept');

        $partial = $this->deposit([$this->csv('p1.csv', 'p1'), $this->csv('p2.csv', 'p2')]);
        $ninetyEight = [];

        for ($number = 1; $number <= 99; ++$number) {
            $ninetyEight[] = $this->csv("g$number.csv", "g$number");
        }

        $filesBefore = $this->filesOnDisk();
        $this->assertRefused('Choose between 1 and %max% files', fn () => $this->store()->add($partial->id, $ninetyEight), ['%max%' => '100']);
        self::assertSame($filesBefore, $this->filesOnDisk(), 'a send that crosses the limit keeps none of its files');
        self::assertSame(['p1.csv', 'p2.csv'], $this->files($partial->id));

        $this->assertRefused('Choose between 1 and %max% files', fn () => $this->store()->store(array_merge($hundred, [$this->csv('x.csv', 'x')]), null, 'Beta', null), ['%max%' => '100']);
    }

    public function testASendWithNoFileIsRefused(): void
    {
        $deposit = $this->deposit();

        $this->assertRefused('Choose between 1 and %max% files', fn () => $this->store()->add($deposit->id, []), ['%max%' => '100']);
    }

    public function testTheSizeOfADepositCountsTheFilesAlreadyThere(): void
    {
        $big = (new DepositRepository())->create(null, 'Acme', [new DepositedFile('/nowhere/big.csv', 'big.csv', 1900 * self::MEGABYTE, str_repeat('a', 64), ['Ref'], [])], null);

        $this->assertRefused('The file "%name%" is larger than %limit% MB', fn () => $this->store()->add($big->id, [$this->sparse('huge.csv', 200 * self::MEGABYTE)]), ['%name%' => 'huge.csv', '%limit%' => '128']);
        $this->assertRefused('The files are larger than %limit% MB together', fn () => $this->store()->add($big->id, [$this->sparse('more-1.csv', 100 * self::MEGABYTE), $this->sparse('more-2.csv', 100 * self::MEGABYTE)]), ['%limit%' => '2048']);
        self::assertSame(['big.csv'], $this->files($big->id));

        $deposit = $this->store()->add($big->id, [$this->csv('fits.csv', 'fits', 60 * self::MEGABYTE)]);
        self::assertSame(['big.csv', 'fits.csv'], array_map(static fn (DepositedFile $file): string => $file->name, $deposit->files));
        $this->assertRefused('The files are larger than %limit% MB together', fn () => $this->store()->add($big->id, [$this->sparse('late.csv', 100 * self::MEGABYTE)]), ['%limit%' => '2048']);
    }

    public function testAFirstDepositIsHeldToTheSameLimits(): void
    {
        self::assertSame(100, DepositStore::MAX_FILES);
        self::assertSame(128 * self::MEGABYTE, DepositStore::MAX_FILE_BYTES);
        self::assertSame(2048 * self::MEGABYTE, DepositStore::MAX_DEPOSIT_BYTES);

        $this->assertRefused('The file "%name%" is larger than %limit% MB', fn () => $this->store()->store([$this->sparse('huge.csv', 129 * self::MEGABYTE)], null, 'Acme', null), ['%limit%' => '128']);
        self::assertSame([], $this->folders());
    }

    public function testOneRefusedFileRefusesTheWholeSendAndKeepsNone(): void
    {
        $deposit = $this->deposit();
        $before = $this->filesOnDisk();

        $this->assertRefused('The file "%name%" must be a .csv, .tsv, .txt or .xlsx file', fn () => $this->store()->add($deposit->id, [$this->csv('good.csv', 'good'), $this->upload('virus.exe', 'MZ')]), ['%name%' => 'virus.exe']);
        $this->assertRefused('The file "%name%" cannot be read: %reason%', fn () => $this->store()->add($deposit->id, [$this->csv('good.csv', 'good'), $this->upload('broken.xlsx', 'not a workbook')]), ['%name%' => 'broken.xlsx']);
        $wide = implode(';', array_map(static fn (int $position): string => "C$position", range(1, 201)))."\n";
        $this->assertRefused('The file "%name%" has more than %max% columns', fn () => $this->store()->add($deposit->id, [$this->csv('good.csv', 'good'), $this->upload('wide.csv', $wide)]), ['%max%' => '200']);
        $this->assertRefused('The file "%name%" cannot be read: %reason%', fn () => $this->store()->add($deposit->id, [$this->csv('good.csv', 'good'), $this->upload('empty.csv', '')]), ['%name%' => 'empty.csv']);

        self::assertSame($before, $this->filesOnDisk(), 'the good file of each send was not kept');
        self::assertSame(['first.csv'], $this->files($deposit->id));
        self::assertCount(1, $this->folders());
    }

    public function testAFileAlreadyInTheDepositIsLeftOutAndSendingAPacketTwiceChangesNothing(): void
    {
        $deposit = $this->deposit();
        $packet = fn (): array => [$this->csv('a.csv', 'a'), $this->csv('b.csv', 'b')];

        $deposit = $this->store()->add($deposit->id, $packet());
        self::assertSame(['first.csv', 'a.csv', 'b.csv'], $this->files($deposit->id));
        $paths = $deposit->paths();

        $again = $this->store()->add($deposit->id, $packet());
        self::assertSame($paths, $again->paths());
        self::assertSame(3, $this->filesOnDisk());

        $mixed = $this->store()->add($deposit->id, [$this->csv('renamed-a.csv', 'a'), $this->csv('c.csv', 'c'), $this->csv('c-twice.csv', 'c')]);
        self::assertSame(['first.csv', 'a.csv', 'b.csv', 'c.csv'], array_map(static fn (DepositedFile $file): string => $file->name, $mixed->files), 'the same content twice in a send counts once, whatever its name');
        self::assertSame(4, $this->filesOnDisk());
    }

    public function testFilesCannotBeAddedOnceSomethingHasReadTheDeposit(): void
    {
        foreach (['queued', 'done'] as $status) {
            $deposit = $this->deposit();
            $this->analysisRun($deposit->id, $status);
            $this->assertRefused('Files can no longer be added to this deposit.', fn () => $this->store()->add($deposit->id, [$this->csv('late.csv', 'late')]));
            self::assertSame(['first.csv'], $this->files($deposit->id), $status);
            $this->assertRefused('Files can no longer be added to this deposit.', fn () => $this->store()->add($deposit->id, [$this->upload('virus.exe', 'MZ')]));
        }

        $deposit = $this->deposit();
        $this->analysisRun($deposit->id, 'running', new \DateTimeImmutable());
        $this->assertRefused('Files can no longer be added to this deposit.', fn () => $this->store()->add($deposit->id, [$this->csv('late.csv', 'late')]));

        $deposit = $this->deposit();
        (new DepositRepository())->recordSimulation($deposit->id, 42, str_repeat('f', 64), new \DateTimeImmutable());
        $this->assertRefused('Files can no longer be added to this deposit.', fn () => $this->store()->add($deposit->id, [$this->csv('late.csv', 'late')]));

        $deposit = $this->deposit();
        self::assertTrue((new DepositRepository())->claimImport($deposit->id, null));
        $this->assertRefused('Files can no longer be added to this deposit.', fn () => $this->store()->add($deposit->id, [$this->csv('late.csv', 'late')]));

        $deposit = $this->deposit();
        (new DepositRepository())->recordImport($deposit->id, 77);
        $this->assertRefused('Files can no longer be added to this deposit.', fn () => $this->store()->add($deposit->id, [$this->csv('late.csv', 'late')]));

        self::assertSame(6, \count(glob($this->depositsDirectory().'/*/*') ?: []), 'one file by deposit, none of the late ones');
    }

    public function testFilesCanBeAddedAgainWhenTheAnalysisFailedOrLostItsWorker(): void
    {
        $deposit = $this->deposit();
        $this->analysisRun($deposit->id, 'failed');
        $this->analysisRun($deposit->id, 'running', new \DateTimeImmutable('-2 hours'));

        self::assertTrue($this->store()->canChangeFiles($deposit->id));
        self::assertCount(2, $this->store()->add($deposit->id, [$this->csv('more.csv', 'more')])->files);
    }

    public function testCanChangeFilesFollowsTheStateOfTheDeposit(): void
    {
        $deposit = $this->deposit();
        self::assertTrue($this->store()->canChangeFiles($deposit->id));

        $this->analysisRun($deposit->id, 'done');
        self::assertFalse($this->store()->canChangeFiles($deposit->id));

        AnalysisRunQuery::create()->filterByDepositId($deposit->id)->delete();
        self::assertTrue($this->store()->canChangeFiles($deposit->id));
    }

    public function testAFileIsRemovedFromTheRowAndTheDisk(): void
    {
        $deposit = $this->deposit([$this->csv('a.csv', 'a'), $this->csv('b.csv', 'b'), $this->csv('c.csv', 'c')]);
        $removed = $deposit->files[1];

        $after = $this->store()->remove($deposit->id, 1);

        self::assertSame(['a.csv', 'c.csv'], array_map(static fn (DepositedFile $file): string => $file->name, $after->files));
        self::assertSame(['a.csv', 'c.csv'], $this->files($deposit->id));
        self::assertFileDoesNotExist($removed->path);
        self::assertFileExists($deposit->files[0]->path);
        self::assertFileExists($deposit->files[2]->path);
        self::assertSame(2, $this->filesOnDisk());

        $this->store()->remove($deposit->id, 0, $deposit->files[0]->sha256);
        self::assertSame(['c.csv'], $this->files($deposit->id));
    }

    public function testTheLastFileOfADepositStaysAndAnUnknownFileIsRefused(): void
    {
        $deposit = $this->deposit([$this->csv('a.csv', 'a'), $this->csv('b.csv', 'b')]);

        $this->assertRefused('The deposit has no such file', fn () => $this->store()->remove($deposit->id, 2));
        $this->assertRefused('The deposit has no such file', fn () => $this->store()->remove($deposit->id, -1));
        $this->assertRefused('The files of the deposit changed: reload the page', fn () => $this->store()->remove($deposit->id, 0, $deposit->files[1]->sha256));
        self::assertSame(['a.csv', 'b.csv'], $this->files($deposit->id));

        $this->store()->remove($deposit->id, 0);
        $this->assertRefused('The last file of a deposit cannot be removed', fn () => $this->store()->remove($deposit->id, 0));
        self::assertSame(['b.csv'], $this->files($deposit->id));
        self::assertSame(1, $this->filesOnDisk());
    }

    public function testAFileCannotBeRemovedOnceSomethingHasReadTheDeposit(): void
    {
        $deposit = $this->deposit([$this->csv('a.csv', 'a'), $this->csv('b.csv', 'b')]);
        $this->analysisRun($deposit->id, 'done');

        $this->assertRefused('Files can no longer be removed from this deposit.', fn () => $this->store()->remove($deposit->id, 0));
        self::assertSame(['a.csv', 'b.csv'], $this->files($deposit->id));
        self::assertSame(2, $this->filesOnDisk());
    }

    public function testAFileOfAnotherFolderIsNeverDeletedByARemoval(): void
    {
        $outside = $this->writeFile('outside.csv', "Ref\nA1\n");
        $deposit = (new DepositRepository())->create(null, 'Acme', [
            new DepositedFile($outside, 'outside.csv', 10, str_repeat('a', 64)),
            new DepositedFile($outside.'.copy', 'copy.csv', 10, str_repeat('b', 64)),
        ], null);

        $this->store()->remove($deposit->id, 0);

        self::assertFileExists($outside, 'a path outside the store is forgotten, not deleted');
        self::assertSame(['copy.csv'], $this->files($deposit->id));
    }

    public function testAddedFilesAreReadWithTheSheetsTheModelNames(): void
    {
        $model = $this->savedModel();
        $deposit = $this->store()->store([$this->workbookUpload('acme_tarif_2026.xlsx', [['Référence', 'Désignation'], ['A1', 'Chair']])], $model->id, null, null);
        $wide = [array_map(static fn (int $position): string => "C$position", range(1, 201))];

        $this->assertRefused('The file "%name%" has more than %max% columns', fn () => $this->store()->add($deposit->id, [$this->workbookUpload('acme_tarif_2027.xlsx', $wide)]), ['%max%' => '200']);

        $added = $this->store()->add($deposit->id, [$this->workbookUpload('acme_tarif_2028.xlsx', [['Référence', 'Désignation'], ['A2', 'Table']])]);

        self::assertSame(['Référence', 'Désignation'], $added->files[1]->headers);
        self::assertSame(['Tarif'], $added->files[1]->sheets);
    }

    public function testAnAnalysisStartedWhileTheFilesAreBeingCopiedRefusesTheSendAndKeepsNone(): void
    {
        $deposit = $this->deposit();
        $before = $this->filesOnDisk();
        $race = new RacingUpload($this->csv('late.csv', 'late'), fn () => $this->analysisRun($deposit->id, 'queued'));

        $this->assertRefused('Files can no longer be added to this deposit.', fn () => $this->store()->add($deposit->id, [$race]));

        self::assertTrue($race->raced);
        self::assertSame(['first.csv'], $this->files($deposit->id));
        self::assertSame($before, $this->filesOnDisk(), 'the copy made before the refusal is removed');
    }

    public function testTheSameFileAddedByAnotherSendWhileTheFilesAreBeingCopiedIsKeptOnce(): void
    {
        $deposit = $this->deposit();
        $race = new RacingUpload($this->csv('same.csv', 'same'), fn () => $this->store()->add($deposit->id, [$this->csv('same-too.csv', 'same')]));

        $after = $this->store()->add($deposit->id, [$race]);

        self::assertTrue($race->raced);
        self::assertSame(['first.csv', 'same-too.csv'], array_map(static fn (DepositedFile $file): string => $file->name, $after->files));
        self::assertSame(2, $this->filesOnDisk(), 'the copy of the slower send is removed');
    }

    public function testTwoSendsThatTogetherCrossTheLimitDoNotBothPass(): void
    {
        $ninetyEight = [];

        for ($number = 1; $number <= 98; ++$number) {
            $ninetyEight[] = $this->csv("n$number.csv", "n$number");
        }

        $deposit = $this->deposit($ninetyEight);
        $race = new RacingUpload($this->csv('x1.csv', 'x1'), fn () => $this->store()->add($deposit->id, [$this->csv('y1.csv', 'y1'), $this->csv('y2.csv', 'y2')]));

        $this->assertRefused('Choose between 1 and %max% files', fn () => $this->store()->add($deposit->id, [$race, $this->csv('x2.csv', 'x2')]), ['%max%' => '100']);

        self::assertTrue($race->raced);
        self::assertCount(100, (new DepositRepository())->find($deposit->id)->files);
        self::assertSame(100, $this->filesOnDisk());
    }
}

/**
 * An upload that does something the second time its extension is read: the store reads it once to check the file and
 * once to keep it, between the two another request may have changed the deposit.
 */
final class RacingUpload extends UploadedFile
{
    public bool $raced = false;
    private int $reads = 0;

    public function __construct(UploadedFile $upload, private readonly \Closure $race)
    {
        parent::__construct($upload->getPathname(), $upload->getClientOriginalName(), null, null, true);
    }

    public function getClientOriginalExtension(): string
    {
        if (2 === ++$this->reads) {
            $this->raced = true;
            ($this->race)();
        }

        return parent::getClientOriginalExtension();
    }
}
