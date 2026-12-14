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

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * A series cannot be finished: questions are still open.
 */
#[Exclude]
final class OpenQuestionsRemain extends \LogicException
{
    public function __construct(public readonly int $open)
    {
        parent::__construct(\sprintf('%d question(s) of the series are still open.', $open));
    }
}
