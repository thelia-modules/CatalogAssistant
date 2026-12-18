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

namespace CatalogAssistant\Deposit;

use CatalogAssistant\Analysis\DepositInput;
use CatalogAssistant\Analysis\FileSampler;
use CatalogAssistant\FeatureReference\MappingTableStore;
use CatalogAssistant\Merge\CollisionStore;
use CatalogAssistant\Recognition\SupplierRecognizer;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CsvImporter\Reader\UnreadableFileException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Keeps the files of a deposit out of the document root, under names nobody chooses, until they are imported or purged:
 * one folder per deposit, readable by the web user only. The name a merchant gave a file is kept for display and for
 * the name patterns of the supplier model; it is never part of a path.
 */
final readonly class DepositStore
{
    public const MAX_FILES = 100;
    public const MAX_FILE_BYTES = 128 * 1024 * 1024;
    public const MAX_DEPOSIT_BYTES = 2 * 1024 * 1024 * 1024;
    public const MAX_COLUMNS = 200;
    public const MAX_MODEL_NAME_LENGTH = 100;

    private const EXTENSIONS = ['csv', 'txt', 'tsv', 'xlsx'];
    private const MAX_NAME_LENGTH = 120;

    private DepositFolders $folders;

    public function __construct(
        #[Autowire('%kernel.project_dir%')] string $projectDirectory,
        private FileSampler $sampler,
        private DepositRepository $deposits,
        private SupplierModelRepository $models,
        private WorkbookSheets $workbooks = new WorkbookSheets(),
    ) {
        $this->folders = new DepositFolders($projectDirectory);
    }

    /**
     * Keeps the files for a supplier model that exists, or for a new supplier the merchant names. Nothing is kept when
     * the deposit is refused.
     *
     * @param list<UploadedFile> $files
     *
     * @throws DepositRefused
     */
    public function store(array $files, ?int $supplierModelId, ?string $newModelName, ?int $adminId): Deposit
    {
        $modelName = $this->checkedModel($supplierModelId, $newModelName);
        $model = null === $supplierModelId ? null : $this->models->find($supplierModelId);
        $uploads = array_values(array_filter($files, static fn (mixed $file): bool => $file instanceof UploadedFile));

        $this->assertFileCount(\count($uploads));
        $this->checkUploads($uploads);
        $this->assertTotalBytes(array_sum(array_map(static fn (UploadedFile $upload): int => (int) $upload->getSize(), $uploads)));

        $directory = $this->createDirectory();
        $kept = [];

        try {
            foreach ($uploads as $upload) {
                $kept[] = $this->keep($upload, $directory, $model);
            }

            return $this->deposits->create($supplierModelId, $modelName, $kept, $adminId);
        } catch (\Throwable $failure) {
            $this->removeDirectory($directory);

            throw $failure;
        }
    }

    /**
     * Adds files to a deposit nothing has read yet (no analysis alive or done, no simulation, no import). The checks are
     * those of the first deposit, and the limits count the files already there: one file refused refuses them all, and
     * nothing of the send is kept. A file whose content is already in the deposit is left out, so that sending the same
     * packet twice changes nothing.
     *
     * @param list<UploadedFile> $files
     *
     * @throws DepositRefused
     */
    public function add(int $depositId, array $files): Deposit
    {
        $deposit = $this->deposits->find($depositId) ?? throw new DepositRefused('The deposit does not exist');
        $this->assertFilesCanBeAdded($depositId);

        $uploads = array_values(array_filter($files, static fn (mixed $file): bool => $file instanceof UploadedFile));

        if ([] === $uploads) {
            throw new DepositRefused('Choose between 1 and %max% files', ['%max%' => (string) self::MAX_FILES]);
        }

        $this->checkUploads($uploads);

        $known = array_flip(array_map(static fn (DepositedFile $file): string => $file->sha256, $deposit->files));
        $incoming = [];

        foreach ($uploads as $upload) {
            $hash = $this->hashOf($upload->getPathname(), $this->fileName($upload->getClientOriginalName()));

            if (!isset($known[$hash])) {
                $known[$hash] = true;
                $incoming[] = [$upload, $hash];
            }
        }

        if ([] === $incoming) {
            return $deposit;
        }

        $this->assertWithinLimits($deposit->files, array_map(static fn (array $entry): int => (int) $entry[0]->getSize(), $incoming));

        $model = null === $deposit->supplierModelId ? null : $this->models->find($deposit->supplierModelId);
        $directory = $this->ownDirectoryOf($deposit->files[0]->path ?? '') ?? $this->createDirectory();
        $kept = [];

        try {
            foreach ($incoming as [$upload, $hash]) {
                $kept[] = $this->keep($upload, $directory, $model, $hash);
            }

            return $this->deposits->changeFiles($depositId, function (Deposit $current) use ($depositId, &$kept): array {
                $this->assertFilesCanBeAdded($depositId);

                $present = array_flip(array_map(static fn (DepositedFile $file): string => $file->sha256, $current->files));
                $fresh = [];

                foreach ($kept as $file) {
                    if (isset($present[$file->sha256])) {
                        @unlink($file->path);
                    } else {
                        $present[$file->sha256] = true;
                        $fresh[] = $file;
                    }
                }

                $kept = $fresh;
                $this->assertWithinLimits($current->files, array_map(static fn (DepositedFile $file): int => $file->size, $fresh));

                return [...$current->files, ...$fresh];
            });
        } catch (\Throwable $failure) {
            foreach ($kept as $file) {
                @unlink($file->path);
            }

            // Only an empty folder goes: the folder of a deposit that has files stays
            @rmdir($directory);

            throw $failure;
        }
    }

    /**
     * Takes one file out of a deposit nothing has read yet, on the conditions of add(). The last file stays: a deposit
     * has at least one. The hash, when given, must be the one of the file at that position, so that a page read before
     * another change does not remove a file it never showed.
     *
     * @throws DepositRefused
     */
    public function remove(int $depositId, int $fileIndex, ?string $expectedSha256 = null): Deposit
    {
        $removed = null;

        $deposit = $this->deposits->changeFiles($depositId, function (Deposit $current) use ($depositId, $fileIndex, $expectedSha256, &$removed): array {
            $this->assertFilesAreNotBeingRead($depositId);

            if ($this->deposits->filesAreLocked($depositId)) {
                throw new DepositRefused('Files can no longer be removed from this deposit.');
            }

            $file = $current->files[$fileIndex] ?? throw new DepositRefused('The deposit has no such file');

            if (null !== $expectedSha256 && !hash_equals($file->sha256, $expectedSha256)) {
                throw new DepositRefused('The files of the deposit changed: reload the page');
            }

            if (1 === \count($current->files)) {
                throw new DepositRefused('The last file of a deposit cannot be removed');
            }

            $removed = $file;

            return array_values(array_filter($current->files, static fn (DepositedFile $candidate): bool => $candidate !== $file));
        });

        if ($removed instanceof DepositedFile && null !== $this->ownDirectoryOf($removed->path)) {
            @unlink($removed->path);
        }

        return $deposit;
    }

    /**
     * Whether files can still be added to, or taken out of, the deposit.
     */
    public function canChangeFiles(int $depositId): bool
    {
        return !$this->deposits->filesAreLocked($depositId);
    }

    /**
     * Removes the files, the folder and the row of a deposit.
     */
    public function discard(int $depositId): void
    {
        $deposit = $this->deposits->find($depositId);

        if (null === $deposit) {
            return;
        }

        $directories = [];

        foreach ($deposit->files as $file) {
            $directory = $this->ownDirectoryOf($file->path);

            if (null !== $directory) {
                $directories[$directory] = true;
                @unlink($file->path);
            }
        }

        foreach (array_keys($directories) as $directory) {
            CollisionStore::remove($directory);
            MappingTableStore::removeIn($directory);
            @rmdir($directory);
        }

        $this->deposits->delete($depositId);
    }

    /**
     * @throws DepositRefused
     */
    private function checkedModel(?int $supplierModelId, ?string $newModelName): ?string
    {
        $name = null === $newModelName ? '' : $this->cleanText($newModelName);

        if (null !== $supplierModelId && '' !== $name) {
            throw new DepositRefused('Choose either a known supplier or the name of a new one, not both');
        }

        if (null !== $supplierModelId) {
            if (null === $this->models->find($supplierModelId)) {
                throw new DepositRefused('The supplier model does not exist');
            }

            return null;
        }

        if ('' === $name) {
            throw new DepositRefused('Choose a known supplier or give the name of a new one');
        }

        if (mb_strlen($name) > self::MAX_MODEL_NAME_LENGTH) {
            throw new DepositRefused('The name of a supplier has at most %max% characters', ['%max%' => (string) self::MAX_MODEL_NAME_LENGTH]);
        }

        if (null !== $this->models->findByName($name)) {
            throw new DepositRefused('A supplier model is already named "%name%"', ['%name%' => $name]);
        }

        return $name;
    }

    /**
     * @param list<UploadedFile> $uploads
     *
     * @throws DepositRefused
     */
    private function checkUploads(array $uploads): void
    {
        foreach ($uploads as $upload) {
            $name = $this->fileName($upload->getClientOriginalName());

            if (!$upload->isValid()) {
                throw new DepositRefused(\UPLOAD_ERR_INI_SIZE === $upload->getError() || \UPLOAD_ERR_FORM_SIZE === $upload->getError() ? 'The file "%name%" is larger than the server accepts' : 'The file "%name%" could not be uploaded', ['%name%' => $name]);
            }

            if (!\in_array(strtolower($upload->getClientOriginalExtension()), self::EXTENSIONS, true)) {
                throw new DepositRefused('The file "%name%" must be a .csv, .tsv, .txt or .xlsx file', ['%name%' => $name]);
            }

            if ((int) $upload->getSize() > self::MAX_FILE_BYTES) {
                throw new DepositRefused('The file "%name%" is larger than %limit% MB', ['%name%' => $name, '%limit%' => (string) (self::MAX_FILE_BYTES / 1024 / 1024)]);
            }
        }
    }

    /**
     * @throws DepositRefused
     */
    private function assertFileCount(int $count): void
    {
        if ($count < 1 || $count > self::MAX_FILES) {
            throw new DepositRefused('Choose between 1 and %max% files', ['%max%' => (string) self::MAX_FILES]);
        }
    }

    /**
     * @throws DepositRefused
     */
    private function assertTotalBytes(int $bytes): void
    {
        if ($bytes > self::MAX_DEPOSIT_BYTES) {
            throw new DepositRefused('The files are larger than %limit% MB together', ['%limit%' => (string) (self::MAX_DEPOSIT_BYTES / 1024 / 1024)]);
        }
    }

    /**
     * @param list<DepositedFile> $present  the files already in the deposit
     * @param list<int>           $incoming the sizes of the files that join them
     *
     * @throws DepositRefused
     */
    private function assertWithinLimits(array $present, array $incoming): void
    {
        $this->assertFileCount(\count($present) + \count($incoming));
        $this->assertTotalBytes(array_sum(array_map(static fn (DepositedFile $file): int => $file->size, $present)) + array_sum($incoming));
    }

    /**
     * @throws DepositRefused
     */
    private function assertFilesCanBeAdded(int $depositId): void
    {
        $this->assertFilesAreNotBeingRead($depositId);

        if ($this->deposits->filesAreLocked($depositId)) {
            throw new DepositRefused('Files can no longer be added to this deposit.');
        }
    }

    /**
     * @throws DepositRefused
     */
    private function assertFilesAreNotBeingRead(int $depositId): void
    {
        if ($this->deposits->filesAreBeingRead($depositId)) {
            throw new DepositRefused(DepositRepository::FILES_BEING_READ);
        }
    }

    /**
     * @throws DepositRefused
     */
    private function hashOf(string $path, string $name): string
    {
        $hash = hash_file('sha256', $path);

        if (false === $hash) {
            throw new DepositRefused('The file "%name%" could not be stored', ['%name%' => $name]);
        }

        return $hash;
    }

    /**
     * Whether the deposit already holds every one of these files (by content): a packet sent again changes nothing.
     * False for no file at all.
     *
     * @param list<UploadedFile> $files
     */
    public function holdsAll(int $depositId, array $files): bool
    {
        $deposit = $this->deposits->find($depositId);

        if (!$deposit instanceof Deposit || [] === $files) {
            return false;
        }

        $known = array_flip(array_map(static fn (DepositedFile $file): string => $file->sha256, $deposit->files));

        foreach ($files as $file) {
            $hash = @hash_file('sha256', $file->getPathname());

            if (false === $hash || !isset($known[$hash])) {
                return false;
            }
        }

        return true;
    }

    /**
     * @throws DepositRefused
     */
    private function keep(UploadedFile $upload, string $directory, ?SupplierModelDefinition $model, ?string $knownHash = null): DepositedFile
    {
        $name = $this->fileName($upload->getClientOriginalName());
        $workbook = 'xlsx' === strtolower($upload->getClientOriginalExtension());
        $path = $directory.'/'.bin2hex(random_bytes(16)).'.'.($workbook ? 'xlsx' : 'csv');

        if (!@copy($upload->getPathname(), $path)) {
            throw new DepositRefused('The file "%name%" could not be stored', ['%name%' => $name]);
        }

        chmod($path, 0o600);

        try {
            [$headers, $sheets, $twoLineHeaders] = $this->inspect(new DepositInput($path, $name), $workbook, $model);
        } catch (DepositRefused $refused) {
            @unlink($path);

            throw $refused;
        } catch (UnreadableFileException $unreadable) {
            @unlink($path);

            throw new DepositRefused('The file "%name%" cannot be read: %reason%', ['%name%' => $name, '%reason%' => strtr($unreadable->getMessage(), $unreadable->parameters)]);
        }

        $hash = $knownHash ?? hash_file('sha256', $path);

        if (false === $hash) {
            @unlink($path);

            throw new DepositRefused('The file "%name%" could not be stored', ['%name%' => $name]);
        }

        return new DepositedFile($path, $name, (int) filesize($path), $hash, $headers, $sheets, $twoLineHeaders);
    }

    /**
     * Reads the file once, now: the sheets the import will read are all opened, so that a sheet that cannot be read (a
     * formula without a result, a missing sheet, too many columns) is refused here and not when the merchant simulates.
     * The sheets read are the ones the supplier model names for a file of this name when the deposit is for a known
     * supplier, every sheet of a workbook otherwise.
     *
     * @return array{0: list<string>, 1: list<string>, 2: list<string>|null} the headers of the sheet the deposit is read from, the sheets of the workbook, and the headers of the first two lines read as one when the file looks like that
     *
     * @throws DepositRefused
     * @throws UnreadableFileException
     */
    private function inspect(DepositInput $input, bool $workbook, ?SupplierModelDefinition $model): array
    {
        $targets = null === $model ? [null] : $this->sheetsOfModel($model, $input->name);
        $read = $this->sampler->readHeaders($input, $targets[0]);
        $headers = $read['headers'];
        $this->assertColumns($headers, $input->name);

        $sheets = $workbook ? $this->workbooks->of($input->path) : [];

        if (null === $model) {
            $targets = [null, ...\array_slice($sheets, 1)];
        }

        foreach (\array_slice($targets, 1) as $sheet) {
            $this->assertColumns($this->sampler->readHeaders($input, $sheet, false)['headers'], $input->name);
        }

        return [$headers, $sheets, $read['twoLines']];
    }

    /**
     * @return non-empty-list<string|null> the sheet each file definition of the model matching the name reads, none matching meaning the first sheet; null is the first sheet
     */
    private function sheetsOfModel(SupplierModelDefinition $model, string $name): array
    {
        $sheets = [];

        foreach ($model->files as $definition) {
            if (null === $definition->pattern || SupplierRecognizer::matches($definition->pattern, $name)) {
                $sheets[] = $definition->sheet;
            }
        }

        $sheets = array_values(array_unique($sheets, \SORT_REGULAR));

        return [] === $sheets ? [null] : $sheets;
    }

    /**
     * @param list<string> $headers
     *
     * @throws DepositRefused
     */
    private function assertColumns(array $headers, string $name): void
    {
        if (\count($headers) > self::MAX_COLUMNS) {
            throw new DepositRefused('The file "%name%" has more than %max% columns', ['%name%' => $name, '%max%' => (string) self::MAX_COLUMNS]);
        }
    }

    /**
     * The folder was made for this deposit alone, and holds nothing but the files copied into it.
     */
    private function removeDirectory(string $directory): void
    {
        foreach (scandir($directory) ?: [] as $entry) {
            if ('.' !== $entry && '..' !== $entry) {
                @unlink($directory.'/'.$entry);
            }
        }

        @rmdir($directory);
    }

    private function createDirectory(): string
    {
        $root = $this->root();
        $directory = $root.'/'.bin2hex(random_bytes(16));

        if (!@mkdir($directory, 0o700) && !is_dir($directory)) {
            throw new DepositRefused('The files could not be stored');
        }

        chmod($directory, 0o700);

        return $directory;
    }

    private function root(): string
    {
        $root = $this->folders->root();

        if (!is_dir($root) && !@mkdir($root, 0o700, true) && !is_dir($root)) {
            throw new DepositRefused('The files could not be stored');
        }

        return $root;
    }

    /**
     * The folder of a deposit a path belongs to, when it is one this store made: a path read from the database is
     * never removed unless it lies in a folder of the store.
     */
    private function ownDirectoryOf(string $path): ?string
    {
        return $this->folders->ownDirectoryOf($path);
    }

    /**
     * The name of a file as shown: no control character, a bounded length. The client name of an upload is already
     * stripped of its folders by the upload object, so that no name can walk out of the folder of the deposit.
     */
    private function fileName(string $name): string
    {
        $clean = $this->cleanText($name);

        return '' === $clean ? 'file' : mb_substr($clean, 0, self::MAX_NAME_LENGTH);
    }

    private function cleanText(string $text): string
    {
        return trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', mb_scrub($text)));
    }
}
