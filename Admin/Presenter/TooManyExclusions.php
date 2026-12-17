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

namespace CatalogAssistant\Admin\Presenter;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * A form checked more categories than a list of exclusions holds: the screen says so and changes nothing.
 */
#[Exclude]
final class TooManyExclusions extends \RuntimeException
{
    public const TEMPLATE = 'At most %maximum% categories can be kept out of the analysis: uncheck some and send the form again';

    public readonly array $parameters;

    public function __construct(int $maximum)
    {
        $this->parameters = ['%maximum%' => (string) $maximum];

        parent::__construct(strtr(self::TEMPLATE, $this->parameters));
    }
}
