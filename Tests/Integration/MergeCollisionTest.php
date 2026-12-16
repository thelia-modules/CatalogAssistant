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

namespace CatalogAssistant\Tests\Integration;

use CatalogAssistant\Deposit\DepositFolders;
use CatalogAssistant\Merge\CollisionStore;
use CatalogAssistant\Merge\DepositMerger;
use CatalogAssistant\Merge\MergeReport;
use CatalogAssistant\Merge\ReaderFactoryWorkSourceOpener;
use CatalogAssistant\Merge\RepeatedReferences;
use CatalogAssistant\Merge\WorkFileBuilder;
use CatalogAssistant\Merge\WorkFileStore;
use CatalogAssistant\Merge\WorkTable;
use CatalogAssistant\Supplier\FileDefinition;
use CatalogAssistant\Supplier\FileLayout;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Tests\TemporaryDirectory;
use CsvImporter\Reader\CsvFileReader;
use CsvImporter\Reader\ReaderFactory;
use Thelia\Test\IntegrationTestCase;

final class MergeCollisionTest extends IntegrationTestCase
{
    use TemporaryDirectory {
        tearDown as private removeTemporaryDirectory;
    }

    private function builder(): WorkFileBuilder
    {
        $table = new WorkTable();

        return new WorkFileBuilder(
            new DepositMerger($table, new ReaderFactoryWorkSourceOpener(new ReaderFactory())),
            $table,
            new WorkFileStore($this->directory()),
        );
    }

    private function model(FileDefinition ...$files): SupplierModelDefinition
    {
        return new SupplierModelDefinition('Test supplier', 1, [], array_values($files), 'REF', null, ['columns' => []], ['families' => [], 'attributeValues' => [], 'units' => []], '');
    }

    private function wide(string $role, string $pattern): FileDefinition
    {
        return new FileDefinition($role, FileLayout::Wide, 'REF', $pattern);
    }

    private function long(string $role, string $pattern, ?array $keep = null): FileDefinition
    {
        return new FileDefinition($role, FileLayout::Long, 'REF', $pattern, null, 'NAME', 'VALUE', $keep);
    }

    /**
     * @return list<array<string, string>>
     */
    private function rowsOf(string $path): array
    {
        return array_map(static fn ($row): array => $row->cells, iterator_to_array((new CsvFileReader($path))->rows(), false));
    }

    public function testTheMainFileKeepsAColumnTheOtherFilesGiveToo(): void
    {
        $tariff = $this->writeFile('tariff.csv', "REF;GROUP\nA1;0100-HELMET\nB2;0100-GLOVE\n");
        $book = $this->writeFile('book.csv', "REF;GROUP;TEXT\nA1;HELMET;Jet\nB2;GLOVE;Mitt\n");

        $built = $this->builder()->build($this->model($this->wide('tariff', 'tariff.csv'), $this->wide('book', 'book.csv')), [$tariff, $book]);

        self::assertSame(
            [['REF' => 'A1', 'GROUP' => '0100-HELMET', 'TEXT' => 'Jet'], ['REF' => 'B2', 'GROUP' => '0100-GLOVE', 'TEXT' => 'Mitt']],
            $this->rowsOf($built->path),
        );
        self::assertSame(['REF', 'GROUP', 'TEXT'], $built->report->columns);
    }

    public function testBetweenTwoSecondaryFilesTheFirstOfTheModelKeepsTheColumnWhateverTheOrderOfThePaths(): void
    {
        $tariff = $this->writeFile('tariff.csv', "REF;PRICE\nA1;10\n");
        $second = $this->writeFile('second.csv', "REF;COLOR\nA1;from-second\n");
        $third = $this->writeFile('third.csv', "REF;COLOR\nA1;from-third\n");
        $model = $this->model($this->wide('tariff', 'tariff.csv'), $this->wide('second', 'second.csv'), $this->wide('third', 'third.csv'));

        $built = $this->builder()->build($model, [$third, $second, $tariff]);

        self::assertSame('from-second', $this->rowsOf($built->path)[0]['COLOR']);
        $collision = $built->report->collisions()[0];
        self::assertSame(['COLOR', 'second.csv', ['third.csv'], 1], [$collision->column, $collision->keptBy, $collision->ignoredFiles, $collision->ignoredCells]);
    }

