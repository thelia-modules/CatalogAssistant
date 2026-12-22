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

use Symfony\Component\Messenger\Exception\UnrecoverableExceptionInterface;

/**
 * The import stopped on an error: what follows it is not done, and the handler must not be recorded as done for the
 * message. It asks for no new delivery of its own: the error of the import decides.
 */
final class ImportToBeReplayed extends \RuntimeException implements UnrecoverableExceptionInterface
{
}
