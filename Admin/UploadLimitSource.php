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

/**
 * What the server lets through in one upload, read when asked and never kept: the limits are settings of PHP, not of
 * the module.
 */
interface UploadLimitSource
{
    public function postMaxSizeBytes(): int;

    public function uploadMaxFilesizeBytes(): int;

    public function maxFileUploads(): int;
}
