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

use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Psr\Log\NullLogger;
use Thelia\Domain\Ai\AiFinishReason;
use Thelia\Domain\Ai\AiGatewayInterface;
use Thelia\Domain\Ai\AiMessage;
use Thelia\Domain\Ai\AiRequest;
use Thelia\Domain\Ai\AiResponse;
use Thelia\Domain\Ai\Exception\AiBudgetExceededException;
use Thelia\Domain\Ai\Exception\AiExceptionInterface;
use Thelia\Domain\Ai\Exception\AiGuardrailBlockedException;
use Thelia\Domain\Ai\Exception\AiJurisdictionRefusedException;
use Thelia\Domain\Ai\Exception\AiKeyDecryptionException;
use Thelia\Domain\Ai\Exception\AiProviderUnavailableException;
use Thelia\Domain\Ai\Exception\AiRateLimitExceededException;
use Thelia\Domain\Ai\Exception\AiUsageViolationException;
use Thelia\Domain\Ai\Exception\InactiveAiUsageException;

/**
 * Calls the AI for a structured answer and asks once more when the answer is missing, cut or refused by the caller. A job
 * that armed the observer is told before each try.
 */
final readonly class StructuredCaller
{
    private const MAXIMUM_ERRORS = 10;
    private const MAXIMUM_ERROR_LENGTH = 300;

    public function __construct(
        private AiGatewayInterface $gateway,
        private CallObserver $observer = new CallObserver(),
        private LoggerInterface $logger = new NullLogger(),
        private ?MonthlyCeiling $ceiling = null,
    ) {
    }

    /**
     * @param callable(array<string, mixed>): list<string> $validate readable errors, none when the answer is accepted
     *
     * @throws AiCallFailed
     */
    public function call(StructuredCall $call, callable $validate): StructuredResult
    {
        $messages = [AiMessage::user($call->instruction)];
        $cost = '0';
        $logIds = [];

        try {
            for ($attempt = 1; $attempt <= 2; ++$attempt) {
                $this->observer->beforeAttempt();

                if (true === $this->ceiling?->isReached()) {
                    throw AiCallFailed::monthlyCeilingReached();
                }

                $response = $this->complete($this->requestFor($call, $messages));
                $cost = bcadd($cost, $response->cost, 6);
                $logIds[] = $response->logId;

                $errors = $this->errorsOf($response, $validate);

                if ([] === $errors) {
                    return new StructuredResult($response->data ?? [], $cost, $attempt, $logIds);
                }

                $messages[] = AiMessage::user('The previous answer was refused: '.$this->summarise($errors));
            }

            throw AiCallFailed::invalidOutput();
        } catch (AiCallFailed $failure) {
            throw $failure->withCost($cost);
        }
    }

    /**
     * @param list<AiMessage> $messages
     */
    private function requestFor(StructuredCall $call, array $messages): AiRequest
    {
        return new AiRequest(
            $call->usageId,
            $messages,
            $call->system,
            $call->untrustedContents,
            $call->schema,
            [],
            $call->maxOutputTokens,
            [],
            $call->correlationId,
        );
    }

    private function complete(AiRequest $request): AiResponse
    {
        try {
            return $this->gateway->complete($request);
        } catch (AiExceptionInterface $exception) {
            // The merchant reads a plain message; the cause the AI layer gives (the key already hidden) stays for the developer.
            $expected = $exception instanceof AiBudgetExceededException || $exception instanceof InactiveAiUsageException || $exception instanceof AiRateLimitExceededException;
            // A refusal the merchant can foresee (budget, inactive usage, rate limit) is information; a provider failure is a warning.
            $this->logger->log($expected ? LogLevel::INFO : LogLevel::WARNING, 'Catalog assistant: the AI call of the usage "{usage}" failed: {cause}', [
                'usage' => $request->usageId,
                'cause' => $exception->getMessage(),
                'exception' => $exception::class,
            ]);

            throw $this->translate($exception);
        }
    }

    /**
     * @param callable(array<string, mixed>): list<string> $validate
     *
     * @return list<string>
     */
    private function errorsOf(AiResponse $response, callable $validate): array
    {
        if (null === $response->data) {
            return ['the answer holds no structured data'];
        }

        if (AiFinishReason::MaxTokens === $response->finishReason) {
            return ['the answer was cut before its end'];
        }

        return array_values($validate($response->data));
    }

    /**
     * @param list<string> $errors
     */
    private function summarise(array $errors): string
    {
        $kept = array_map(static fn (string $error): string => mb_strimwidth($error, 0, self::MAXIMUM_ERROR_LENGTH, '...', 'UTF-8'), \array_slice($errors, 0, self::MAXIMUM_ERRORS));

        return implode('; ', $kept).'. Answer again with the whole corrected result.';
    }

    private function translate(AiExceptionInterface $exception): AiCallFailed
    {
        return match (true) {
            $exception instanceof AiBudgetExceededException => AiCallFailed::budgetExceeded($exception),
            $exception instanceof InactiveAiUsageException => AiCallFailed::inactiveUsage($exception),
            $exception instanceof AiUsageViolationException => AiCallFailed::usageViolation($exception),
            $exception instanceof AiRateLimitExceededException => AiCallFailed::rateLimited($exception),
            $exception instanceof AiProviderUnavailableException => AiCallFailed::providerUnavailable($exception),
            $exception instanceof AiGuardrailBlockedException => AiCallFailed::guardrailBlocked($exception),
            $exception instanceof AiJurisdictionRefusedException => AiCallFailed::jurisdictionRefused($exception),
            $exception instanceof AiKeyDecryptionException => AiCallFailed::keyUnreadable($exception),
            default => AiCallFailed::other($exception),
        };
    }
}
