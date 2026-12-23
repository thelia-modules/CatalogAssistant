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

namespace CatalogAssistant\Tests\Ai;

use Thelia\Domain\Ai\AiFinishReason;
use Thelia\Domain\Ai\AiGatewayInterface;
use Thelia\Domain\Ai\AiRequest;
use Thelia\Domain\Ai\AiResponse;
use Thelia\Domain\Ai\AiTokenUsage;
use Thelia\Domain\Ai\Exception\AiGuardrailBlockedException;
use Thelia\Domain\Ai\Guardrail\CoreGuardrail;
use Thelia\Domain\Ai\Guardrail\GuardrailStage;
use Thelia\Domain\Ai\Guardrail\GuardrailVerdict;

/**
 * Answers what the test scripted, in order, and keeps the requests it received.
 */
final class ScriptedGateway implements AiGatewayInterface
{
    /** @var list<AiRequest> */
    public array $requests = [];

    private static int $logId = 0;

    /**
     * @param list<AiResponse|\Throwable|\Closure(): AiResponse> $responses a scripted exception is thrown in its turn, a closure runs in its turn and gives the answer
     */
    public function __construct(private array $responses)
    {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function structured(array $data, string $cost = '0.001000'): AiResponse
    {
        return self::response('', $data, $cost, AiFinishReason::Completed);
    }

    public static function text(string $text, AiFinishReason $finish = AiFinishReason::Completed): AiResponse
    {
        return self::response($text, null, '0.001000', $finish);
    }

    /**
     * The refusal the core throws for an answer cut at the output limit, or out of the shape of the schema.
     */
    public static function refusedByTheCore(string $reason = 'truncated', ?int $logId = null): AiGuardrailBlockedException
    {
        return new AiGuardrailBlockedException(GuardrailVerdict::fail(CoreGuardrail::OutputSchema->value, GuardrailStage::Output, $reason), $logId);
    }

    public function complete(AiRequest $request): AiResponse
    {
        $this->requests[] = $request;

        $next = array_shift($this->responses) ?? throw new \LogicException('No scripted response left.');

        if ($next instanceof \Throwable) {
            throw $next;
        }

        return $next instanceof \Closure ? $next() : $next;
    }

    public function stream(AiRequest $request): iterable
    {
        throw new \LogicException('The module does not stream.');
    }

    /**
     * @param array<string, mixed>|null $data
     */
    private static function response(string $text, ?array $data, string $cost, AiFinishReason $finish): AiResponse
    {
        return new AiResponse($text, $data, [], new AiTokenUsage(10, 5), $cost, 'scripted-model', 'scripted', $finish, [], ++self::$logId);
    }
}
