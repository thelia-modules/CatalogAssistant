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

use CatalogAssistant\Analysis\Run\AnalysisRunRepository;
use CatalogAssistant\Analysis\Run\AnalysisStatus;
use CatalogAssistant\Deposit\DepositRepository;
use CatalogAssistant\FeatureReference\Run\FeatureRunRepository;
use CatalogAssistant\Model\AnalysisRunQuery;
use CatalogAssistant\Model\AnalysisSeries;
use CatalogAssistant\Model\AnalysisSeriesQuery;
use CatalogAssistant\Model\FeatureReferenceProposal;
use CatalogAssistant\Model\FeatureReferenceProposalQuery;
use CatalogAssistant\Model\FeatureRunQuery;
use CatalogAssistant\Model\Map\AnalysisRunTableMap;
use CatalogAssistant\Model\Map\FeatureRunTableMap;
use CatalogAssistant\Model\Map\WritingRunTableMap;
use CatalogAssistant\Model\ReviewMark;
use CatalogAssistant\Model\ReviewMarkQuery;
use CatalogAssistant\Model\SheetStateQuery;
use CatalogAssistant\Model\SupplierModelQuery;
use CatalogAssistant\Model\WritingCost;
use CatalogAssistant\Model\WritingCostQuery;
use CatalogAssistant\Model\WritingItemQuery;
use CatalogAssistant\Model\WritingRunQuery;
use CatalogAssistant\Model\WritingSheet;
use CatalogAssistant\Model\WritingSheetQuery;
use CatalogAssistant\Sheet\SheetStateRepository;
use CatalogAssistant\Sheet\SheetStatus;
use CatalogAssistant\Supplier\ModelInUse;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CatalogAssistant\Tests\Unit\Supplier\SupplierModelDefinitionTest;
use CatalogAssistant\Writing\WritingRunRepository;
use CatalogAssistant\Writing\WritingStatus;
use CsvImporter\Import\ImportMode;
use CsvImporter\Job\ImportJobRepository;
use CsvImporter\Job\JobStatus;
use CsvImporter\Mapping\ImportMapping;
use CsvImporter\Model\CsvImporterJobQuery;
use CsvImporter\Model\CsvImporterProfileQuery;
use CsvImporter\Model\Map\CsvImporterJobTableMap;
use CsvImporter\Profile\ImportProfile;
use CsvImporter\Profile\ProfileRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use Thelia\Test\IntegrationTestCase;

final class SupplierModelDeleteTest extends IntegrationTestCase
{
    use CreatesProducts;

    public function testADeletedModelTakesItsDependantsAndItsCsvImporterProfileWithItAndKeepsTheStateOfItsSheetsAndTheJobs(): void
    {
        [$model, $profileId] = $this->modelWithProfile();
        $productId = $this->createProduct('DEL-1');
        (new SheetStateRepository())->set($productId, SheetStatus::ToReview, ['category' => 'No category'], $model->id);
        (new AnalysisSeries())->setSupplierModelId($model->id)->setName('Series')->setLocale('en_US')->save();
        (new ReviewMark())->setSupplierModelId($model->id)->setColumnName('Colour')->setReason('Unknown value')->save();
        (new WritingSheet())->setProductId($productId)->setSupplierModelId($model->id)->setSource('{}')->setSourceFingerprint(str_repeat('a', 64))->save();
        (new WritingCost())->setSupplierModelId($model->id)->setKind('write')->setUnits(1)->setCost('0.01')->save();
        (new FeatureReferenceProposal())->setSupplierModelId($model->id)->setPayload('{}')->save();
        $run = (new WritingRunRepository())->create($model->id, [], [$productId], null);
        WritingRunQuery::create()->filterById($run->getId())->update(['Status' => WritingStatus::Done->value]);
        $job = (new ImportJobRepository())->create($profileId, '/tmp/none.csv', 'none.csv', ImportMode::UpdateOnly, false, null);
        CsvImporterJobQuery::create()->filterById($job->getId())->update(['Status' => JobStatus::Done->value]);

        (new SupplierModelRepository())->delete($model->id);

        self::assertNull((new SupplierModelRepository())->find($model->id));
        self::assertSame(0, SupplierModelQuery::create()->filterById($model->id)->count());
        self::assertSame(0, AnalysisSeriesQuery::create()->filterBySupplierModelId($model->id)->count());
        self::assertSame(0, ReviewMarkQuery::create()->filterBySupplierModelId($model->id)->count());
        self::assertSame(0, WritingSheetQuery::create()->filterBySupplierModelId($model->id)->count());
        self::assertSame(0, WritingCostQuery::create()->filterBySupplierModelId($model->id)->count());
        self::assertSame(0, FeatureReferenceProposalQuery::create()->filterBySupplierModelId($model->id)->count());
        self::assertSame(0, WritingRunQuery::create()->filterBySupplierModelId($model->id)->count());
        self::assertSame(0, WritingItemQuery::create()->filterByRunId($run->getId())->count());

        $state = SheetStateQuery::create()->findOneByProductId($productId);
        self::assertNotNull($state, 'the state of the sheet stays');
        self::assertNull($state->getSupplierModelId());
        self::assertSame('to_review', $state->getState());
        self::assertNull(CsvImporterProfileQuery::create()->findPk($profileId), 'the profile of CsvImporter goes with the model');
        CsvImporterJobTableMap::clearInstancePool();
        $keptJob = CsvImporterJobQuery::create()->findPk($job->getId());
        self::assertNotNull($keptJob, 'the job that used the profile stays');
        self::assertNull($keptJob->getProfileId(), 'without profile');
    }

