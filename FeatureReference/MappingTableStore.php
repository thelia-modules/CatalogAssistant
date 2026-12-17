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

namespace CatalogAssistant\FeatureReference;

use CatalogAssistant\Deposit\Deposit;
use CatalogAssistant\Deposit\DepositFolders;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Thelia\Model\Lang;

/**
 * Keeps the mapping table a merchant sends with a preparation of the feature reference, in the folder of the deposit it
 * is prepared from (so that it goes with the deposit when it is purged; a file kept anywhere else is never written next
 * to or removed). The table is read once at the upload, to refuse a table the preparation could not use before anything
 * is asked of the AI.
 */
final readonly class MappingTableStore
{
    public const PREFIX = 'mapping-table-';

    private const EXTENSIONS = ['csv', 'txt', 'tsv', 'xlsx'];

    public function __construct(
        private DepositFolders $folders,
        private MappingTableReader $reader,
    ) {
    }

    /**
     * Removes the tables kept in the folder of a deposit.
     */
    public static function removeIn(string $directory): void
    {
        foreach (glob($directory.'/'.self::PREFIX.'*') ?: [] as $table) {
            @unlink($table);
        }
    }

    /**
     * @param int $maximumBytes the size the screen announces for a file
     *
     * @return string the path of the kept copy
     *
     * @throws InvalidMappingTable
     */
    public function keep(UploadedFile $upload, Deposit $deposit, int $maximumBytes): string
    {
        $directory = $this->folders->ownDirectoryOf($deposit->files[0]->path ?? '') ?? throw new InvalidMappingTable('The mapping table cannot be stored: the files of the deposit are no longer there.');

        if (!$upload->isValid()) {
            throw new InvalidMappingTable(\UPLOAD_ERR_INI_SIZE === $upload->getError() || \UPLOAD_ERR_FORM_SIZE === $upload->getError() ? 'The mapping table is larger than the server accepts.' : 'The mapping table could not be uploaded.');
        }

        $extension = strtolower($upload->getClientOriginalExtension());

        if (!\in_array($extension, self::EXTENSIONS, true)) {
            throw new InvalidMappingTable('The mapping table must be a .csv, .tsv, .txt or .xlsx file.');
        }

        if ((int) $upload->getSize() > $maximumBytes) {
            throw new InvalidMappingTable('The mapping table is larger than the server accepts.');
        }

        $path = $directory.'/'.self::PREFIX.bin2hex(random_bytes(16)).'.'.('xlsx' === $extension ? 'xlsx' : 'csv');

        if (!@copy($upload->getPathname(), $path)) {
            throw new InvalidMappingTable('The mapping table could not be uploaded.');
        }

        chmod($path, 0o600);

        try {
            $this->reader->read($path, Lang::getDefaultLanguage()->getLocale());
        } catch (\Throwable $refused) {
            @unlink($path);

            throw $refused;
        }

        return $path;
    }

    /**
     * Removes a table this store kept; any other path is left alone.
     */
    public function discard(?string $path): void
    {
        if (null !== $path && $this->isKept($path)) {
            @unlink($path);
        }
    }

    /**
     * Whether the path is a table kept in a folder of the deposit store.
     */
    public function isKept(string $path): bool
    {
        return null !== $this->folders->ownDirectoryOf($path) && str_starts_with(basename($path), self::PREFIX) && is_file($path) && !is_link($path);
    }
}
