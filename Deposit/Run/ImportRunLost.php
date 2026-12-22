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

namespace CatalogAssistant\Deposit\Run;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * A worker writes on a preparation it does not own any more: it was taken for lost and another one took the deposit, or
 * the deposit was removed. It stops there, and starts and releases nothing.
 */
#[Exclude]
final class ImportRunLost extends \RuntimeException
{
}
