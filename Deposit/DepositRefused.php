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

namespace CatalogAssistant\Deposit;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * A deposit, a simulation or an import that is refused. The message is an English text of the translation catalog of
 * the module, and the parameters are the values of its placeholders.
 */
#[Exclude]
final class DepositRefused extends \RuntimeException
{
    /**
     * @param array<string, string> $parameters
     */
    public function __construct(string $reason, public readonly array $parameters = [])
    {
        parent::__construct($reason);
    }
}