    public function testACharacteristicNamedLikeAColumnOfAWideFileIsAColumnApart(): void
    {
        $tariff = $this->writeFile('tariff.csv', "REF;LENGTH\nA1;150.000\nB2;90.000\n");
        $specification = $this->writeFile('specification.csv', "REF;NAME;VALUE\nA1;LENGTH;38,1 cm\nA1;COLOR;Black\nB2;LENGTH;12 cm\n");

        $built = $this->builder()->build($this->model($this->wide('tariff', 'tariff.csv'), $this->long('specification', 'specification.csv')), [$tariff, $specification]);

        self::assertSame(['REF', 'LENGTH', 'LENGTH (feature)', 'COLOR'], (new CsvFileReader($built->path))->headers());
        self::assertSame(
            [
                ['REF' => 'A1', 'LENGTH' => '150.000', 'LENGTH (feature)' => '38,1 cm', 'COLOR' => 'Black'],
                ['REF' => 'B2', 'LENGTH' => '90.000', 'LENGTH (feature)' => '12 cm', 'COLOR' => ''],
            ],
            $this->rowsOf($built->path),
        );
    }

    public function testACharacteristicNamedLikeTheJoinKeyIsAColumnApart(): void
    {
        $tariff = $this->writeFile('tariff.csv', "REF;PRICE\nA1;10\n");
        $specification = $this->writeFile('specification.csv', "REF;NAME;VALUE\nA1;REF;legacy-1\n");

        $built = $this->builder()->build($this->model($this->wide('tariff', 'tariff.csv'), $this->long('specification', 'specification.csv')), [$tariff, $specification]);

        self::assertSame([['REF' => 'A1', 'PRICE' => '10', 'REF (feature)' => 'legacy-1']], $this->rowsOf($built->path));
    }

    public function testTheFeatureColumnNeverTakesTheNameOfAColumnOfAWideFile(): void
    {
        $tariff = $this->writeFile('tariff.csv', "REF;LENGTH;LENGTH (feature)\nA1;1;2\n");
        $specification = $this->writeFile('specification.csv', "REF;NAME;VALUE\nA1;LENGTH;3\n");

        $built = $this->builder()->build($this->model($this->wide('tariff', 'tariff.csv'), $this->long('specification', 'specification.csv')), [$tariff, $specification]);

        self::assertSame([['REF' => 'A1', 'LENGTH' => '1', 'LENGTH (feature)' => '2', 'LENGTH (feature) (feature)' => '3']], $this->rowsOf($built->path));
    }

    public function testSeveralValuesOfOneCharacteristicStillJoinWithAPipeInOrdinaryAndInRenamedColumns(): void
    {
        $tariff = $this->writeFile('tariff.csv', "REF;LENGTH\nA1;150.000\n");
        $specification = $this->writeFile('specification.csv', "REF;NAME;VALUE\nA1;LENGTH;38 cm\nA1;LENGTH;15 in\nA1;COLOR;Black\nA1;COLOR;Red\nA1;COLOR;Black\n");

        $built = $this->builder()->build($this->model($this->wide('tariff', 'tariff.csv'), $this->long('specification', 'specification.csv')), [$tariff, $specification]);

        self::assertSame([['REF' => 'A1', 'LENGTH' => '150.000', 'LENGTH (feature)' => '38 cm|15 in', 'COLOR' => 'Black|Red']], $this->rowsOf($built->path));
        self::assertSame(2, $built->report->collisions()[0]->featureCells);
    }