    public function testTheProfileOfAModelThatIsRefusedStaysAndSoDoesAnImportRunWithItOutsideTheAssistant(): void
    {
        [$model, $profileId] = $this->modelWithProfile();
        $job = (new ImportJobRepository())->create($profileId, '/tmp/none.csv', 'none.csv', ImportMode::UpdateOnly, false, null);
        CsvImporterJobQuery::create()->filterById($job->getId())->update(['Status' => JobStatus::Running->value]);

        try {
            (new SupplierModelRepository())->delete($model->id);
            self::fail('A model whose profile runs an import must not be deleted');
        } catch (ModelInUse) {
        }

        self::assertNotNull((new SupplierModelRepository())->find($model->id));
        self::assertNotNull(CsvImporterProfileQuery::create()->findPk($profileId));
    }

    public function testAProfileAnotherModelStillPointsAtStaysWhenTheModelIsDeleted(): void
    {
        [$model, $profileId] = $this->modelWithProfile();
        [$other] = $this->modelWithProfile();
        SupplierModelQuery::create()->filterById($other->id)->update(['ProfileId' => $profileId]);

        (new SupplierModelRepository())->delete($model->id);

        self::assertNull((new SupplierModelRepository())->find($model->id));
        self::assertNotNull(CsvImporterProfileQuery::create()->findPk($profileId), 'the profile is still the one of another model');
    }

    public function testAModelWithoutProfileIsDeletedAndAProfileOfAnotherModelStays(): void
    {
        [$model] = $this->modelWithProfile();
        [$other, $otherProfileId] = $this->modelWithProfile();
        SupplierModelQuery::create()->filterById($model->id)->update(['ProfileId' => null]);

        (new SupplierModelRepository())->delete($model->id);

        self::assertNull((new SupplierModelRepository())->find($model->id));
        self::assertNotNull(CsvImporterProfileQuery::create()->findPk($otherProfileId));
        self::assertNotNull((new SupplierModelRepository())->find($other->id));
    }

    #[DataProvider('livingStatuses')]
    public function testAModelWithAQueuedOrRunningWritingRunIsRefusedAndNothingIsDeleted(WritingStatus $status): void
    {
        [$model] = $this->modelWithProfile();
        $productId = $this->createProduct('DEL-2');
        (new SheetStateRepository())->set($productId, SheetStatus::Imported, null, $model->id);
        $run = (new WritingRunRepository())->create($model->id, [], [$productId], null);
        WritingRunQuery::create()->filterById($run->getId())->update(['Status' => $status->value, 'HeartbeatAt' => date('Y-m-d H:i:s')]);
        WritingRunTableMap::clearInstancePool();

        try {
            (new SupplierModelRepository())->delete($model->id);
            self::fail('The model of a '.$status->value.' run must not be deleted');
        } catch (ModelInUse $refused) {
            self::assertSame(ModelInUse::MESSAGE, $refused->getMessage());
        }

        self::assertNotNull((new SupplierModelRepository())->find($model->id));
        self::assertSame(1, WritingRunQuery::create()->filterBySupplierModelId($model->id)->count());
        self::assertSame(1, WritingItemQuery::create()->filterByRunId($run->getId())->count());
        self::assertSame($model->id, SheetStateQuery::create()->findOneByProductId($productId)->getSupplierModelId());
    }

    /**
     * @return iterable<string, array{WritingStatus}>
     */
    public static function livingStatuses(): iterable
    {
        yield 'queued' => [WritingStatus::Queued];
        yield 'running' => [WritingStatus::Running];
    }

    #[DataProvider('endedStatuses')]
    public function testARunThatPausedFailedOrIsDoneDoesNotHoldTheModel(WritingStatus $status): void
    {
        [$model] = $this->modelWithProfile();
        $productId = $this->createProduct('DEL-3');
        $run = (new WritingRunRepository())->create($model->id, [], [$productId], null);
        WritingRunQuery::create()->filterById($run->getId())->update(['Status' => $status->value]);
        WritingRunTableMap::clearInstancePool();

        (new SupplierModelRepository())->delete($model->id);

        self::assertNull((new SupplierModelRepository())->find($model->id));
    }

