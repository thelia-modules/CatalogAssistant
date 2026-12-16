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

namespace CatalogAssistant\Tests\Unit\Admin;

use CatalogAssistant\Admin\SubmissionLedger;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class SubmissionLedgerTest extends TestCase
{
    private const NUMBER = '0123456789abcdef0123456789abcdef';

    private function request(): Request
    {
        $request = new Request();
        $request->setSession(new Session(new MockArraySessionStorage()));

        return $request;
    }

    public function testTheNumberIsHeldFromTheMomentItIsTakenAndTheSessionIsSavedAtOnce(): void
    {
        $ledger = new SubmissionLedger();
        $request = $this->request();
        $request->getSession()->start();

        self::assertTrue($ledger->reserve($request, self::NUMBER));
        self::assertFalse($request->getSession()->isStarted(), 'the session was written before the files are stored: a send that reads it now sees the number held');
        self::assertFalse($ledger->reserve($request, self::NUMBER), 'a second send finds it held');
        self::assertNull($ledger->depositOf($request, self::NUMBER), 'held is not made: there is no deposit to go to yet');
    }

    public function testTheNumberOfASendThatFailedIsGivenBack(): void
    {
        $ledger = new SubmissionLedger();
        $request = $this->request();

        $ledger->reserve($request, self::NUMBER);
        $ledger->release($request, self::NUMBER);

        self::assertTrue($ledger->reserve($request, self::NUMBER));
    }

    public function testTheNumberOfASendThatMadeADepositLeadsToIt(): void
    {
        $ledger = new SubmissionLedger();
        $request = $this->request();

        $ledger->reserve($request, self::NUMBER);
        $ledger->remember($request, self::NUMBER, 42);
        $ledger->release($request, self::NUMBER);

        self::assertSame(42, $ledger->depositOf($request, self::NUMBER), 'giving back a number that made a deposit takes nothing away');
    }

    public function testANumberThatIsNotOneOfOursIsNotGuarded(): void
    {
        $ledger = new SubmissionLedger();
        $request = $this->request();

        self::assertTrue($ledger->reserve($request, 'not a number'));
        self::assertTrue($ledger->reserve($request, 'not a number'));
        self::assertTrue($ledger->reserve($request, ''));
    }
}
