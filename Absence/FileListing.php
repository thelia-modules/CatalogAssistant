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

namespace CatalogAssistant\Absence;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * The references the files of one simulation or one import hold, and what the import they were read for did with them.
 */
#[Exclude]
final readonly class FileListing
{
    public function __construct(
        public int $id,
        public int $depositId,
        public int $jobId,
        public int $unreadableLines,
        public int $emptyReferenceLines,
        public bool $applied,
        public int $withdrawnCount,
        public int $returnedCount,
        public bool $withdrawAbsent,
        public ?int $announcedAbsent,
        public bool $withdrawalRefused,
    ) {
    }
}
