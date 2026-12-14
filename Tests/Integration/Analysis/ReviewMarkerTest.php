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

namespace CatalogAssistant\Tests\Integration\Analysis;

use CatalogAssistant\Analysis\ReviewMarker;
use CatalogAssistant\Analysis\ReviewMarkRepository;
use CatalogAssistant\Listener\ManualEditGuard;
use CatalogAssistant\Sheet\SheetStateRepository;
use CatalogAssistant\Sheet\SheetStatus;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CatalogAssistant\Tests\Integration\CreatesProducts;
use CatalogAssistant\Tests\Unit\Supplier\SupplierModelDefinitionTest;
use CsvImporter\Event\RowWrittenEvent;
use CsvImporter\Import\ImportMode;
use CsvImporter\Job\ImportJobRepository;
use CsvImporter\Mapping\ImportMapping;
use CsvImporter\Profile\ImportProfile;
use CsvImporter\Profile\ProfileRepository;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Test\IntegrationTestCase;

final class ReviewMarkerTest extends IntegrationTestCase
{
    use CreatesProducts;

    private int $profileId;
    private int $modelId;
    private int $jobId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->profileId = (new ProfileRepository())->save(new ImportProfile(null, 'Review marker', ';', 'UTF-8', null, ImportMapping::fromJson('{"REF":{"field":"reference"}}')))->id;
        $this->modelId = (int) (new SupplierModelRepository())->save(SupplierModelDefinition::fromArray(SupplierModelDefinitionTest::example())->withProfileId($this->profileId))->id;
        $this->jobId = (new ImportJobRepository())->create($this->profileId, 'a.csv', 'a.csv', ImportMode::CreateOrUpdate, false, null)->getId();
    }

    private function dispatcher(): EventDispatcherInterface
    {
        return static::getContainer()->get('event_dispatcher');
    }

    /**
     * @param array<string, string> $cells
     */
    private function row(int $productId, array $cells, bool $created = true, ?int $profileId = null): void
    {
        $this->dispatcher()->dispatch(new RowWrittenEvent($this->jobId, $profileId ?? $this->profileId, 2, $productId, $productId + 1000, $created, $cells, []));
    }

    public function testASheetThatHoldsAValuePassedWithoutAnswerIsToReviewWithTheReasonAfterTheGuardMarkedItImported(): void
    {
        $marks = new ReviewMarkRepository();
        $marks->add($this->modelId, 'Famille (as in the file)', 'Gilets ', 'The family was matched without an answer');
        $touched = $this->createProduct('MARK-1');
        $untouched = $this->createProduct('MARK-2');

        $this->row($touched, ['Famille (as in the file)' => 'GILETS', 'Famille' => 'Gilets']);
        $this->row($untouched, ['Famille (as in the file)' => 'CASQUES JET']);

        $sheets = static::getContainer()->get(SheetStateRepository::class);

        self::assertSame(SheetStatus::ToReview, $sheets->statusOf($touched), 'the guard says imported first, the marker wins');
        self::assertSame(['Famille (as in the file)' => 'The family was matched without an answer'], $sheets->reasonsOf($touched));
        self::assertSame(SheetStatus::Imported, $sheets->statusOf($untouched));
    }

    public function testTheMarkerRunsAfterTheGuardOfManualEdits(): void
    {
        $order = [];

        foreach ($this->dispatcher()->getListeners(RowWrittenEvent::class) as $listener) {
            if (\is_array($listener) && ($listener[0] instanceof ManualEditGuard || $listener[0] instanceof ReviewMarker)) {
                $order[] = $listener[0]::class;
            }
        }

        self::assertSame([ManualEditGuard::class, ReviewMarker::class], $order);
        self::assertLessThan(0, ReviewMarker::PRIORITY);
    }

    public function testAnEveryLineMarkReachesEachSheetOfTheImport(): void
    {
        (new ReviewMarkRepository())->add($this->modelId, ReviewMarkRepository::EVERY_LINE, null, 'The file was not analysed with the merchant');
        $one = $this->createProduct('MARK-3');
        $two = $this->createProduct('MARK-4');

        $this->row($one, ['x' => 'y']);
        $this->row($two, []);

        $sheets = static::getContainer()->get(SheetStateRepository::class);

        self::assertSame(SheetStatus::ToReview, $sheets->statusOf($one));
        self::assertSame(SheetStatus::ToReview, $sheets->statusOf($two));
    }

    public function testAValidatedSheetIsNeverTakenBackToReview(): void
    {
        (new ReviewMarkRepository())->add($this->modelId, ReviewMarkRepository::EVERY_LINE, null, 'Reason');
        $product = $this->createProduct('MARK-5');
        $sheets = static::getContainer()->get(SheetStateRepository::class);
        $sheets->set($product, SheetStatus::Validated, null, $this->modelId);

        $this->row($product, ['x' => 'y'], false);

        self::assertSame(SheetStatus::Validated, $sheets->statusOf($product));
    }

    public function testAnImportThatIsNotOfASupplierModelIsLeftAlone(): void
    {
        $other = (new ProfileRepository())->save(new ImportProfile(null, 'Plain profile', ';', 'UTF-8', null, ImportMapping::fromJson('{"REF":{"field":"reference"}}')))->id;
        (new ReviewMarkRepository())->add($this->modelId, ReviewMarkRepository::EVERY_LINE, null, 'Reason');
        $product = $this->createProduct('MARK-6');

        $this->row($product, ['x' => 'y'], true, $other);

        self::assertNull(static::getContainer()->get(SheetStateRepository::class)->statusOf($product));
    }

    public function testAValueLongerThanTheColumnStillTriggersItsMarkAndOnlyItsOwn(): void
    {
        $long = str_repeat('Long family name of a supplier ', 12);
        $sharingTheStart = substr($long, 0, 300).' but not the same';
        (new ReviewMarkRepository())->add($this->modelId, 'Famille (as in the file)', $long, 'The family was matched without an answer');
        $touched = $this->createProduct('MARK-7');
        $other = $this->createProduct('MARK-8');

        $this->row($touched, ['Famille (as in the file)' => strtoupper($long).' ']);
        $this->row($other, ['Famille (as in the file)' => $sharingTheStart]);

        $sheets = static::getContainer()->get(SheetStateRepository::class);

        self::assertGreaterThan(255, mb_strlen($long));
        self::assertSame(SheetStatus::ToReview, $sheets->statusOf($touched));
        self::assertSame(SheetStatus::Imported, $sheets->statusOf($other), 'the same first 255 characters is not the same value');
    }

    public function testAMarkIsStoredOnceWhateverTheCaseOrTheSpacesOfTheValue(): void
    {
        $marks = new ReviewMarkRepository();
        $long = str_repeat('Another long family ', 20);

        $marks->add($this->modelId, 'Famille (as in the file)', $long, 'Reason');
        $marks->add($this->modelId, 'Famille (as in the file)', ' '.strtoupper($long), 'Reason');
        $marks->add($this->modelId, 'Famille (as in the file)', 'Gilets', 'Reason');
        $marks->add($this->modelId, 'Famille (as in the file)', ' GILETS', 'Reason');

        self::assertCount(2, $marks->forModel($this->modelId));
        self::assertLessThanOrEqual(255, max(array_map('mb_strlen', array_column($marks->forModel($this->modelId), 'value'))));
    }
}
