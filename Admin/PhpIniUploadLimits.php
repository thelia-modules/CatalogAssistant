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

final readonly class PhpIniUploadLimits implements UploadLimitSource
{
    public function postMaxSizeBytes(): int
    {
        return self::bytesOf((string) \ini_get('post_max_size'));
    }

    public function uploadMaxFilesizeBytes(): int
    {
        return self::bytesOf((string) \ini_get('upload_max_filesize'));
    }

    public function maxFileUploads(): int
    {
        return (int) \ini_get('max_file_uploads');
    }

    private static function bytesOf(string $setting): int
    {
        $number = (int) $setting;

        return match (strtolower(substr(trim($setting), -1))) {
            'g' => $number * 1024 ** 3,
            'm' => $number * 1024 ** 2,
            'k' => $number * 1024,
            default => $number,
        };
    }
}
