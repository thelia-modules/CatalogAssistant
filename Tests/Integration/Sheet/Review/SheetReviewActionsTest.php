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

namespace CatalogAssistant\Tests\Integration\Sheet\Review;

use CatalogAssistant\Event\SheetsPublishedEvent;
use CatalogAssistant\Model\Map\SheetStateTableMap;
use CatalogAssistant\Model\SheetStateQuery;
use CatalogAssistant\Sheet\Review\PublicationJournal;
use CatalogAssistant\Sheet\Review\SheetReviewActions;
use CatalogAssistant\Sheet\Review\SheetReviewFilter;
use CatalogAssistant\Sheet\SheetStatus;
use CatalogAssistant\Supplier\SupplierModelRepository;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\HttpFoundation\Request;
use Thelia\Core\Security\SecurityContext;
use Thelia\Core\SharedCache\SharedCacheInvalidator;
use Thelia\Core\SharedCache\SharedCachePurgeQueue;
use Thelia\Model\AdminLogQuery;
use Thelia\Model\Map\ProductTableMap;
use Thelia\Model\ProductQuery;
use Thelia\Test\IntegrationTestCase;

final class SheetReviewActionsTest extends IntegrationTestCase
{
    use ReviewFixtures;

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

    private function actions(?RequestStack $requests = null, ?EventDispatcherInterface $dispatcher = null): SheetReviewActions
    {
        $container = static::getContainer();

        return new SheetReviewActions(
            new SupplierModelRepository(),
            $container->get(SharedCacheInvalidator::class),
            new PublicationJournal($requests ?? new RequestStack(), $container->get(SecurityContext::class)),
            $dispatcher ?? new EventDispatcher(),
        );
    }

    private function stateOf(int $productId): string
    {
        return (string) SheetStateQuery::create()->findOneByProductId($productId)->getState();
    }

    private function visible(int $productId): bool
    {
        return 1 === (int) ProductQuery::create()->findPk($productId)->getVisible();
    }

    private function forgetPools(): void
    {
        ProductTableMap::clearInstancePool();
        SheetStateTableMap::clearInstancePool();
    }

    public function testValidatePassesImportedAndToReviewSheetsOfTheModelAndIgnoresTheOthers(): void
    {
        $model = $this->supplierModel('Actions validate');
        $other = $this->supplierModel('Actions validate other');
        $imported = $this->sheet($model, 'V-1', SheetStatus::Imported);
        $toReview = $this->sheet($model, 'V-2', SheetStatus::ToReview);
        $unticked = $this->sheet($model, 'V-3', SheetStatus::Imported);
        $online = $this->sheet($model, 'V-4', SheetStatus::Online);
        $foreign = $this->sheet($other, 'V-5', SheetStatus::Imported);

        $count = $this->actions()->validate($model, [$imported, $toReview, $online, $foreign, $imported]);
        $this->forgetPools();

        self::assertSame(2, $count);
        self::assertSame(['validated', 'validated', 'imported', 'online', 'imported'], array_map($this->stateOf(...), [$imported, $toReview, $unticked, $online, $foreign]));
    }

    public function testValidateAllPassesTheImportedSheetsOfTheFilterAndKeepsTheOnesToReview(): void
    {
        $model = $this->supplierModel('Actions validate all');
        $other = $this->supplierModel('Actions validate all other');
        $template = $this->newTemplate('Casques');
        $elsewhere = $this->newTemplate('Gants');
        $toReview = [];
        $imported = [];

        for ($index = 1; $index <= 50; ++$index) {
            $isToReview = $index <= 3;
            $id = $this->sheet($model, \sprintf('VA-%02d', $index), $isToReview ? SheetStatus::ToReview : SheetStatus::Imported, ['templateId' => $template]);
            $isToReview ? $toReview[] = $id : $imported[] = $id;
        }

        $otherTemplate = $this->sheet($model, 'VA-X1', SheetStatus::Imported, ['templateId' => $elsewhere]);
        $otherModel = $this->sheet($other, 'VA-X2', SheetStatus::Imported, ['templateId' => $template]);

        self::assertSame(0, $this->actions()->validateAll(new SheetReviewFilter($model, $template, SheetStatus::ToReview, 'fr_FR')), 'the filter on the sheets to review validates nothing');
        $this->forgetPools();
        self::assertSame(['to_review'], array_unique(array_map($this->stateOf(...), $toReview)));
        self::assertSame(['imported'], array_unique(array_map($this->stateOf(...), $imported)));

        $count = $this->actions()->validateAll(new SheetReviewFilter($model, $template, null, 'fr_FR'));
        $this->forgetPools();

        self::assertSame(47, $count, '50 sheets of the tab, 3 of them to review');
        self::assertSame(['validated'], array_unique(array_map($this->stateOf(...), $imported)));
        self::assertSame(['to_review'], array_unique(array_map($this->stateOf(...), $toReview)));
        self::assertSame(['imported', 'imported'], [$this->stateOf($otherTemplate), $this->stateOf($otherModel)]);
    }

