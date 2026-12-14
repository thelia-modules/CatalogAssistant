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

namespace CatalogAssistant\Fingerprint;

/**
 * Who wrote the value a fingerprint stands for: an import of a supplier file, or the assistant when it wrote the text.
 */
enum FingerprintOrigin: string
{
    case Import = 'import';
    case Writing = 'writing';
}
