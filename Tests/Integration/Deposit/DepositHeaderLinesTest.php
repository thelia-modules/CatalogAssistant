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
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class DepositHeaderLinesTest extends DepositTestCase
{
    private function mergedWorkbook(): UploadedFile
    {
        $options = new Options();
        $options->mergeCells(1, 1, 3, 1);
        $path = $this->directory().'/upload-'.bin2hex(random_bytes(4)).'.xlsx';
        $writer = new Writer($options);
        $writer->openToFile($path);

        foreach ([['REF', 'Dimensions', '', '', 'Prix'], ['', 'Longueur', 'Largeur', 'Poids', 'HT'], ['A1', '10', '5', '2,5', '12,00']] as $line) {
            $writer->addRow(new Row(array_map(static fn (string $value): Cell => Cell::fromValue($value), $line)));
        }

        $writer->close();

        return new UploadedFile($path, 'tarif.xlsx', null, null, true);
    }

    public function testAWorkbookWithMergedGroupsIsAcceptedAndKeepsTheHeadersOfItsTwoLines(): void
    {
        $deposit = $this->store()->store([$this->mergedWorkbook()], null, 'Acme', null);

        self::assertSame(['REF', 'Dimensions Longueur', 'Dimensions Largeur', 'Dimensions Poids', 'Prix HT'], $deposit->files[0]->headers);
    }

    public function testATextFileOnTwoHeaderLinesKeepsBothReadings(): void
    {
        $deposit = $this->store()->store([$this->upload('tarif.csv', "REF;Dimensions;;;Prix\n;Longueur;Largeur;Poids;HT\nA1;10;5;2,5;12,00\n")], null, 'Acme', null);

        self::assertSame(['REF', 'Dimensions', 'Prix'], $deposit->files[0]->headers);
        self::assertSame(['REF', 'Dimensions Longueur', 'Dimensions Largeur', 'Dimensions Poids', 'Prix HT'], $deposit->files[0]->twoLineHeaders);
    }

    public function testTheTwoLineReadingSurvivesTheStoredFormAndAnOldFormWithoutItIsStillRead(): void
    {
        $file = new DepositedFile('/x/a.csv', 'a.csv', 10, str_repeat('a', 64), ['REF'], [], ['REF', 'A B']);
        $stored = $file->toArray();

        self::assertEquals($file, DepositedFile::fromArray($stored));
        unset($stored['twoLineHeaders']);
        self::assertNull(DepositedFile::fromArray($stored)->twoLineHeaders);
        self::assertSame(['REF'], DepositedFile::fromArray($stored)->headers);
    }

    public function testAPlainFileKeepsItsFirstLineAsItsHeaders(): void
    {
        $deposit = $this->store()->store([$this->upload('tarif.csv', "REF;Prix\nA1;12\n")], null, 'Acme', null);

        self::assertSame(['REF', 'Prix'], $deposit->files[0]->headers);
        self::assertNull($deposit->files[0]->twoLineHeaders);
    }
}