    public function testPublishPutsValidatedSheetsOnlineWithoutTogglingAndLeavesTheOthersAlone(): void
    {
        $model = $this->supplierModel('Actions publish');
        $other = $this->supplierModel('Actions publish other');
        $hidden = $this->sheet($model, 'P-1', SheetStatus::Validated);
        $visible = $this->sheet($model, 'P-2', SheetStatus::Validated, ['visible' => true]);
        $toReview = $this->sheet($model, 'P-3', SheetStatus::ToReview);
        $imported = $this->sheet($model, 'P-4', SheetStatus::Imported);
        $foreign = $this->sheet($other, 'P-5', SheetStatus::Validated);

        $result = $this->actions()->publish($model, -1);
        $this->forgetPools();

        self::assertSame([1, 1], [$result->published, $result->alreadyOnline]);
        self::assertSame([true, true], [$this->visible($hidden), $this->visible($visible)], 'the visible product is still visible');
        self::assertSame(['online', 'online'], [$this->stateOf($hidden), $this->stateOf($visible)]);
        self::assertSame(['to_review', 'imported', 'validated'], [$this->stateOf($toReview), $this->stateOf($imported), $this->stateOf($foreign)]);
        self::assertSame([false, false, false], [$this->visible($toReview), $this->visible($imported), $this->visible($foreign)]);

        $again = $this->actions()->publish($model, -1);
        $this->forgetPools();

        self::assertSame([0, 0], [$again->published, $again->alreadyOnline]);
        self::assertTrue($this->visible($hidden), 'a second call does not take the product offline');
    }

    public function testPublishFollowsTheTemplateAskedFor(): void
    {
        $model = $this->supplierModel('Actions publish template');
        $template = $this->newTemplate('Casques');
        $withTemplate = $this->sheet($model, 'PT-1', SheetStatus::Validated, ['templateId' => $template]);
        $without = $this->sheet($model, 'PT-2', SheetStatus::Validated);

        self::assertSame(1, $this->actions()->publish($model, 0)->published);
        $this->forgetPools();
        self::assertSame(['validated', 'online'], [$this->stateOf($withTemplate), $this->stateOf($without)]);

        self::assertSame(1, $this->actions()->publish($model, $template)->published);
        $this->forgetPools();
        self::assertSame('online', $this->stateOf($withTemplate));
    }

    public function testPublishWorksBySlicesOfTwoHundred(): void
    {
        $model = $this->supplierModel('Actions publish slices');
        $ids = [];

        for ($index = 1; $index <= 205; ++$index) {
            $ids[] = $this->sheet($model, \sprintf('PS-%03d', $index), SheetStatus::Validated, $index % 5 === 0 ? ['visible' => true] : []);
        }

        $result = $this->actions()->publish($model, -1);
        $this->forgetPools();

        self::assertSame([164, 41], [$result->published, $result->alreadyOnline]);
        self::assertSame(205, SheetStateQuery::create()->filterBySupplierModelId($model)->filterByState('online')->count());
        self::assertSame(205, ProductQuery::create()->filterById($ids)->filterByVisible(1)->count());
    }

    public function testSheetsThatAreNotValidatedDoNotHideTheValidatedOnesFromThePublication(): void
    {
        $model = $this->supplierModel('Actions publish starvation');

        for ($index = 1; $index <= 205; ++$index) {
            $this->sheet($model, \sprintf('PV-%03d', $index), SheetStatus::Imported);
        }

        $validated = [$this->sheet($model, 'PV-206', SheetStatus::Validated), $this->sheet($model, 'PV-207', SheetStatus::Validated)];

        self::assertSame(2, $this->actions()->publish($model, -1)->published);
        $this->forgetPools();
        self::assertSame(['online', 'online'], array_map($this->stateOf(...), $validated));
    }

    public function testThePagesOfTheProductsMadeVisibleArePurgedFromTheSharedCache(): void
    {
        $model = $this->supplierModel('Actions publish cache');
        $hidden = $this->sheet($model, 'PC-1', SheetStatus::Validated);
        $visible = $this->sheet($model, 'PC-2', SheetStatus::Validated, ['visible' => true]);
        $toReview = $this->sheet($model, 'PC-3', SheetStatus::ToReview);
        $queue = static::getContainer()->get(SharedCachePurgeQueue::class);
        $queue->reset();

        $this->actions()->publish($model, -1);

        $keys = (new \ReflectionProperty(SharedCachePurgeQueue::class, 'keys'))->getValue($queue);
        self::assertArrayHasKey('product-'.$hidden, $keys);
        self::assertArrayHasKey('products', $keys);
        self::assertArrayNotHasKey('product-'.$visible, $keys, 'its page did not change');
        self::assertArrayNotHasKey('product-'.$toReview, $keys);
        $queue->reset();
    }

