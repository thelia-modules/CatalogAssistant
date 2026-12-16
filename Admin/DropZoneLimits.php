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

namespace CatalogAssistant\Admin;

use CatalogAssistant\Deposit\DepositStore;

/**
 * What a send of the deposit screens can carry: the limits of the module lowered to the ones of the server, so that the
 * page never announces more than the server takes.
 */
final readonly class DropZoneLimits
{
    // The multipart envelope (boundaries, names, token) travels in the same body as the files
    private const ENVELOPE_BYTES = 256 * 1024;
    private const DEFAULT_FILES_PER_SEND = 20;

    public function __construct(private UploadLimitSource $source)
    {
    }

    public function postMaxBytes(): int
    {
        return $this->source->postMaxSizeBytes();
    }

    public function filesPerSend(): int
    {
        $limit = $this->source->maxFileUploads();

        return $limit > 0 ? $limit : self::DEFAULT_FILES_PER_SEND;
    }

    public function bytesPerSend(): int
    {
        $postMaxBytes = $this->source->postMaxSizeBytes();

        return $postMaxBytes > 0 ? max(1, $postMaxBytes - self::ENVELOPE_BYTES) : DepositStore::MAX_FILE_BYTES;
    }

    public function bytesPerFile(): int
    {
        return min(array_filter([DepositStore::MAX_FILE_BYTES, $this->source->uploadMaxFilesizeBytes(), $this->bytesPerSend()], static fn (int $bytes): bool => $bytes > 0));
    }

    /**
     * @return array{maxFiles: int, maxFilesPerSend: int, maxBytesPerSend: int, maxFileBytes: int, maxDepositBytes: int}
     */
    public function forTheZone(): array
    {
        return [
            'maxFiles' => DepositStore::MAX_FILES,
            'maxFilesPerSend' => $this->filesPerSend(),
            'maxBytesPerSend' => $this->bytesPerSend(),
            'maxFileBytes' => $this->bytesPerFile(),
            'maxDepositBytes' => DepositStore::MAX_DEPOSIT_BYTES,
        ];
    }
}
