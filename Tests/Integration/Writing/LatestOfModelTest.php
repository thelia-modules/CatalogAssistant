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

use CatalogAssistant\Model\WritingRunQuery;
use CatalogAssistant\Writing\WritingProgress;
use CatalogAssistant\Writing\WritingRunRepository;
use CatalogAssistant\Writing\WritingStatus;
use Thelia\Test\IntegrationTestCase;

final class LatestOfModelTest extends IntegrationTestCase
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

    public function testAModelThatNeverWroteHasNoLatestRun(): void
    {
        $model = $this->supplierModel();

        self::assertNull($this->launcher(new RecordingBus())->latestOfModel($model->id));
        self::assertNull((new WritingRunRepository())->latestOfModel($model->id));
    }

    public function testTheLatestRunIsTheLastOneCreatedWhateverItsStateAndItsFiguresAreThoseOfThatRun(): void
    {
        $model = $this->supplierModel();
        $first = $this->importRow('LAT-1', []);
        $second = $this->importRow('LAT-2', []);
        $third = $this->importRow('LAT-3', []);
        $runs = new WritingRunRepository();
        $launcher = $this->launcher(new RecordingBus());

        $older = $runs->create($model->id, [], [$first], null);
        WritingRunQuery::create()->filterById($older->getId())->update(['Status' => WritingStatus::Done->value]);
        $newer = $runs->create($model->id, ['de_DE'], [$second, $third], null);
        WritingRunQuery::create()->filterById($newer->getId())->update(['Status' => WritingStatus::Paused->value, 'Message' => 'The AI budget of the shop is spent for now. Resume once the budget is raised in the AI settings of Thelia, or next month.']);

        $progress = $launcher->latestOfModel($model->id);

        self::assertInstanceOf(WritingProgress::class, $progress);
        self::assertSame($newer->getId(), $progress->runId);
        self::assertSame(WritingStatus::Paused, $progress->status);
        self::assertSame(2, $progress->total);
        self::assertSame(2, $progress->pending);
        self::assertSame(['de_DE'], $progress->locales);
        self::assertSame($progress->runId, $launcher->progress($newer->getId())->runId);
    }

    public function testTheRunOfAnotherModelIsNeverReturned(): void
    {
        $model = $this->supplierModel();
        $mine = $this->importRow('LAT-4', []);
        $run = (new WritingRunRepository())->create($model->id, [], [$mine], null);
        $other = $this->supplierModel();
        (new WritingRunRepository())->create($other->id, [], [$this->importRow('LAT-5', [])], null);

        $first = $this->launcher(new RecordingBus());

        self::assertSame($run->getId(), $first->latestOfModel($model->id)?->runId);
    }
}