    /**
     * @return iterable<string, array{WritingStatus}>
     */
    public static function endedStatuses(): iterable
    {
        yield 'paused' => [WritingStatus::Paused];
        yield 'failed' => [WritingStatus::Failed];
        yield 'done' => [WritingStatus::Done];
    }

    public function testARunOfAnotherModelDoesNotHoldThisOne(): void
    {
        [$model] = $this->modelWithProfile();
        [$other] = $this->modelWithProfile();
        $run = (new WritingRunRepository())->create($other->id, [], [$this->createProduct('DEL-4')], null);
        WritingRunQuery::create()->filterById($run->getId())->update(['Status' => WritingStatus::Running->value, 'HeartbeatAt' => date('Y-m-d H:i:s')]);
        WritingRunTableMap::clearInstancePool();

        (new SupplierModelRepository())->delete($model->id);

        self::assertNull((new SupplierModelRepository())->find($model->id));
        self::assertNotNull((new SupplierModelRepository())->find($other->id));
    }

    public function testDeletingAnUnknownModelChangesNothing(): void
    {
        [$model] = $this->modelWithProfile();

        (new SupplierModelRepository())->delete($model->id + 1000);

        self::assertNotNull((new SupplierModelRepository())->find($model->id));
    }

    public function testTheRefusalIsTranslatedInBothLocales(): void
    {
        foreach (['fr_FR', 'en_US'] as $locale) {
            $catalog = require \dirname(__DIR__, 2).'/I18n/backOffice/default-twig/'.$locale.'.php';

            self::assertNotSame('', $catalog[ModelInUse::MESSAGE] ?? '', $locale);
        }

        $french = require \dirname(__DIR__, 2).'/I18n/backOffice/default-twig/fr_FR.php';
        self::assertNotSame(ModelInUse::MESSAGE, $french[ModelInUse::MESSAGE]);
    }

    public function testAWritingRunThatSaysItRunsButHasNotBeatenForTooLongDoesNotHoldTheModel(): void
    {
        [$model] = $this->modelWithProfile();
        $run = (new WritingRunRepository())->create($model->id, [], [$this->createProduct('DEL-5')], null);
        $stale = date('Y-m-d H:i:s', time() - WritingRunRepository::STALE_AFTER_SECONDS - 60);
        WritingRunQuery::create()->filterById($run->getId())->update(['Status' => WritingStatus::Running->value, 'HeartbeatAt' => $stale]);
        WritingRunTableMap::clearInstancePool();

        (new SupplierModelRepository())->delete($model->id);

        self::assertNull((new SupplierModelRepository())->find($model->id));
    }

    #[DataProvider('livingAnalysisStatuses')]
    public function testAModelWithAWaitingOrWorkingAnalysisOfOneOfItsDepositsIsRefused(AnalysisStatus $status): void
    {
        [$model] = $this->modelWithProfile();
        $this->analysisRun($model->id, $status, date('Y-m-d H:i:s'));

        try {
            (new SupplierModelRepository())->delete($model->id);
            self::fail('The model of a '.$status->value.' analysis must not be deleted');
        } catch (ModelInUse) {
        }

        self::assertNotNull((new SupplierModelRepository())->find($model->id));
    }

    /**
     * @return iterable<string, array{AnalysisStatus}>
     */
    public static function livingAnalysisStatuses(): iterable
    {
        yield 'queued' => [AnalysisStatus::Queued];
        yield 'running' => [AnalysisStatus::Running];
    }

    public function testAnAnalysisThatSaysItRunsButHasNotBeatenForTooLongOrIsEndedDoesNotHoldTheModel(): void
    {
        [$stale] = $this->modelWithProfile();
        [$done] = $this->modelWithProfile();
        $this->analysisRun($stale->id, AnalysisStatus::Running, date('Y-m-d H:i:s', time() - AnalysisRunRepository::STALE_AFTER_SECONDS - 60));
        $this->analysisRun($done->id, AnalysisStatus::Done, date('Y-m-d H:i:s'));

        (new SupplierModelRepository())->delete($stale->id);
        (new SupplierModelRepository())->delete($done->id);

        self::assertNull((new SupplierModelRepository())->find($stale->id));
        self::assertNull((new SupplierModelRepository())->find($done->id));
    }

    public function testTheAnalysisOfADepositOfAnotherModelDoesNotHoldThisOne(): void
    {
        [$model] = $this->modelWithProfile();
        [$other] = $this->modelWithProfile();
        $this->analysisRun($other->id, AnalysisStatus::Queued, null);

        (new SupplierModelRepository())->delete($model->id);

        self::assertNull((new SupplierModelRepository())->find($model->id));
        self::assertNotNull((new SupplierModelRepository())->find($other->id));
    }

