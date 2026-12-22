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

namespace CatalogAssistant\Tests\Integration\Writing;

use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

final class RecordingBus implements MessageBusInterface
{
    /** @var list<object> */
    public array $messages = [];

    /** Set to handle each message at once, as a shop without a queue does */
    public ?\Closure $handler = null;

    public function __construct(private readonly bool $failing = false)
    {
    }

    public function dispatch(object $message, array $stamps = []): Envelope
    {
        if ($this->failing) {
            throw new \RuntimeException('The queue is down.');
        }

        $this->messages[] = $message;

        if (null !== $this->handler) {
            ($this->handler)($message);
        }

        return new Envelope($message);
    }
}
