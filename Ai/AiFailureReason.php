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

enum AiFailureReason: string
{
    case BudgetExceeded = 'budget_exceeded';
    case InactiveUsage = 'inactive_usage';
    case UsageViolation = 'usage_violation';
    case RateLimited = 'rate_limited';
    case ProviderUnavailable = 'provider_unavailable';
    case GuardrailBlocked = 'guardrail_blocked';
    case JurisdictionRefused = 'jurisdiction_refused';
    case InvalidOutput = 'invalid_output';
    case AnswerCut = 'answer_cut';
    case MonthlyCeilingReached = 'monthly_ceiling_reached';
    case Other = 'other';
}
