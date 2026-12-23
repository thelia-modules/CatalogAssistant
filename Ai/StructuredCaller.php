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
use Thelia\Domain\Ai\Guardrail\CoreGuardrail;

/**
 * Calls the AI for a structured answer and asks once more when the answer is missing, cut or refused by the caller. A job
 * that armed the observer is told before each try.
 */
final readonly class StructuredCaller
{
    private const MAXIMUM_ERRORS = 10;
    private const MAXIMUM_ERROR_LENGTH = 300;
    private const CUT = 'the answer was cut before its end';

    public function __construct(
        private AiGatewayInterface $gateway,
        private CallObserver $observer = new CallObserver(),
        private LoggerInterface $logger = new NullLogger(),
        private ?MonthlyCeiling $ceiling = null,
        private ?LoggedCost $loggedCost = null,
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

                try {
                    $response = $this->complete($this->requestFor($call, $messages));
                    $cost = bcadd($cost, $response->cost, 6);
                    $logIds[] = $logId = $response->logId;
                    $cut = AiFinishReason::MaxTokens === $response->finishReason;
                    $errors = $this->errorsOf($response, $validate);
                } catch (AiGuardrailBlockedException $refused) {
                    // The core refuses itself an answer cut short or out of shape: it was paid for all the same
                    $logId = $refused->logId;
                    $cost = bcadd($cost, $this->loggedCost?->of($logId) ?? '0', 6);
                    null === $logId || $logIds[] = $logId;
                    $cut = 'truncated' === $refused->verdict->reason;
                    $errors = [$cut ? self::CUT : 'the answer does not have the expected structure'];
                }

                if ([] === $errors) {
                    return new StructuredResult($response->data ?? [], $cost, $attempt, $logIds);
                }

                $this->logRefusal($call, $attempt, $logId, $errors);

                if ($cut && $call->stopWhenCut) {
                    throw AiCallFailed::answerCut();
                }

                $messages[] = AiMessage::user('The previous answer was refused: '.$this->summarise($errors));
            }

            throw AiCallFailed::invalidOutput();
        } catch (AiCallFailed $failure) {
            // A failure brings the cost of an answer paid for and blocked: it adds to the ones before
            throw $failure->withCost('0' === $failure->cost ? $cost : bcadd($cost, $failure->cost, 6));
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
            // A refused answer, not a refused request: it is asked again like any answer the module refuses
            if ($exception instanceof AiGuardrailBlockedException && CoreGuardrail::OutputSchema->value === $exception->verdict->guardrail) {
                throw $exception;
            }

            // The merchant reads a plain message; the cause the AI layer gives (the key already hidden) stays for the developer.
            $expected = $exception instanceof AiBudgetExceededException || $exception instanceof InactiveAiUsageException || $exception instanceof AiRateLimitExceededException;
            // A refusal the merchant can foresee (budget, inactive usage, rate limit) is information; a provider failure is a warning.
            $this->logger->log($expected ? LogLevel::INFO : LogLevel::WARNING, 'Catalog assistant: the AI call of the usage "{usage}" failed: {cause}', [
                'usage' => $request->usageId,
                'cause' => $exception->getMessage(),
                'exception' => $exception::class,
            ]);

            // A guardrail that blocks the answer blocks one the shop paid for
            $paid = $exception instanceof AiGuardrailBlockedException ? $this->loggedCost?->of($exception->logId) ?? '0' : '0';

            throw $this->translate($exception)->withCost($paid);
        }
    }

    /**
     * @param callable(array<string, mixed>): list<string> $validate
     *
     * @return list<string>
     */
    private function errorsOf(AiResponse $response, callable $validate): array
    {
        if (AiFinishReason::MaxTokens === $response->finishReason) {
            return [self::CUT];
        }

        if (null === $response->data) {
            return ['the answer holds no structured data'];
        }

        return array_values($validate($response->data));
    }

    /**
     * @param list<string> $errors
     */
    private function summarise(array $errors): string
    {
        return implode('; ', $this->bounded($errors)).'. Answer again with the whole corrected result.';
    }

    /**
     * Why an answer was refused, for the developer. The log never holds the answer, nor data of the supplier or of the shop:
     * errors that may quote some are cut down to the position they are about.
     *
     * @param list<string> $errors
     */
    private function logRefusal(StructuredCall $call, int $attempt, ?int $logId, array $errors): void
    {
        $loggable = $call->errorsHoldNoData ? $errors : array_map(
            static fn (string $error): string => str_contains($error, ':') ? strstr($error, ':', true) : '(detail not logged)',
            $errors,
        );

        $this->logger->warning('Catalog assistant: an answer of the AI to the usage "{usage}" was refused (try {attempt}, AI usage log {log}, {count} error(s)): {errors}', [
            'usage' => $call->usageId,
            'attempt' => $attempt,
            'log' => $logId,
            'count' => \count($errors),
            'errors' => implode('; ', $this->bounded($loggable)),
        ]);
    }

    /**
     * @param list<string> $errors
     *
     * @return list<string>
     */
    private function bounded(array $errors): array
    {
        return array_map(static fn (string $error): string => mb_strimwidth($error, 0, self::MAXIMUM_ERROR_LENGTH, '...', 'UTF-8'), \array_slice($errors, 0, self::MAXIMUM_ERRORS));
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
