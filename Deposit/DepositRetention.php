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

use CatalogAssistant\CatalogAssistant;

/**
 * How many days the files of a deposit are kept: the setting "deposit_retention_days" of the module, 7 days when it is
 * not set, 0 to keep them until somebody removes them.
 */
final readonly class DepositRetention
{
    public const SETTING = 'deposit_retention_days';
    public const DEFAULT_DAYS = 7;

    public function days(): int
    {
        $value = CatalogAssistant::getConfigValue(self::SETTING);

        // '0' is a value, not a missing setting: it is tested as the text it is stored as.
        if (null === $value || 1 !== preg_match('/^\s*(\d{1,4})\s*$/', $value, $matches)) {
            return self::DEFAULT_DAYS;
        }

        return (int) $matches[1];
    }
}
