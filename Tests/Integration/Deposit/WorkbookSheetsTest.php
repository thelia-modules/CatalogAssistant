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

use CatalogAssistant\Deposit\WorkbookSheets;
use CsvImporter\Reader\UnreadableFileException;

final class WorkbookSheetsTest extends DepositTestCase
{
    public function testTheSheetsAreListedInTheOrderOfTheWorkbook(): void
    {
        $upload = $this->sheetsUpload('a.xlsx', ['Tarif' => [['Ref']], 'R&D "2026"' => [['Ref']], 'Stock' => [['Ref']]]);

        self::assertSame(['Tarif', 'R&D "2026"', 'Stock'], (new WorkbookSheets())->of($upload->getPathname()));
    }

    public function testMoreSheetsThanTheLimitAreRefused(): void
    {
        $sheets = [];

        foreach (range(1, WorkbookSheets::MAX_SHEETS + 1) as $position) {
            $sheets['S'.$position] = [['Ref']];
        }

        $this->expectException(UnreadableFileException::class);
        $this->expectExceptionMessage('The workbook holds more than %max% sheets');

        (new WorkbookSheets())->of($this->sheetsUpload('a.xlsx', $sheets)->getPathname());
    }

    public function testAFileThatIsNotAWorkbookIsRefused(): void
    {
        $this->expectException(UnreadableFileException::class);

        (new WorkbookSheets())->of($this->writeFile('not.xlsx', 'this is not a workbook'));
    }
}
