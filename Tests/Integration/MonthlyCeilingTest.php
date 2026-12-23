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

namespace CatalogAssistant\Tests\Integration;

use CatalogAssistant\Ai\AiCallFailed;
use CatalogAssistant\Ai\AiFailureReason;
use CatalogAssistant\Ai\LoggedCost;
use CatalogAssistant\Ai\MonthlyCeiling;
use CatalogAssistant\Ai\StructuredCall;
use CatalogAssistant\Ai\StructuredCaller;
use CatalogAssistant\CatalogAssistant;
use CatalogAssistant\Tests\Ai\ScriptedGateway;
use CatalogAssistant\Tests\Ai\SpendingGateway;
use Propel\Runtime\ActiveQuery\Criteria;
use Thelia\Domain\Ai\AiOutputSchema;
use Thelia\Domain\Ai\Exception\AiGuardrailBlockedException;
use Thelia\Domain\Ai\Guardrail\GuardrailStage;
use Thelia\Domain\Ai\Guardrail\GuardrailVerdict;
use Thelia\Model\AiUsageLogQuery;
use Thelia\Test\IntegrationTestCase;

final class MonthlyCeilingTest extends IntegrationTestCase
{
    public function testTheCeilingIsTwoWhenNothingIsSetAndZeroIsNotReadAsNothing(): void
    {
        $ceiling = new MonthlyCeiling();

        self::assertSame('2', $ceiling->amount());

        CatalogAssistant::setConfigValue('ai_monthly_ceiling', '0');
        self::assertSame('0', $ceiling->amount());

        CatalogAssistant::setConfigValue('ai_monthly_ceiling', '3.5');
        self::assertSame('3.5', $ceiling->amount());

        CatalogAssistant::setConfigValue('ai_monthly_ceiling', 'plenty');
        self::assertSame('2', $ceiling->amount());
    }

    public function testWhatIsSpentIsWhatTheModuleWasBilledThisMonthFailedCallsIncluded(): void
    {
        $monthStart = (new \DateTimeImmutable())->modify('first day of this month')->setTime(0, 0);

        SpendingGateway::spend('0.25000000', at: $monthStart);
        SpendingGateway::spend('0.00000001', status: 'failed');
        SpendingGateway::spend('5', at: $monthStart->modify('-1 second'));
        SpendingGateway::spend('7', module: 'othermodule');

        self::assertSame('0.25000001', (new MonthlyCeiling())->spentThisMonth());
    }

    public function testACallGoesUnderTheCeilingAndIsRefusedWithoutBeingSentOnceItIsReached(): void
    {
        SpendingGateway::spend('1.99');
        $script = new ScriptedGateway([ScriptedGateway::structured(['label' => 'Helmet'], '0.50')]);
        $caller = new StructuredCaller(new SpendingGateway($script), ceiling: new MonthlyCeiling());

        $caller->call($this->call(), static fn (array $data): array => []);
        self::assertCount(1, $script->requests, '1.99 of 2 spent: the call goes');

        try {
            $caller->call($this->call(), static fn (array $data): array => []);
            self::fail('the ceiling is reached');
        } catch (AiCallFailed $failure) {
            self::assertSame(AiFailureReason::MonthlyCeilingReached, $failure->reason);
            self::assertTrue($failure->retryLater);
        }

        self::assertCount(1, $script->requests);
    }

    public function testExactlyTheCeilingSpentRefusesTheCall(): void
    {
        SpendingGateway::spend('2.00');
        $script = new ScriptedGateway([ScriptedGateway::structured(['label' => 'Helmet'])]);

        try {
            (new StructuredCaller($script, ceiling: new MonthlyCeiling()))->call($this->call(), static fn (array $data): array => []);
            self::fail('the ceiling is reached');
        } catch (AiCallFailed $failure) {
            self::assertSame(AiFailureReason::MonthlyCeilingReached, $failure->reason);
        }

        self::assertSame([], $script->requests);
    }

    public function testTheSecondTryIsCheckedTooAndKeepsTheCostOfTheFirst(): void
    {
        SpendingGateway::spend('1.99');
        $script = new ScriptedGateway([ScriptedGateway::structured(['label' => ''], '0.010000'), ScriptedGateway::structured(['label' => 'Helmet'])]);
        $caller = new StructuredCaller(new SpendingGateway($script), ceiling: new MonthlyCeiling());

        try {
            $caller->call($this->call(), static fn (array $data): array => ['label is empty']);
            self::fail('the first answer reached the ceiling');
        } catch (AiCallFailed $failure) {
            self::assertSame(AiFailureReason::MonthlyCeilingReached, $failure->reason);
            self::assertSame('0.010000', $failure->cost);
        }

        self::assertCount(1, $script->requests);
    }

    public function testNoCeilingLetsTheCallThroughWhateverWasSpent(): void
    {
        CatalogAssistant::setConfigValue('ai_monthly_ceiling', '0');
        SpendingGateway::spend('500');
        $script = new ScriptedGateway([ScriptedGateway::structured(['label' => 'Helmet'])]);

        (new StructuredCaller($script, ceiling: new MonthlyCeiling()))->call($this->call(), static fn (array $data): array => []);

        self::assertCount(1, $script->requests);
    }

    public function testAnAnswerTheCoreRefusedIsCountedAtTheCostTheUsageLogHolds(): void
    {
        SpendingGateway::spend('0.25');
        $logId = (int) AiUsageLogQuery::create()->orderById(Criteria::DESC)->findOne()?->getId();
        $gateway = new ScriptedGateway([ScriptedGateway::refusedByTheCore('invalid_json', $logId), ScriptedGateway::structured(['label' => 'Helmet'], '0.010000')]);

        $result = (new StructuredCaller($gateway, loggedCost: new LoggedCost()))->call($this->call(), static fn (array $data): array => []);

        self::assertSame('0.260000', $result->cost);
    }

    public function testAnAnswerBlockedByASafetyCheckAfterItWasPaidIsCounted(): void
    {
        SpendingGateway::spend('0.25');
        $logId = (int) AiUsageLogQuery::create()->orderById(Criteria::DESC)->findOne()?->getId();
        $blocked = new AiGuardrailBlockedException(GuardrailVerdict::fail('moderation', GuardrailStage::Output, 'flagged'), $logId);
        $gateway = new ScriptedGateway([ScriptedGateway::structured(['label' => ''], '0.010000'), $blocked]);

        try {
            (new StructuredCaller($gateway, loggedCost: new LoggedCost()))->call($this->call(), static fn (array $data): array => ['label: empty']);
            self::fail('A blocked answer must fail');
        } catch (AiCallFailed $failed) {
            self::assertSame(AiFailureReason::GuardrailBlocked, $failed->reason);
            self::assertSame('0.260000', $failed->cost);
        }
    }

    private function call(): StructuredCall
    {
        return new StructuredCall(
            'catalogassistant.file_analysis',
            'Describe the columns.',
            'Name the columns.',
            [],
            new AiOutputSchema('columns', ['type' => 'object', 'properties' => ['label' => ['type' => 'string']], 'required' => ['label'], 'additionalProperties' => false]),
            500,
            'batch-1',
        );
    }
}
