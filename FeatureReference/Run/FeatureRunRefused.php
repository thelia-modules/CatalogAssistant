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
 * A launch or a resume that cannot be done; the message tells the merchant why.
 */
#[Exclude]
final class FeatureRunRefused extends \RuntimeException
{
}
