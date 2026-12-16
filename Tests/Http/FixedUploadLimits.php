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

namespace CatalogAssistant\Tests\Http;

use CatalogAssistant\Admin\UploadLimitSource;

/**
 * The upload settings of PHP cannot be changed while it runs: the tests give the ones they need.
 */
final class FixedUploadLimits implements UploadLimitSource
{
    public function __construct(
        public int $postMaxSize = 100 * 1024 ** 2,
        public int $uploadMaxFilesize = 100 * 1024 ** 2,
        public int $maxFileUploads = 20,
    ) {
    }

    public function postMaxSizeBytes(): int
    {
        return $this->postMaxSize;
    }

    public function uploadMaxFilesizeBytes(): int
    {
        return $this->uploadMaxFilesize;
    }

    public function maxFileUploads(): int
    {
        return $this->maxFileUploads;
    }
}
