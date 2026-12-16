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

namespace CatalogAssistant\Admin;

use Symfony\Component\HttpFoundation\Request;

/**
 * A form of creation carries a number given once when the page is shown: the first send that makes a deposit takes it
 * before it stores anything and keeps the deposit it made under it, a second send of the same form (a double click without
 * script) finds the deposit again, or is told the first one is still being made, instead of making another. Kept in the
 * session of the admin, which is where both sends come from; the number is written to the session as soon as it is taken,
 * so that the second send does not depend on the session handler making the sends wait for each other.
 */
final readonly class SubmissionLedger
{
    private const SESSION_KEY = 'catalog_assistant.deposit_submissions';
    private const KEPT = 20;
    private const PENDING = 0;

    public function issue(): string
    {
        return bin2hex(random_bytes(16));
    }

    public function depositOf(Request $request, string $submission): ?int
    {
        if (!self::isWellFormed($submission) || !$request->hasSession()) {
            return null;
        }

        $known = $request->getSession()->get(self::SESSION_KEY, []);

        return \is_array($known) && isset($known[$submission]) && (int) $known[$submission] > self::PENDING ? (int) $known[$submission] : null;
    }

    /**
     * Takes the number for the send that is about to store the files, and saves the session at once.
     *
     * @return bool false when another send holds it and has not finished: this one must not store anything
     */
    public function reserve(Request $request, string $submission): bool
    {
        if (!self::isWellFormed($submission) || !$request->hasSession()) {
            return true;
        }

        $session = $request->getSession();
        $known = $this->known($request);

        if (isset($known[$submission]) && self::PENDING === (int) $known[$submission]) {
            return false;
        }

        $this->write($request, $known, $submission, self::PENDING);
        $session->save();

        return true;
    }

    /**
     * Gives the number back after a send that made no deposit, so that the form can be sent again.
     */
    public function release(Request $request, string $submission): void
    {
        if (!self::isWellFormed($submission) || !$request->hasSession()) {
            return;
        }

        $known = $this->known($request);

        if (isset($known[$submission]) && self::PENDING === (int) $known[$submission]) {
            unset($known[$submission]);
            $request->getSession()->set(self::SESSION_KEY, $known);
        }
    }

    public function remember(Request $request, string $submission, int $depositId): void
    {
        if (!self::isWellFormed($submission) || !$request->hasSession()) {
            return;
        }

        $this->write($request, $this->known($request), $submission, $depositId);
    }

    /**
     * @return array<string, int>
     */
    private function known(Request $request): array
    {
        $known = $request->getSession()->get(self::SESSION_KEY, []);

        return \is_array($known) ? $known : [];
    }

    /**
     * @param array<string, int> $known
     */
    private function write(Request $request, array $known, string $submission, int $depositId): void
    {
        $known[$submission] = $depositId;

        $request->getSession()->set(self::SESSION_KEY, \array_slice($known, -self::KEPT, null, true));
    }

    private static function isWellFormed(string $submission): bool
    {
        return 1 === preg_match('/^[a-f0-9]{32}$/', $submission);
    }
}