    public function testTheNameWhitelistOfALongFileIsReadOnTheNameAsTheFileGivesIt(): void
    {
        $tariff = $this->writeFile('tariff.csv', "REF;LENGTH\nA1;150.000\n");
        $specification = $this->writeFile('specification.csv', "REF;NAME;VALUE\nA1;LENGTH;38 cm\nA1;COLOR;Black\n");

        $built = $this->builder()->build($this->model($this->wide('tariff', 'tariff.csv'), $this->long('specification', 'specification.csv', ['LENGTH'])), [$tariff, $specification]);

        self::assertSame([['REF' => 'A1', 'LENGTH' => '150.000', 'LENGTH (feature)' => '38 cm']], $this->rowsOf($built->path));
    }

    public function testACharacteristicMeetsAWideFileThatComesAfterItInTheModel(): void
    {
        $tariff = $this->writeFile('tariff.csv', "REF;GROUP;LENGTH\nA1;0100-HELMET;150.000\n");
        $specification = $this->writeFile('specification.csv', "REF;NAME;VALUE\nA1;LENGTH;38,1 cm\nA1;GROUP;Helmets\nA1;SIZE;M\n");
        $book = $this->writeFile('book.csv', "REF;GROUP;SIZE\nA1;HELMET;L\n");
        $model = $this->model($this->wide('tariff', 'tariff.csv'), $this->long('specification', 'specification.csv'), $this->wide('book', 'book.csv'));

        $built = $this->builder()->build($model, [$tariff, $specification, $book]);

        self::assertSame(
            [['REF' => 'A1', 'GROUP' => '0100-HELMET', 'LENGTH' => '150.000', 'LENGTH (feature)' => '38,1 cm', 'GROUP (feature)' => 'Helmets', 'SIZE (feature)' => 'M', 'SIZE' => 'L']],
            $this->rowsOf($built->path),
        );
    }

    public function testTheReportCountsEachCollidingColumnWithItsFilesAndCells(): void
    {
        $tariff = $this->writeFile('tariff.csv', "REF;GROUP;LENGTH\nA1;0100-HELMET;150.000\nB2;0100-GLOVE;90.000\n");
        $specification = $this->writeFile('specification.csv', "REF;NAME;VALUE\nA1;LENGTH;38,1 cm\nB2;LENGTH;12 cm\nB2;LENGTH;13 cm\n");
        $book = $this->writeFile('book.csv', "REF;GROUP\nA1;HELMET\nB2;GLOVE\nC3;SOCK\n");
        $model = $this->model($this->wide('tariff', 'tariff.csv'), $this->long('specification', 'specification.csv'), $this->wide('book', 'book.csv'));

        $collisions = $this->builder()->build($model, [$tariff, $specification, $book])->report->collisions();

        self::assertSame(
            [
                ['column' => 'LENGTH', 'keptBy' => 'tariff.csv', 'ignoredFiles' => [], 'ignoredCells' => 0, 'featureColumn' => 'LENGTH (feature)', 'featureFiles' => ['specification.csv'], 'featureCells' => 3],
                ['column' => 'GROUP', 'keptBy' => 'tariff.csv', 'ignoredFiles' => ['book.csv'], 'ignoredCells' => 2, 'featureColumn' => null, 'featureFiles' => [], 'featureCells' => 0],
            ],
            array_map(static fn ($collision): array => $collision->toArray(), $collisions),
        );
    }

    public function testNoCollisionWhenTheColumnsOfTheFilesAreDistinctOrTheSecondFileHasNoValueInIt(): void
    {
        $tariff = $this->writeFile('tariff.csv', "REF;GROUP\nA1;0100-HELMET\n");
        $book = $this->writeFile('book.csv', "REF;GROUP;TEXT\nA1;;Jet\n");

        $report = $this->builder()->build($this->model($this->wide('tariff', 'tariff.csv'), $this->wide('book', 'book.csv')), [$tariff, $book])->report;

        self::assertSame([], $report->collisions());
    }

    public function testTheFilesOfOneDefinitionNeverCollideWithEachOther(): void
    {
        $tariff = $this->writeFile('tariff.csv', "REF;PRICE\nA1;10\nB2;20\n");
        $first = $this->writeFile('book_1.csv', "REF;GROUP\nA1;HELMET\n");
        $second = $this->writeFile('book_2.csv', "REF;GROUP\nB2;GLOVE\n");

        $built = $this->builder()->build($this->model($this->wide('tariff', 'tariff.csv'), $this->wide('book', 'book_*.csv')), [$tariff, $first, $second]);

        self::assertSame(['HELMET', 'GLOVE'], array_column($this->rowsOf($built->path), 'GROUP'));
        self::assertSame([], $built->report->collisions());
    }