    public function testTheProductsMadeVisibleGetANewUpdateDateAndTheOnesVisibleAlreadyDoNot(): void
    {
        $model = $this->supplierModel('Actions publish dates');
        $hidden = $this->sheet($model, 'PD-1', SheetStatus::Validated);
        $visible = $this->sheet($model, 'PD-2', SheetStatus::Validated, ['visible' => true]);
        ProductQuery::create()->filterById([$hidden, $visible])->update(['UpdatedAt' => '2001-02-03 04:05:06']);
        $this->forgetPools();

        $this->actions()->publish($model, -1);
        $this->forgetPools();

        self::assertGreaterThan(strtotime('-1 minute'), ProductQuery::create()->findPk($hidden)->getUpdatedAt()->getTimestamp(), 'the product made visible was touched');
        self::assertSame('2001-02-03 04:05:06', ProductQuery::create()->findPk($visible)->getUpdatedAt()->format('Y-m-d H:i:s'), 'a product visible already was not');
    }

    public function testEachSliceTellsTheOtherModulesWhichProductsWentOnlineAndLeavesOutTheVisibleOnes(): void
    {
        $model = $this->supplierModel('Actions publish event');
        $hidden = [];

        for ($index = 1; $index <= 205; ++$index) {
            $hidden[] = $this->sheet($model, \sprintf('PE-%03d', $index), SheetStatus::Validated);
        }

        $visible = $this->sheet($model, 'PE-999', SheetStatus::Validated, ['visible' => true]);
        $dispatcher = new EventDispatcher();
        $events = [];
        $dispatcher->addListener(SheetsPublishedEvent::class, static function (SheetsPublishedEvent $event) use (&$events): void {
            $events[] = $event;
        });

        $this->actions(null, $dispatcher)->publish($model, -1);

        self::assertCount(2, $events, 'one event by slice');
        self::assertSame($model, $events[0]->supplierModelId);
        $listed = array_merge($events[0]->productIds, $events[1]->productIds);
        sort($listed);
        self::assertSame($hidden, $listed);
        self::assertNotContains($visible, $listed);
    }

    public function testNoEventIsDispatchedWhenNothingWentOnline(): void
    {
        $model = $this->supplierModel('Actions publish no event');
        $this->sheet($model, 'PN-1', SheetStatus::Validated, ['visible' => true]);
        $this->sheet($model, 'PN-2', SheetStatus::ToReview);
        $dispatcher = new EventDispatcher();
        $count = 0;
        $dispatcher->addListener(SheetsPublishedEvent::class, static function () use (&$count): void {
            ++$count;
        });

        $this->actions(null, $dispatcher)->publish($model, -1);

        self::assertSame(0, $count);
    }

    public function testOneLineOfTheAdministrationLogTellsHowManySheetsWentOnline(): void
    {
        $model = $this->supplierModel('Actions publish log');
        $this->sheet($model, 'PL-1', SheetStatus::Validated);
        $this->sheet($model, 'PL-2', SheetStatus::Validated, ['visible' => true]);
        $requests = new RequestStack();
        $requests->push(Request::create('/admin/catalog-assistant/publish', 'POST'));
        $before = AdminLogQuery::create()->filterByResource('admin.catalogassistant.publish')->count();

        $this->actions($requests)->publish($model, -1);
        $this->actions($requests)->publish($model, -1);

        $logs = AdminLogQuery::create()->filterByResource('admin.catalogassistant.publish')->orderById()->find();
        self::assertCount($before + 1, $logs, 'a call that finds nothing to put online writes nothing');
        $line = $logs->getLast();
        self::assertSame($model, $line->getResourceId());
        self::assertStringContainsString('Put 2 sheets online', $line->getMessage());
        self::assertStringContainsString('Actions publish log', $line->getMessage());
    }

    public function testASliceOnlyMovesTheSheetsThatAreStillValidatedOfTheModelOnceTheyAreLocked(): void
    {
        $model = $this->supplierModel('Actions slice recheck');
        $other = $this->supplierModel('Actions slice recheck other');
        $validated = $this->sheet($model, 'SR-1', SheetStatus::Validated);
        $changedMeanwhile = $this->sheet($model, 'SR-2', SheetStatus::ToReview);
        $foreign = $this->sheet($other, 'SR-3', SheetStatus::Validated);

        [$madeVisible, $wasVisible] = (new \ReflectionMethod(SheetReviewActions::class, 'publishSlice'))->invoke($this->actions(), $model, [$validated, $changedMeanwhile, $foreign]);
        $this->forgetPools();

        self::assertSame([[$validated], 0], [$madeVisible, $wasVisible]);
        self::assertSame(['online', 'to_review', 'validated'], array_map($this->stateOf(...), [$validated, $changedMeanwhile, $foreign]));
        self::assertSame([false, false], [$this->visible($changedMeanwhile), $this->visible($foreign)]);
    }
}
