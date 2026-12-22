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

namespace CatalogAssistant\Analysis;

/**
 * The deposit holds more kinds of files than one analysis describes: nothing is asked to the AI.
 */
final class TooManyFileKinds extends \InvalidArgumentException
{
    public function __construct(public readonly int $found, public readonly int $maximum)
    {
        parent::__construct(\sprintf('The deposit holds %d kinds of files, at most %d can be analysed.', $found, $maximum));
    }
}
