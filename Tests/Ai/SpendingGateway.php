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

use Thelia\Domain\Ai\AiGatewayInterface;
use Thelia\Domain\Ai\AiRequest;
use Thelia\Domain\Ai\AiResponse;
use Thelia\Model\AiUsageLog;

/**
 * A scripted gateway that writes each answer to the AI usage log with its cost, as the gateway of Thelia does.
 */
final class SpendingGateway implements AiGatewayInterface
{
    public function __construct(private readonly ScriptedGateway $inner)
    {
    }

    public static function spend(string $cost, string $module = 'catalogassistant', ?\DateTimeInterface $at = null, string $status = 'succeeded'): void
    {
        (new AiUsageLog())
            ->setUsageId($module.'.file_analysis')
            ->setModule($module)
            ->setKind('completion')
            ->setCost($cost)
            ->setCurrency('USD')
            ->setActorType('system')
            ->setActorHash(str_repeat('0', 64))
            ->setStatus($status)
            ->setCreatedAt($at ?? new \DateTimeImmutable())
            ->save();
    }

    public function complete(AiRequest $request): AiResponse
    {
        $response = $this->inner->complete($request);
        self::spend($response->cost);

        return $response;
    }

    public function stream(AiRequest $request): iterable
    {
        return $this->inner->stream($request);
    }
}
