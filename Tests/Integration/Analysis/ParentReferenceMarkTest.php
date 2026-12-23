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

use CatalogAssistant\Analysis\ReviewMarkRepository;
use CatalogAssistant\Analysis\SeriesRepository;
use CatalogAssistant\Sheet\SheetStateRepository;
use CatalogAssistant\Sheet\SheetStatus;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CatalogAssistant\Tests\Ai\ScriptedGateway;
use CatalogAssistant\Tests\Integration\CreatesProducts;
use CatalogAssistant\Tests\TemporaryDirectory;
use CsvImporter\Event\RowWrittenEvent;
use CsvImporter\Import\ImportMode;
use CsvImporter\Job\ImportJobRepository;
use CsvImporter\Mapping\ImportMapping;
use CsvImporter\Profile\ImportProfile;
use CsvImporter\Profile\ProfileRepository;
use Thelia\Test\IntegrationTestCase;

/**
 * A supplier file that has no family column and gathers its lines by key columns: the reference of a product is
 * computed by the importer, and the marks of the products whose category the AI was not sure of are found from it.
 */
final class ParentReferenceMarkTest extends IntegrationTestCase
{
    use AnalysisFixtures;
    use CreatesProducts;
    use TemporaryDirectory;

    private int $profileId;
    private int $jobId;
    private SupplierModelDefinition $model;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createShop();

        $this->profileId = (new ProfileRepository())->save(new ImportProfile(null, 'Grouped by key columns', ';', 'UTF-8', null, ImportMapping::fromJson('{"REF":{"field":"reference"}}')))->id;
        $data = self::acmeShopData('Grouped zz');
        unset($data['profile']['columns']['Famille']);
        $data['profile']['rules'] = [];
        $data['profile']['grouping'] = ['keyColumns' => ['Désignation'], 'prefix' => 'P-'];
        $this->model = (new SupplierModelRepository())->save(SupplierModelDefinition::fromArray($data)->withProfileId($this->profileId));
        $this->jobId = (new ImportJobRepository())->create($this->profileId, 'a.csv', 'a.csv', ImportMode::CreateOrUpdate, false, null)->getId();
    }

    /**
     * @return array<string, string> the line of a product after the rules of the profile
     */
    private function cells(int $number): array
    {
        return ['REF' => \sprintf('R-%02d-M', $number), 'Désignation' => \sprintf('Product %02d', $number), 'Famille' => 'X', 'Taille' => 'M', 'Prix' => '10,00'];
    }

    public function testASheetWhoseNewCategoryWasPassedWithoutAnAnswerIsToReviewEvenWhenTheReferenceIsComputed(): void
    {
        $lines = array_map(static fn (int $number): string => \sprintf('R-%02d-M;Product %02d;X;M;10,00', $number, $number), range(1, 25));
        $matches = array_map(static fn (int $id): array => ['id' => $id, 'target' => 'Casques zz > Trial zz', 'alternatives' => [], 'certainty' => 0.9, 'reason' => 'Looks like helmets'], range(1, 25));

        $outcome = $this->analyzer(new ScriptedGateway([self::matchesAnswer($matches)]))->analyse('Whatever', $this->deposit($lines), $this->locale());

        $service = $this->seriesService();

        foreach (\array_slice((new SeriesRepository())->find((int) $outcome->seriesId)->openQuestions(), 0, 20) as $question) {
            $service->answer($question->id, ['category' => 'Casques zz > Trial zz']);
        }

        $service->finish((int) $outcome->seriesId, true);

        $marks = (new ReviewMarkRepository())->forModel((int) $this->model->id);

        self::assertCount(5, $marks);
        self::assertSame([ReviewMarkRepository::PARENT_REFERENCE], array_values(array_unique(array_column($marks, 'column'))));

        $overflowing = $this->createProduct('GROUPED-25');
        $asked = $this->createProduct('GROUPED-01');
        $dispatcher = static::getContainer()->get('event_dispatcher');
        $dispatcher->dispatch(new RowWrittenEvent($this->jobId, $this->profileId, 2, $overflowing, $overflowing + 1000, true, $this->cells(25), []));
        $dispatcher->dispatch(new RowWrittenEvent($this->jobId, $this->profileId, 3, $asked, $asked + 1000, true, $this->cells(1), []));

        $sheets = static::getContainer()->get(SheetStateRepository::class);

        self::assertSame(SheetStatus::ToReview, $sheets->statusOf($overflowing), 'the product of the 25th reference was passed without an answer');
        self::assertSame('Looks like helmets', array_values($sheets->reasonsOf($overflowing))[0]);
        self::assertSame(SheetStatus::Imported, $sheets->statusOf($asked), 'the first 20 were answered: no mark');
    }
}
