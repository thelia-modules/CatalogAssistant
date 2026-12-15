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

namespace CatalogAssistant\Tests\Http;

use CatalogAssistant\Tests\Ai\ScriptedGateway;
use Thelia\Domain\Ai\AiGatewayInterface;
use Thelia\Domain\Ai\AiRequest;
use Thelia\Domain\Ai\AiResponse;

/**
 * The gateway put in the container before the first request, which a test points at the script of the moment: a service
 * of the container cannot be replaced once it is built.
 */
final class DepositScreenGateway implements AiGatewayInterface
{
    public ScriptedGateway $script;

    public function __construct()
    {
        $this->script = new ScriptedGateway([]);
    }

    public function complete(AiRequest $request): AiResponse
    {
        return $this->script->complete($request);
    }

    public function stream(AiRequest $request): iterable
    {
        return $this->script->stream($request);
    }
}
