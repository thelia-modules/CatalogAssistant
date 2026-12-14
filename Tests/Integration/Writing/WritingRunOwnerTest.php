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

use CatalogAssistant\Model\Map\WritingRunTableMap;
use CatalogAssistant\Model\WritingItemQuery;
use CatalogAssistant\Model\WritingRunQuery;
use CatalogAssistant\Tests\Ai\ScriptedGateway;
use CatalogAssistant\Writing\RunLost;
use CatalogAssistant\Writing\WritingItemStatus;
use CatalogAssistant\Writing\WritingRunRepository;
use CatalogAssistant\Writing\WritingStatus;
use Thelia\Domain\Ai\AiGatewayInterface;
use Thelia\Domain\Ai\AiRequest;
use Thelia\Domain\Ai\AiResponse;
use Thelia\Test\IntegrationTestCase;

/**
 * A run belongs to the worker that took it. A worker taken for dead that is not, and still works, writes nothing more
 * once another worker took the run over.
 */
final class WritingRunOwnerTest extends IntegrationTestCase
{
    use WritingFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useFrenchAndGerman();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $this->forgetTheLanguages();
    }

    private function ageTheBeat(int $runId, string $age = '-1 hour'): void
    {
        WritingRunQuery::create()->filterById($runId)->update(['HeartbeatAt' => (new \DateTimeImmutable($age))->format('Y-m-d H:i:s')]);
        WritingRunTableMap::clearInstancePool();
    }

    private function reloaded(int $runId): \CatalogAssistant\Model\WritingRun
    {
        WritingRunTableMap::clearInstancePool();

        return WritingRunQuery::create()->findPk($runId);
    }

    /**
     * @param callable(): void        $before run before each call
     * @param (callable(): void)|null $after  run after each call
     */
    private function hooked(ScriptedGateway $inner, callable $before, ?callable $after = null): AiGatewayInterface
    {
        return new class($inner, $before, $after) implements AiGatewayInterface {
            /** @param callable(): void $before */
            public function __construct(private readonly ScriptedGateway $inner, private $before, private $after)
            {
            }

            public function complete(AiRequest $request): AiResponse
            {
                ($this->before)();
                $response = $this->inner->complete($request);

                if (null !== $this->after) {
                    ($this->after)();
                }

                return $response;
            }

            public function stream(AiRequest $request): iterable
            {
                return $this->inner->stream($request);
            }
        };
    }

    public function testAWorkerThatLostItsRunCanNeitherBeatNorStopNorAddCostNorMoveASheetAndTheCostIsTheExactSum(): void
    {
        $model = $this->supplierModel();
        $this->importRow('A', ['Désignation' => 'Source A', 'Taille' => 'M']);
        $runId = $this->launcher(new RecordingBus())->launch($model->id)->progress->runId;
        $runs = new WritingRunRepository();

        $old = $runs->claim($runId);
        self::assertNotNull($old);
        $item = $runs->pendingItems($old)[0];

        $this->ageTheBeat($runId, '-30 minutes');
        $new = $runs->claim($runId);
        self::assertNotNull($new, 'a run that did not beat for too long is taken');
        self::assertNotSame($old->getOwnerToken(), $new->getOwnerToken());

        $runs->addCost($new, '0.001500');

        foreach ([
            'beat' => static fn () => $runs->beat($old),
            'stop' => static fn () => $runs->stop($old, WritingStatus::Done),
            'cost' => static fn () => $runs->addCost($old, '0.009000'),
            'progress' => static fn () => $runs->localeDone($old, $item, 'fr_FR'),
            'finish' => static fn () => $runs->finish($old, $item),
            'review' => static fn () => $runs->review($old, $item, 'late'),
            'keep' => static fn () => $runs->keep($old, $item, 'fr_FR', ['title' => 'x']),
        ] as $write => $attempt) {
            try {
                $attempt();
                self::fail('The worker that lost the run still wrote: '.$write);
            } catch (RunLost) {
                $this->addToAssertionCount(1);
            }
        }

        $runs->addCost($new, '0.002500');
        $runs->addCost($new, '0.000000');
        $stored = $this->reloaded($runId);
        self::assertSame('0.004000', $stored->getCost(), 'the sum of what the owner added, nothing from the worker that lost the run');
        self::assertSame(WritingStatus::Running->value, $stored->getStatus(), 'the old worker did not stop the run');
        $itemRow = WritingItemQuery::create()->findPk($item->getId());
        self::assertSame([WritingItemStatus::Pending->value, '[]', null], [$itemRow->getStatus(), $itemRow->getLocalesDone(), $itemRow->getKept()]);
        $runs->stop($new, WritingStatus::Done);
        self::assertSame(WritingStatus::Done->value, $this->reloaded($runId)->getStatus());
    }

    public function testTwoAdditionsOfTheSameOwnerNeverOverwriteEachOther(): void
    {
        $model = $this->supplierModel();
        $this->importRow('A', ['Désignation' => 'Source A', 'Taille' => 'M']);
        $runId = $this->launcher(new RecordingBus())->launch($model->id)->progress->runId;
        $runs = new WritingRunRepository();

        $first = $runs->claim($runId);
        WritingRunTableMap::clearInstancePool();
        $second = WritingRunQuery::create()->findPk($runId);
        self::assertNotSame($first, $second, 'two objects hold the same row, both with the cost they read');

        $runs->addCost($first, '0.001000');
        $runs->addCost($second, '0.002000');

        self::assertSame('0.003000', $this->reloaded($runId)->getCost(), 'the second addition does not start again from the cost it read before the first');
    }

    public function testAWorkerThatLostItsRunStopsBeforeItsNextCallAndWritesNoSheet(): void
    {
        $model = $this->supplierModel();
        $a = $this->importRow('A', ['Désignation' => 'Source A', 'Taille' => 'M']);
        $b = $this->importRow('B', ['Désignation' => 'Source B', 'Taille' => 'M']);
        $c = $this->importRow('C', ['Désignation' => 'Source C', 'Taille' => 'M']);
        $runId = $this->launcher(new RecordingBus())->launch($model->id)->progress->runId;

        // while the first worker waits for its first answer, it is taken for dead and a second worker takes the run over
        $newGateway = new ScriptedGateway([$this->answer([$a, $b]), $this->answer([$c])]);
        $oldGateway = new ScriptedGateway([ScriptedGateway::structured(['sheets' => [['id' => $a, 'title' => 'Old title', 'chapo' => 'Old', 'description' => '<p>Old</p>', 'meta_title' => 'Old', 'meta_description' => 'Old'], ['id' => $b, 'title' => 'Old title', 'chapo' => 'Old', 'description' => '<p>Old</p>', 'meta_title' => 'Old', 'meta_description' => 'Old']]]), $this->answer([$c])]);
        $tookOver = false;

        $this->runner($this->hooked($oldGateway, function () use ($runId, &$tookOver, $newGateway): void {
            if ($tookOver) {
                return;
            }

            $tookOver = true;
            $this->ageTheBeat($runId);
            $this->runner($newGateway)->run($runId);
        }))->run($runId);

        self::assertCount(1, $oldGateway->requests, 'the old worker made its one call, then lost the run: no call for the next batch');
        self::assertCount(2, $newGateway->requests);
        $stored = $this->reloaded($runId);
        self::assertSame(WritingStatus::Done->value, $stored->getStatus(), 'the old worker did not overwrite the status of the new one');
        self::assertSame('0.002000', $stored->getCost(), 'the two calls of the new worker, none of the old one');
        self::assertSame('Written title '.$a, $this->titleOf($a));
        self::assertSame('Written title '.$b, $this->titleOf($b));
        self::assertSame('Written title '.$c, $this->titleOf($c));
    }

    public function testTheRunBeatsBeforeEachCallOfTheAiNotOnlyAtEachBatch(): void
    {
        $model = $this->supplierModel();
        $a = $this->importRow('A', ['Désignation' => 'Source A', 'Taille' => 'M']);
        $b = $this->importRow('B', ['Désignation' => 'Source B', 'Taille' => 'M']);
        $runId = $this->launcher(new RecordingBus())->launch($model->id, ['de_DE'])->progress->runId;
        $beatsSeen = [];

        // one batch makes two calls (the writing, then the translation): each call ages the beat as a long call would
        $gateway = $this->hooked(
            new ScriptedGateway([$this->answer([$a, $b]), $this->translation([$a, $b])]),
            function () use ($runId, &$beatsSeen): void {
                $beatsSeen[] = $this->reloaded($runId)->getHeartbeatAt() > new \DateTimeImmutable('-2 minutes');
            },
            fn () => $this->ageTheBeat($runId),
        );
        $this->runner($gateway)->run($runId);

        self::assertSame([true, true], $beatsSeen, 'the beat is fresh when each of the two calls starts');
    }

    public function testALaunchTakesTheOwnerOfARunThatLostItsWorkerSoThatItsWorkerStopsAtItsNextBeat(): void
    {
        $model = $this->supplierModel();
        $a = $this->importRow('A', ['Désignation' => 'Source A', 'Taille' => 'M']);
        $launcher = $this->launcher(new RecordingBus());
        $runs = new WritingRunRepository();
        $oldRunId = $launcher->launch($model->id)->progress->runId;
        $old = $runs->claim($oldRunId);
        $this->ageTheBeat($oldRunId, '-30 minutes');

        $newRunId = $launcher->launch($model->id)->progress->runId;

        self::assertNotSame($oldRunId, $newRunId);
        self::assertSame([$a], array_map(static fn ($item): int => $item->getProductId(), $runs->pendingItems($runs->find($newRunId))), 'the sheet went to the new run');
        $abandoned = $this->reloaded($oldRunId);
        self::assertSame([WritingStatus::Failed->value, null], [$abandoned->getStatus(), $abandoned->getOwnerToken()]);
        $this->expectException(RunLost::class);
        $runs->beat($old);
    }
}
