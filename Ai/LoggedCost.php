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

namespace CatalogAssistant\Ai;

use Propel\Runtime\Propel;
use Thelia\Config\DatabaseConfiguration;

/**
 * The cost of a call as the AI usage log of Thelia holds it: an answer the core refused was paid for, and the refusal
 * carries the row of the log but not the amount.
 */
final readonly class LoggedCost
{
    public function of(?int $logId): string
    {
        if (null === $logId) {
            return '0';
        }

        $statement = Propel::getWriteConnection(DatabaseConfiguration::THELIA_CONNECTION_NAME)
            ->prepare('SELECT `cost` FROM `ai_usage_log` WHERE `id` = :id');
        $statement->execute([':id' => $logId]);
        $cost = (string) $statement->fetchColumn();
        $statement->closeCursor();

        return '' === $cost ? '0' : bcadd($cost, '0', 8);
    }
}
