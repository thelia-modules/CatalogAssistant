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

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * An AI call that did not give a usable answer. The message is an English sentence the merchant can act on,
 * a key of the translation domain "catalogassistant.bo.default-twig"; the detail stays in the AI usage log.
 * What the answers received before the failure cost is carried along: a first answer that was refused was billed.
 */
#[Exclude]
final class AiCallFailed extends \RuntimeException
{
    public function __construct(
        public readonly AiFailureReason $reason,
        public readonly bool $retryLater,
        string $message,
        ?\Throwable $previous = null,
        public readonly string $cost = '0',
    ) {
        parent::__construct($message, 0, $previous);
    }

    /**
     * The same failure, with the cost of the answers that were billed before it.
     */
    public function withCost(string $cost): self
    {
        return new self($this->reason, $this->retryLater, $this->getMessage(), $this->getPrevious(), $cost);
    }

    public static function budgetExceeded(?\Throwable $previous = null): self
    {
        return new self(AiFailureReason::BudgetExceeded, true, 'The AI budget of the shop is spent for now. Resume once the budget is raised in the AI settings of Thelia, or next month.', $previous);
    }

    public static function monthlyCeilingReached(): self
    {
        return new self(AiFailureReason::MonthlyCeilingReached, true, 'The monthly AI spending ceiling of the catalog assistant is reached. Raise it in the settings of the module, on the home page of the assistant, then resume, or wait for next month.');
    }

    public static function inactiveUsage(?\Throwable $previous = null): self
    {
        return new self(AiFailureReason::InactiveUsage, false, 'This AI feature is turned off, or no AI connection and model is set up for it. Turn it on and check the connection in the AI settings of Thelia.', $previous);
    }

    public static function usageViolation(?\Throwable $previous = null): self
    {
        return new self(AiFailureReason::UsageViolation, false, 'The model set up for this AI feature cannot return structured answers. Choose a model that supports structured output in the AI settings of Thelia.', $previous);
    }

    public static function rateLimited(?\Throwable $previous = null): self
    {
        return new self(AiFailureReason::RateLimited, true, 'Too many AI requests were sent in a short time. Wait a few minutes and try again.', $previous);
    }

    public static function providerUnavailable(?\Throwable $previous = null): self
    {
        return new self(AiFailureReason::ProviderUnavailable, true, 'The AI provider does not answer right now. Try again in a few minutes.', $previous);
    }

    public static function guardrailBlocked(?\Throwable $previous = null): self
    {
        return new self(AiFailureReason::GuardrailBlocked, false, 'A safety check of the shop stopped this AI request. Check the content of the supplier file and try again.', $previous);
    }

    public static function jurisdictionRefused(?\Throwable $previous = null): self
    {
        return new self(AiFailureReason::JurisdictionRefused, false, 'The AI settings of the shop only allow providers in the European Union, and the connection of this AI feature is not one. Choose another connection, or change that setting, in the AI settings of Thelia.', $previous);
    }

    public static function invalidOutput(?\Throwable $previous = null): self
    {
        return new self(AiFailureReason::InvalidOutput, false, 'The AI answered twice with a result the module could not use. Try again, and tell the person who looks after the shop if it lasts.', $previous);
    }

    /**
     * The answer reached the output limit: the same request would be cut again, the caller asks for less.
     */
    public static function answerCut(): self
    {
        return new self(AiFailureReason::AnswerCut, false, 'The answer of the AI was cut: it reached the output limit.');
    }

    public static function noUsableValue(): self
    {
        return new self(AiFailureReason::InvalidOutput, false, 'The AI gave no usable answer for the new values: the analysis stopped early and nothing was written. Start it again later, or check the model set up for this feature.');
    }

    public static function keyUnreadable(?\Throwable $previous = null): self
    {
        return new self(AiFailureReason::Other, false, 'The key of the AI connection cannot be read. Enter it again in the AI settings of Thelia.', $previous);
    }

    public static function other(?\Throwable $previous = null): self
    {
        return new self(AiFailureReason::Other, false, 'The AI could not be reached. Try again, and tell the person who looks after the shop if it lasts.', $previous);
    }
}
