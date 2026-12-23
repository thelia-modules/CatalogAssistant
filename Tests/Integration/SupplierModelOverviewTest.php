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

use CatalogAssistant\Deposit\DepositRepository;
use CatalogAssistant\Model\DepositQuery;
use CatalogAssistant\Sheet\SheetStateRepository;
use CatalogAssistant\Sheet\SheetStatus;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Supplier\SupplierModelOverview;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CatalogAssistant\Tests\Unit\Supplier\SupplierModelDefinitionTest;
use Thelia\Test\IntegrationTestCase;

final class SupplierModelOverviewTest extends IntegrationTestCase
{
    use CreatesProducts;

    public function testEachModelShowsItsSheetsAndTheOnesToReviewAndNeverTheSheetsOfAnother(): void
    {
        $repository = new SupplierModelRepository();
        $busy = $repository->save($this->model('Overview busy '.uniqid()));
        $quiet = $repository->save($this->model('Overview quiet '.uniqid()));
        $other = $repository->save($this->model('Overview other '.uniqid()));
        $states = new SheetStateRepository();

        foreach ([SheetStatus::Imported, SheetStatus::ToReview, SheetStatus::ToReview, SheetStatus::Validated, SheetStatus::Online] as $index => $status) {
            $states->set($this->createProduct('OV-B'.$index), $status, null, $busy->id);
        }

        $states->set($this->createProduct('OV-O'), SheetStatus::ToReview, null, $other->id);
        $states->set($this->createProduct('OV-N'), SheetStatus::ToReview, null, null);

        $byId = [];

        foreach ((new SupplierModelOverview($repository))->all() as $entry) {
            $byId[$entry['model']->id] = $entry;
        }

        self::assertSame(['model', 'sheets', 'toReview', 'withdrawn', 'lastDepositAt'], array_keys($byId[$busy->id]));
        self::assertEquals($busy, $byId[$busy->id]['model']);
        self::assertSame(5, $byId[$busy->id]['sheets']);
        self::assertSame(2, $byId[$busy->id]['toReview']);
        self::assertNull($byId[$busy->id]['lastDepositAt']);
        self::assertSame(0, $byId[$quiet->id]['sheets']);
        self::assertSame(0, $byId[$quiet->id]['toReview']);
        self::assertSame(1, $byId[$other->id]['sheets']);
        self::assertSame(1, $byId[$other->id]['toReview']);
    }

    public function testTheModelsComeInTheOrderOfTheRepositoryAndTheFiguresAreCountedInOneQuery(): void
    {
        $repository = new SupplierModelRepository();
        $repository->save($this->model('Overview b '.uniqid()));
        $repository->save($this->model('Overview a '.uniqid()));

        $overview = (new SupplierModelOverview($repository))->all();

        self::assertSame(array_map(static fn (SupplierModelDefinition $model): ?int => $model->id, $repository->all()), array_map(static fn (array $entry): ?int => $entry['model']->id, $overview));
    }

    public function testTheLastDepositDateOfEachModelIsTheLatestOfItsOwnDeposits(): void
    {
        $repository = new SupplierModelRepository();
        $model = $repository->save($this->model('Overview dated '.uniqid()));
        $other = $repository->save($this->model('Overview dated other '.uniqid()));
        $none = $repository->save($this->model('Overview undated '.uniqid()));
        $deposits = new DepositRepository();

        foreach ([[$model->id, '2026-03-01 10:00:00'], [$model->id, '2026-05-02 11:30:00'], [$model->id, '2026-04-01 09:00:00'], [$other->id, '2026-06-15 08:00:00']] as [$modelId, $date]) {
            $deposit = $deposits->create($modelId, null, [], null);
            DepositQuery::create()->filterById($deposit->id)->update(['CreatedAt' => $date]);
        }

        $byId = [];

        foreach ((new SupplierModelOverview($repository))->all() as $entry) {
            $byId[$entry['model']->id] = $entry;
        }

        self::assertSame('2026-05-02 11:30:00', $byId[$model->id]['lastDepositAt']?->format('Y-m-d H:i:s'));
        self::assertSame('2026-06-15 08:00:00', $byId[$other->id]['lastDepositAt']?->format('Y-m-d H:i:s'));
        self::assertNull($byId[$none->id]['lastDepositAt']);
    }

    private function model(string $name): SupplierModelDefinition
    {
        return SupplierModelDefinition::fromArray(array_replace(SupplierModelDefinitionTest::example(), ['name' => $name]));
    }
}
