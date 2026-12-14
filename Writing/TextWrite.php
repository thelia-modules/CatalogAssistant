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

namespace CatalogAssistant\Writing;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * What writing the texts of a sheet in one language did: the fields written, and the fields kept with their reason.
 */
#[Exclude]
final readonly class TextWrite
{
    /**
     * @param list<string>          $written fields now holding the new text
     * @param array<string, string> $kept    reason by field left as it was
     */
    public function __construct(public array $written = [], public array $kept = [])
    {
    }
}
