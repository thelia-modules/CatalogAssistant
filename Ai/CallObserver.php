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

/**
 * Lets a job that makes several calls of the AI know, before each try, that it is still alive. Nothing is observed until
 * a job arms it: a call made while nobody listens changes nothing. One job works at a time in a process, so the observer
 * is shared and armed for the duration of the job only.
 */
final class CallObserver
{
    private ?\Closure $beforeAttempt = null;

    /**
     * @param \Closure(): void $beforeAttempt run before each try of each call, until disarm()
     */
    public function arm(\Closure $beforeAttempt): void
    {
        $this->beforeAttempt = $beforeAttempt;
    }

    public function disarm(): void
    {
        $this->beforeAttempt = null;
    }

    public function beforeAttempt(): void
    {
        if (null !== $this->beforeAttempt) {
            ($this->beforeAttempt)();
        }
    }
}
