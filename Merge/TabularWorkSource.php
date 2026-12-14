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

namespace CatalogAssistant\Merge;

use CsvImporter\Reader\TabularReader;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class TabularWorkSource implements WorkSource
{
    public function __construct(private TabularReader $reader)
    {
    }

    public function headers(): array
    {
        return $this->reader->headers();
    }

    public function rows(): iterable
    {
        return $this->reader->rows();
    }
}
