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

use CatalogAssistant\Analysis\FileSampler;
use CatalogAssistant\Deposit\DepositRepository;
use CatalogAssistant\Deposit\DepositStore;
use CatalogAssistant\Merge\ReaderFactoryWorkSourceOpener;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CatalogAssistant\Tests\TemporaryDirectory;
use CatalogAssistant\Tests\Unit\Supplier\SupplierModelDefinitionTest;
use CsvImporter\Reader\ReaderFactory;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Thelia\Test\IntegrationTestCase;

abstract class DepositTestCase extends IntegrationTestCase
{
    use TemporaryDirectory {
        tearDown as private removeTemporaryDirectory;
        directory as protected;
        writeFile as protected;
    }

    protected function tearDown(): void
    {
        if (null !== $this->temporaryDirectory && is_dir($this->projectDirectory())) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->projectDirectory(), \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
                $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }

            rmdir($this->projectDirectory());
        }

        $this->removeTemporaryDirectory();
    }

    protected function projectDirectory(): string
    {
        return $this->directory().'/project';
    }

    protected function depositsDirectory(): string
    {
        return $this->projectDirectory().'/var/catalog-assistant/deposits';
    }

    /**
     * @return list<string> the folders of the store
     */
    protected function folders(): array
    {
        return glob($this->depositsDirectory().'/*') ?: [];
    }

    protected function store(): DepositStore
    {
        return new DepositStore($this->projectDirectory(), new FileSampler(new ReaderFactoryWorkSourceOpener(new ReaderFactory())), new DepositRepository(), new SupplierModelRepository());
    }

    protected function upload(string $name, string $content): UploadedFile
    {
        $path = $this->directory().'/upload-'.bin2hex(random_bytes(4));
        file_put_contents($path, $content);

        return new UploadedFile($path, $name, null, null, true);
    }

    /**
     * @param list<list<mixed>> $lines
     */
    protected function workbookUpload(string $name, array $lines): UploadedFile
    {
        $path = $this->directory().'/upload-'.bin2hex(random_bytes(4)).'.xlsx';
        $writer = new Writer();
        $writer->openToFile($path);
        $writer->getCurrentSheet()->setName('Tarif');

        foreach ($lines as $line) {
            $writer->addRow(new Row(array_map(static fn (mixed $value): Cell => Cell::fromValue($value), $line)));
        }

        $writer->close();

        return new UploadedFile($path, $name, null, null, true);
    }

    /**
     * @param array<string, list<list<mixed>>> $sheets lines by sheet name, in the order of the workbook
     */
    protected function sheetsUpload(string $name, array $sheets): UploadedFile
    {
        $path = $this->directory().'/upload-'.bin2hex(random_bytes(4)).'.xlsx';
        $writer = new Writer();
        $writer->openToFile($path);
        $first = true;

        foreach ($sheets as $sheetName => $lines) {
            $sheet = $first ? $writer->getCurrentSheet() : $writer->addNewSheetAndMakeItCurrent();
            $sheet->setName((string) $sheetName);
            $first = false;

            foreach ($lines as $line) {
                $writer->addRow(new Row(array_map(static fn (mixed $value): Cell => Cell::fromValue($value), $line)));
            }
        }

        $writer->close();

        return new UploadedFile($path, $name, null, null, true);
    }

    protected function savedModel(): SupplierModelDefinition
    {
        return (new SupplierModelRepository())->save(SupplierModelDefinition::fromArray(SupplierModelDefinitionTest::example()));
    }
}