    private function storeFolder(string $name = 'a'): string
    {
        $folder = $this->directory().'/var/catalog-assistant/deposits/'.str_repeat($name, 32);
        is_dir($folder) || mkdir($folder, 0o700, true);

        return $folder;
    }

    private function collisionStore(): CollisionStore
    {
        return new CollisionStore(new DepositFolders($this->directory()));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory().'/var/catalog-assistant/deposits/*/*') ?: [] as $file) {
            is_file($file) && unlink($file);
        }

        foreach (glob($this->directory().'/var/catalog-assistant/deposits/*') ?: [] as $folder) {
            @rmdir($folder);
        }

        @rmdir($this->directory().'/var/catalog-assistant/deposits');

        $this->removeTemporaryDirectory();
    }

    public function testTheCollisionsOfTheLastMergeAreRememberedForTheSameFilesAndTheSameModelOnly(): void
    {
        $folder = $this->storeFolder();
        $tariff = $this->writeFile('tariff.csv', "REF;GROUP\nA1;0100-HELMET\n");
        $book = $this->writeFile('book.csv', "REF;GROUP\nA1;HELMET\n");
        $model = $this->model($this->wide('tariff', 'tariff.csv'), $this->wide('book', 'book.csv'));
        $store = $this->collisionStore();
        $tariff = $this->moved($tariff, $folder);
        $book = $this->moved($book, $folder);

        $store->remember($model, [$tariff, $book], $this->builder()->build($model, [$tariff, $book])->report);

        $remembered = $store->recall($model, [$tariff, $book]);
        self::assertSame(['GROUP', 'tariff.csv', ['book.csv'], 1], [$remembered[0]->column, $remembered[0]->keptBy, $remembered[0]->ignoredFiles, $remembered[0]->ignoredCells]);
        self::assertSame([], $store->recall($model, [$book, $tariff]), 'another list of files');
        self::assertSame([], $store->recall($this->model($this->wide('tariff', 'tariff.csv')), [$tariff, $book]), 'another model');

        file_put_contents($book, "REF;GROUP;MORE\nA1;HELMET;x\n");
        self::assertSame([], $store->recall($model, [$tariff, $book]), 'a file that changed');
    }

    public function testAMergeWithoutCollisionForgetsTheCollisionsOfThePreviousOne(): void
    {
        $folder = $this->storeFolder();
        $tariff = $this->moved($this->writeFile('tariff.csv', "REF;GROUP\nA1;0100-HELMET\n"), $folder);
        $book = $this->moved($this->writeFile('book.csv', "REF;GROUP\nA1;HELMET\n"), $folder);
        $model = $this->model($this->wide('tariff', 'tariff.csv'), $this->wide('book', 'book.csv'));
        $store = $this->collisionStore();
        $store->remember($model, [$tariff, $book], $this->builder()->build($model, [$tariff, $book])->report);
        self::assertCount(1, $store->recall($model, [$tariff, $book]));
        self::assertSame([$folder.'/'.CollisionStore::FILE], glob($folder.'/'.CollisionStore::FILE));
        self::assertSame('0600', substr(\sprintf('%o', fileperms($folder.'/'.CollisionStore::FILE)), -4));

        $clean = $this->moved($this->writeFile('book.csv', "REF;TEXT\nA1;Jet\n"), $folder);
        $store->remember($model, [$tariff, $clean], $this->builder()->build($model, [$tariff, $clean])->report);
        self::assertSame([], $store->recall($model, [$tariff, $clean]));
        self::assertSame([], glob($folder.'/'.CollisionStore::FILE));
    }

    public function testNothingIsKeptNextToFilesThatLiveOutsideTheStore(): void
    {
        $tariff = $this->writeFile('tariff.csv', "REF;GROUP\nA1;0100-HELMET\n");
        $book = $this->writeFile('book.csv', "REF;GROUP\nA1;HELMET\n");
        $model = $this->model($this->wide('tariff', 'tariff.csv'), $this->wide('book', 'book.csv'));
        $store = $this->collisionStore();

        $store->remember($model, [$tariff, $book], $this->builder()->build($model, [$tariff, $book])->report);

        self::assertFileDoesNotExist($this->directory().'/'.CollisionStore::FILE);
        self::assertSame([], $store->recall($model, [$tariff, $book]));
    }

    public function testTheReportIsKeptInTheFolderOfTheStoreWhenAFileOfTheDepositLivesElsewhere(): void
    {
        $folder = $this->storeFolder();
        $tariff = $this->writeFile('tariff.csv', "REF;GROUP\nA1;0100-HELMET\n");
        $book = $this->moved($this->writeFile('book.csv', "REF;GROUP\nA1;HELMET\n"), $folder);
        $model = $this->model($this->wide('tariff', 'tariff.csv'), $this->wide('book', 'book.csv'));
        $store = $this->collisionStore();

        $store->remember($model, [$tariff, $book], $this->builder()->build($model, [$tariff, $book])->report);

        self::assertFileExists($folder.'/'.CollisionStore::FILE);
        self::assertFileDoesNotExist($this->directory().'/'.CollisionStore::FILE);
        self::assertCount(1, $store->recall($model, [$tariff, $book]));
    }

    public function testRemovingTheFolderReportAlsoRemovesATemporaryCopyLeftByAKilledProcess(): void
    {
        $folder = $this->storeFolder();
        file_put_contents($folder.'/'.CollisionStore::FILE, '{}');
        file_put_contents($folder.'/'.CollisionStore::FILE.'.0a1b2c3d.tmp', '{');
        file_put_contents($folder.'/other.csv', 'x');

        CollisionStore::remove($folder);

        self::assertSame([$folder.'/other.csv'], glob($folder.'/*'));
    }

    private function moved(string $path, string $folder): string
    {
        $target = $folder.'/'.basename($path);
        rename($path, $target);

        return $target;
    }

    public function testTheFirstFileGivingAColumnKeepsItBetweenTwoFilesOfTheSameDefinition(): void
    {
        $first = $this->writeFile('tariff_1.csv', "REF;PRICE\nA1;10\n");
        $second = $this->writeFile('tariff_2.csv', "REF;PRICE\nA1;12\nB2;20\n");

        $built = $this->builder()->build($this->model($this->wide('tariff', 'tariff_*.csv')), [$first, $second]);

        self::assertSame([['REF' => 'A1', 'PRICE' => '10'], ['REF' => 'B2', 'PRICE' => '20']], $this->rowsOf($built->path));
        self::assertSame([['PRICE', 'tariff_1.csv', ['tariff_2.csv'], 1]], array_map(static fn ($collision): array => [$collision->column, $collision->keptBy, $collision->ignoredFiles, $collision->ignoredCells], $built->report->collisions()));
    }

    public function testTheFirstFileKeepsItAmongSeveralSecondaryFilesOfTheSameDefinition(): void
    {
        $tariff = $this->writeFile('tariff.csv', "REF;PRICE\nA1;10\n");
        $first = $this->writeFile('book_1.csv', "REF;GROUP\nA1;FROM1\n");
        $second = $this->writeFile('book_2.csv', "REF;GROUP\nA1;FROM2\n");

        $built = $this->builder()->build($this->model($this->wide('tariff', 'tariff.csv'), $this->wide('book', 'book_*.csv')), [$tariff, $first, $second]);

        self::assertSame([['REF' => 'A1', 'PRICE' => '10', 'GROUP' => 'FROM1']], $this->rowsOf($built->path));
        self::assertSame(1, $built->report->collisions()[0]->ignoredCells);
    }

    public function testAnArticleRepeatedInOneFileKeepsItsFirstLineWhateverTheFile(): void
    {
        $tariff = $this->writeFile('tariff.csv', "REF;GROUP\nA1;FIRST\nA1;LAST\n");
        $book = $this->writeFile('book.csv', "REF;OTHER\nA1;x\nA1;y\n");

        $built = $this->builder()->build($this->model($this->wide('tariff', 'tariff.csv'), $this->wide('book', 'book.csv')), [$tariff, $book]);

        self::assertSame([['REF' => 'A1', 'GROUP' => 'FIRST', 'OTHER' => 'x']], $this->rowsOf($built->path));
        self::assertSame([], $built->report->collisions(), 'two lines of one file are not a collision between files');
    }

    public function testAnArticleRepeatedInASecondaryFileIsNoCollisionEvenWhenItsLinesAreInDifferentSlices(): void
    {
        $lines = ["REF;GROUP\nA1;FIRST"];

        for ($line = 0; $line < WorkTable::INSERT_CHUNK; ++$line) {
            $lines[] = 'F'.$line.';filler';
        }

        $lines[] = 'A1;LAST';
        $tariff = $this->writeFile('tariff.csv', "REF;GROUP\nZ9;0100-GLOVE\n");
        $book = $this->writeFile('book.csv', implode("\n", $lines)."\n");

        $built = $this->builder()->build($this->model($this->wide('tariff', 'tariff.csv'), $this->wide('book', 'book.csv')), [$tariff, $book]);

        self::assertSame('FIRST', array_column($this->rowsOf($built->path), 'GROUP', 'REF')['A1']);
        self::assertSame([], $built->report->collisions());
    }

    public function testTheCollisionNamesTheFileThatWroteTheKeptCellAndTheFileThatLost(): void
    {
        $tariff = $this->writeFile('tariff.csv', "REF;GROUP\nB2;0100-GLOVE\n");
        $first = $this->writeFile('book_1.csv', "REF;GROUP\nA1;X\nB2;FROM-FIRST\n");
        $second = $this->writeFile('book_2.csv', "REF;GROUP\nA1;Y\nB2;FROM-SECOND\n");
        $model = $this->model($this->wide('tariff', 'tariff.csv'), $this->wide('book', 'book_*.csv'));

        $built = $this->builder()->build($model, [$tariff, $first, $second]);

        self::assertSame([['REF' => 'A1', 'GROUP' => 'X'], ['REF' => 'B2', 'GROUP' => '0100-GLOVE']], $this->rowsOf($built->path));
        self::assertSame(
            [
                ['GROUP', 'tariff.csv', ['book_1.csv', 'book_2.csv'], 2],
                ['GROUP', 'book_1.csv', ['book_2.csv'], 1],
            ],
            array_map(static fn ($collision): array => [$collision->column, $collision->keptBy, $collision->ignoredFiles, $collision->ignoredCells], $built->report->collisions()),
        );
    }

    public function testAnArticleTheMainFileDoesNotKnowTakesTheValueOfTheNextFile(): void
    {
        $tariff = $this->writeFile('tariff.csv', "REF;GROUP\n10001;0100-HELMET\n");
        $book = $this->writeFile('book.csv', "REF;GROUP\n10001;HELMET\n10002;HELMET\n");

        $built = $this->builder()->build($this->model($this->wide('tariff', 'tariff.csv'), $this->wide('book', 'book.csv')), [$tariff, $book]);

        self::assertSame([['REF' => '10001', 'GROUP' => '0100-HELMET'], ['REF' => '10002', 'GROUP' => 'HELMET']], $this->rowsOf($built->path));
        self::assertSame(1, $built->report->collisions()[0]->ignoredCells);
    }

    public function testAMainFileThatHasNoValueForAnArticleLetsTheNextFileFillTheCell(): void
    {
        $tariff = $this->writeFile('tariff.csv', "REF;GROUP\n10001;\n");
        $book = $this->writeFile('book.csv', "REF;GROUP\n10001;HELMET\n");

        $built = $this->builder()->build($this->model($this->wide('tariff', 'tariff.csv'), $this->wide('book', 'book.csv')), [$tariff, $book]);

        self::assertSame([['REF' => '10001', 'GROUP' => 'HELMET']], $this->rowsOf($built->path));
        self::assertSame([], $built->report->collisions());
    }

    public function testTwoFilesThatGiveTheSameValueAreNotACollision(): void
    {
        $tariff = $this->writeFile('tariff.csv', "REF;GROUP\n10001;HELMET\n10002;GLOVE\n");
        $book = $this->writeFile('book.csv', "REF;GROUP\n10001;HELMET\n10002;MITT\n");

        $built = $this->builder()->build($this->model($this->wide('tariff', 'tariff.csv'), $this->wide('book', 'book.csv')), [$tariff, $book]);

        self::assertSame(['HELMET', 'GLOVE'], array_column($this->rowsOf($built->path), 'GROUP'));
        self::assertSame(1, $built->report->collisions()[0]->ignoredCells);
    }

    public function testTheKeepingOfExistingCellsHoldsAcrossSlicesOfTheInsert(): void
    {
        $lines = ['REF;GROUP'];
        $others = ['REF;GROUP'];

        for ($line = 0; $line < WorkTable::INSERT_CHUNK * 2 + 7; ++$line) {
            $lines[] = 'A'.$line.';main';
            $others[] = 'A'.$line.';other';
        }

        $others[] = 'Z1;other';
        $tariff = $this->writeFile('tariff.csv', implode("\n", $lines)."\n");
        $book = $this->writeFile('book.csv', implode("\n", $others)."\n");

        $built = $this->builder()->build($this->model($this->wide('tariff', 'tariff.csv'), $this->wide('book', 'book.csv')), [$tariff, $book]);

        $groups = array_count_values(array_column($this->rowsOf($built->path), 'GROUP'));
        self::assertSame(['main' => WorkTable::INSERT_CHUNK * 2 + 7, 'other' => 1], $groups);
        self::assertSame(WorkTable::INSERT_CHUNK * 2 + 7, $built->report->collisions()[0]->ignoredCells);
    }

    /**
     * @return list<array{string, int, list<string>}>
     */
    private function repeated(MergeReport $report): array
    {
        return array_map(static fn (RepeatedReferences $references): array => [$references->file, $references->rows, $references->examples], $report->repeatedReferences());
    }

    public function testTheLinesLeftOutForARepeatedReferenceAreCountedByFileWithExamples(): void
    {
        $tariff = $this->writeFile('tarif.csv', "REF;PRIX\nA1;10\nB1;20\nA1;11\nA1;12\nC1;5\nB1;21\n");

        $built = $this->builder()->build($this->model($this->wide('tariff', 'tarif.csv')), [$tariff]);

        self::assertSame([['REF' => 'A1', 'PRIX' => '10'], ['REF' => 'B1', 'PRIX' => '20'], ['REF' => 'C1', 'PRIX' => '5']], $this->rowsOf($built->path));
        self::assertSame([['tarif.csv', 3, ['A1', 'B1']]], $this->repeated($built->report));
    }

    public function testAFileWithoutRepeatedReferenceReportsNothing(): void
    {
        $tariff = $this->writeFile('tarif.csv', "REF;PRIX\nA1;10\nB1;20\n");

        self::assertSame([], $this->builder()->build($this->model($this->wide('tariff', 'tarif.csv')), [$tariff])->report->repeatedReferences());
    }

    public function testTwoFilesGivingTheSameReferenceAreTheJoinNotARepetition(): void
    {
        $tariff = $this->writeFile('tarif.csv', "REF;PRIX\nA1;10\nB1;20\n");
        $book = $this->writeFile('book.csv', "REF;TEXT\nA1;x\nB1;y\n");

        self::assertSame([], $this->builder()->build($this->model($this->wide('tariff', 'tarif.csv'), $this->wide('book', 'book.csv')), [$tariff, $book])->report->repeatedReferences());
    }

    public function testAFileInLongLayoutNeverCountsItsRepeatedReferences(): void
    {
        $tariff = $this->writeFile('tarif.csv', "REF;PRIX\nA1;10\n");
        $features = $this->writeFile('features.csv', "REF;NAME;VALUE\nA1;Color;Black\nA1;Size;M\nA1;Weight;2\n");

        self::assertSame([], $this->builder()->build($this->model($this->wide('tariff', 'tarif.csv'), $this->long('features', 'features.csv')), [$tariff, $features])->report->repeatedReferences());
    }

    public function testALineTheFilterRefusesIsNotCountedAndDoesNotHideTheNextLineOfItsReference(): void
    {
        $tariff = $this->writeFile('tarif.csv', "REF;PRIX;STATE\nA1;10;old\nA1;11;new\nA1;12;new\nB1;5;old\n");
        $model = $this->model($this->wide('tariff', 'tarif.csv'));

        $built = $this->builder()->build($model, [$tariff], ['tariff' => static fn (array $cells): bool => 'new' === $cells['STATE']]);

        self::assertSame('11', array_column($this->rowsOf($built->path), 'PRIX', 'REF')['A1']);
        self::assertSame([['tarif.csv', 1, ['A1']]], $this->repeated($built->report));
    }

    public function testTheCountHoldsAcrossSlicesOfTheInsertAndKeepsFiveExamplesInTheOrderOfTheFile(): void
    {
        $lines = ['REF;PRIX'];
        $total = WorkTable::INSERT_CHUNK + 20;

        for ($line = 0; $line < $total; ++$line) {
            $lines[] = 'R'.$line.';1';
        }

        for ($line = $total - 1; $line >= 0; --$line) {
            $lines[] = 'R'.$line.';2';
        }

        $tariff = $this->writeFile('big.csv', implode("\n", $lines)."\n");

        $built = $this->builder()->build($this->model($this->wide('tariff', 'big.csv')), [$tariff]);

        self::assertSame([['big.csv', $total, ['R'.($total - 1), 'R'.($total - 2), 'R'.($total - 3), 'R'.($total - 4), 'R'.($total - 5)]]], $this->repeated($built->report));
        self::assertSame(['1'], array_values(array_unique(array_column($this->rowsOf($built->path), 'PRIX'))));
    }

    public function testEachFileOfTheDepositHasItsOwnCount(): void
    {
        $first = $this->writeFile('tarif_1.csv', "REF;PRIX\nA1;10\nA1;11\n");
        $second = $this->writeFile('tarif_2.csv', "REF;PRIX\nB1;10\nB1;11\nB1;12\nC1;1\n");

        $built = $this->builder()->build($this->model($this->wide('tariff', 'tarif_*.csv')), [$first, $second]);

        self::assertSame([['tarif_1.csv', 1, ['A1']], ['tarif_2.csv', 2, ['B1']]], $this->repeated($built->report));
    }

    public function testTheRepeatedReferencesAreRememberedWithoutAnyColumnCollision(): void
    {
        $folder = $this->storeFolder();
        $tariff = $this->moved($this->writeFile('tarif.csv', "REF;PRIX\nA1;10\nA1;11\n"), $folder);
        $model = $this->model($this->wide('tariff', 'tarif.csv'));
        $store = $this->collisionStore();

        $store->remember($model, [$tariff], $this->builder()->build($model, [$tariff])->report);

        $remembered = $store->recallRepeatedReferences($model, [$tariff]);
        self::assertSame([['tarif.csv', 1, ['A1']]], array_map(static fn (RepeatedReferences $references): array => [$references->file, $references->rows, $references->examples], $remembered));
        self::assertSame([], $store->recall($model, [$tariff]));
        self::assertSame([], $store->recallRepeatedReferences($this->model($this->wide('tariff', 'tarif.csv'), $this->wide('book', 'book.csv')), [$tariff]), 'another model');

        file_put_contents($tariff, "REF;PRIX\nA1;10\n");
        $store->remember($model, [$tariff], $this->builder()->build($model, [$tariff])->report);
        self::assertSame([], $store->recallRepeatedReferences($model, [$tariff]));
        self::assertFileDoesNotExist($folder.'/'.CollisionStore::FILE);
    }
}
