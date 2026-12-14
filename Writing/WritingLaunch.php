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
 * A run just created. When the queue did not take it, `started` is false: the run waits and can be started again.
 */
#[Exclude]
final readonly class WritingLaunch
{
    public function __construct(public WritingProgress $progress, public bool $started)
    {
    }
}
