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

namespace CatalogAssistant\FeatureReference\Run;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * The run was taken by another worker while this one was still on it: this worker must write nothing more.
 */
#[Exclude]
final class FeatureRunLost extends \RuntimeException
{
    public static function of(int $runId): self
    {
        return new self(\sprintf('The feature preparation run %d now belongs to another worker.', $runId));
    }
}
