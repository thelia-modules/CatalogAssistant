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

namespace CatalogAssistant\Profile;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * The reason a profile is refused, written without any text taken from the file: the columns are named by their
 * position ("columns[3]"). It is the previous exception of the InvalidSupplierModel that ProfileGenerator throws, for
 * the callers that send the reason to the AI.
 */
#[Exclude]
final class ProfileProblem extends \RuntimeException
{
}