    #[DataProvider('livingJobStatuses')]
    public function testAModelWithADepositWhoseImportWaitsOrRunsIsRefused(JobStatus $status): void
    {
        [$model, $profileId] = $this->modelWithProfile();
        $this->depositWithImport($model->id, $profileId, $status);

        try {
            (new SupplierModelRepository())->delete($model->id);
            self::fail('The model of a deposit whose import is '.$status->value.' must not be deleted');
        } catch (ModelInUse) {
        }

        self::assertNotNull((new SupplierModelRepository())->find($model->id));
    }

    /**
     * @return iterable<string, array{JobStatus}>
     */
    public static function livingJobStatuses(): iterable
    {
        yield 'queued' => [JobStatus::Queued];
        yield 'running' => [JobStatus::Running];
    }

    public function testADepositWhoseImportIsDoneOrFailedDoesNotHoldTheModel(): void
    {
        [$done, $doneProfile] = $this->modelWithProfile();
        [$failed, $failedProfile] = $this->modelWithProfile();
        $this->depositWithImport($done->id, $doneProfile, JobStatus::Done);
        $this->depositWithImport($failed->id, $failedProfile, JobStatus::Failed);

        (new SupplierModelRepository())->delete($done->id);
        (new SupplierModelRepository())->delete($failed->id);

        self::assertNull((new SupplierModelRepository())->find($done->id));
        self::assertNull((new SupplierModelRepository())->find($failed->id));
    }

    #[DataProvider('livingAnalysisStatuses')]
    public function testAModelWhoseFeatureReferenceIsBeingPreparedIsRefused(AnalysisStatus $status): void
    {
        [$model] = $this->modelWithProfile();
        $this->featureRun($model->id, $status->value, date('Y-m-d H:i:s'));

        try {
            (new SupplierModelRepository())->delete($model->id);
            self::fail('The model of a '.$status->value.' feature preparation must not be deleted');
        } catch (ModelInUse) {
        }

        self::assertNotNull((new SupplierModelRepository())->find($model->id));
    }

    public function testAFeaturePreparationThatHasNotBeatenForTooLongDoesNotHoldTheModel(): void
    {
        [$model] = $this->modelWithProfile();
        $this->featureRun($model->id, 'running', date('Y-m-d H:i:s', time() - FeatureRunRepository::STALE_AFTER_SECONDS - 60));

        (new SupplierModelRepository())->delete($model->id);

        self::assertNull((new SupplierModelRepository())->find($model->id));
    }

    private function featureRun(int $modelId, string $status, ?string $heartbeat): void
    {
        $deposit = (new DepositRepository())->create($modelId, null, [], null);
        $run = (new FeatureRunRepository())->create($modelId, $deposit->id, [], null);
        FeatureRunQuery::create()->filterById($run->getId())->update(['Status' => $status, 'HeartbeatAt' => $heartbeat]);
        FeatureRunTableMap::clearInstancePool();
    }

    private function analysisRun(int $modelId, AnalysisStatus $status, ?string $heartbeat): void
    {
        $deposit = (new DepositRepository())->create($modelId, null, [], null);
        $run = (new AnalysisRunRepository())->create($deposit->id, 'en_US', null);
        AnalysisRunQuery::create()->filterById($run->getId())->update(['Status' => $status->value, 'HeartbeatAt' => $heartbeat]);
        AnalysisRunTableMap::clearInstancePool();
    }

    private function depositWithImport(int $modelId, int $profileId, JobStatus $status): void
    {
        $job = (new ImportJobRepository())->create($profileId, '/tmp/none.csv', 'none.csv', ImportMode::UpdateOnly, false, null);
        CsvImporterJobQuery::create()->filterById($job->getId())->update(['Status' => $status->value]);
        $deposit = (new DepositRepository())->create($modelId, null, [], null);
        (new DepositRepository())->recordImport($deposit->id, $job->getId());
    }

    /**
     * @return array{0: SupplierModelDefinition, 1: int}
     */
    private function modelWithProfile(): array
    {
        $profile = (new ProfileRepository())->save(new ImportProfile(null, 'Catalog assistant: delete '.uniqid(), ';', 'UTF-8', null, ImportMapping::fromJson(json_encode([
            'version' => 2,
            'sheet' => null,
            'columns' => ['REF' => ['field' => 'reference']],
            'rules' => [],
            'grouping' => null,
            'defaultCombination' => null,
        ], \JSON_THROW_ON_ERROR))));
        $data = array_replace(SupplierModelDefinitionTest::example(), ['name' => 'Delete '.uniqid()]);
        $model = (new SupplierModelRepository())->save(SupplierModelDefinition::fromArray($data)->withProfileId($profile->id));

        return [$model, $profile->id];
    }
}
