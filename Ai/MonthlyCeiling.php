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

use CatalogAssistant\CatalogAssistant;
use Propel\Runtime\Propel;
use Thelia\Config\DatabaseConfiguration;

/**
 * The most the module spends on AI in a calendar month, all its usages together: the setting "ai_monthly_ceiling" of
 * the module, 2 when it is not set, 0 for no ceiling of its own.
 *
 * What is spent is read from the AI usage log of Thelia, failed calls that were billed included, over the same month and
 * with the same rule as the budgets of Thelia: amounts are added as written, nothing is converted. The cost of a call is
 * only known once it is over, so a call is let through while the ceiling is not reached and may go past it by its own cost.
 */
final readonly class MonthlyCeiling
{
    public const SETTING = 'ai_monthly_ceiling';
    public const DEFAULT_AMOUNT = '2';

    /** The decimals of the cost in the AI usage log. */
    private const SCALE = 8;

    /**
     * An amount as a merchant types it, with a point or a comma; nothing typed means no ceiling.
     *
     * @return string|null the amount written with a point, "0" for no ceiling, null when the text is not an amount
     */
    public static function amountOf(string $text): ?string
    {
        $text = str_replace(',', '.', trim($text));

        if ('' === $text) {
            return '0';
        }

        if (1 !== preg_match('/^\d{1,6}(\.\d{1,8})?$/', $text)) {
            return null;
        }

        $amount = bcadd($text, '0', self::SCALE);

        return rtrim(rtrim($amount, '0'), '.');
    }

    public function amount(): string
    {
        $value = CatalogAssistant::getConfigValue(self::SETTING);

        // '0' is a value, not a missing setting.
        if (null === $value) {
            return self::DEFAULT_AMOUNT;
        }

        return self::amountOf($value) ?? self::DEFAULT_AMOUNT;
    }

    public function spentThisMonth(): string
    {
        $monthStart = (new \DateTimeImmutable())->modify('first day of this month')->setTime(0, 0);
        $statement = Propel::getWriteConnection(DatabaseConfiguration::THELIA_CONNECTION_NAME)
            ->prepare('SELECT COALESCE(SUM(`cost`), 0) FROM `ai_usage_log` WHERE `module` = :module AND `created_at` >= :from');
        $statement->execute([':module' => strtolower(CatalogAssistant::getModuleCode()), ':from' => $monthStart->format('Y-m-d H:i:s')]);
        $spent = (string) $statement->fetchColumn();
        $statement->closeCursor();

        return bcadd($spent, '0', self::SCALE);
    }

    public function isReached(): bool
    {
        $amount = $this->amount();

        return 1 === bccomp($amount, '0', self::SCALE) && bccomp($this->spentThisMonth(), $amount, self::SCALE) >= 0;
    }
}
