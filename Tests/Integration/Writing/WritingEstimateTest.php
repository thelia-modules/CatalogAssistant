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

use CatalogAssistant\Supplier\WritingMode;
use CatalogAssistant\Writing\SheetAuthor;
use CatalogAssistant\Writing\WritingCostRepository;
use Thelia\Model\AiConnection;
use Thelia\Model\AiModel;
use Thelia\Model\AiTierAssignment;
use Thelia\Model\AiUsageSetting;
use Thelia\Test\IntegrationTestCase;

final class WritingEstimateTest extends IntegrationTestCase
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

    private function waitingSheets(int $count): void
    {
        for ($number = 1; $number <= $count; ++$number) {
            $this->importRow('S'.$number, ['Désignation' => 'Source '.$number, 'Taille' => 'M']);
        }
    }

    public function testTheMeanIsMeasuredOnTheLastCallsOfTheModelAndMultipliedBySheetsAndLanguages(): void
    {
        $model = $this->supplierModel();
        $this->waitingSheets(10);
        $costs = new WritingCostRepository();
        $costs->record($model->id, WritingCostRepository::WRITING, 2, '0.004000');
        $costs->record($model->id, WritingCostRepository::WRITING, 2, '0.006000');

        $estimate = $this->launcher(new RecordingBus())->estimate($model->id, ['de_DE']);

        self::assertSame('0.00250000', $costs->averagePerUnit($model->id));
        self::assertSame(10, $estimate->sheets);
        self::assertSame(2, $estimate->languages);
        self::assertSame('0.050000', $estimate->cost);
        self::assertSame(4, $estimate->calls, 'two calls of five sheets to write, two to translate, one per batch of the writing');
    }

    public function testEachLanguageIsTranslatedBatchByBatchOfTheWriting(): void
    {
        $model = $this->supplierModel();
        $this->waitingSheets(8);

        $estimate = $this->launcher(new RecordingBus())->estimate($model->id, ['de_DE']);

        // the 8 sheets are written in a batch of 5 then a batch of 3, and each batch is translated on its own
        self::assertSame(4, $estimate->calls, 'two calls to write and two to translate, one per batch of the writing');
    }

    public function testTheCostOfAKindOfCallThatWasMadeIsMeasuredOnItsOwn(): void
    {
        $model = $this->supplierModel();
        $this->waitingSheets(10);
        $costs = new WritingCostRepository();
        $costs->record($model->id, WritingCostRepository::WRITING, 2, '0.005000');
        $costs->record($model->id, WritingCostRepository::TRANSLATION, 4, '0.000400');

        self::assertSame('0.026000', $this->launcher(new RecordingBus())->estimate($model->id, ['de_DE'])->cost);
    }

    public function testATranslationOfSheetsAlreadyWrittenIsEstimatedAsTranslationOnly(): void
    {
        $model = $this->supplierModel();
        $sheets = new \CatalogAssistant\Writing\WritingSheetRepository();
        $costs = new WritingCostRepository();
        $costs->record($model->id, WritingCostRepository::WRITING, 2, '0.004000');
        $costs->record($model->id, WritingCostRepository::TRANSLATION, 2, '0.002000');

        for ($number = 1; $number <= 10; ++$number) {
            $id = $this->importRow('S'.$number, ['Désignation' => 'Source '.$number, 'Taille' => 'M']);
            $sheets->markWritten($id, $sheets->find($id)->getSourceFingerprint());
        }

        $estimate = $this->launcher(new RecordingBus())->estimate($model->id, ['de_DE']);

        self::assertSame(10, $estimate->sheets);
        self::assertSame('0.010000', $estimate->cost, 'ten translations at 0.001, no writing');
        self::assertSame(2, $estimate->calls, 'two calls of five sheets to translate, none to write');

        $this->importRow('N1', ['Désignation' => 'Source N1', 'Taille' => 'M']);
        $this->importRow('N2', ['Désignation' => 'Source N2', 'Taille' => 'M']);
        $mixed = $this->launcher(new RecordingBus())->estimate($model->id, ['de_DE']);

        self::assertSame(12, $mixed->sheets);
        self::assertSame('0.016000', $mixed->cost, 'two sheets written at 0.002 and translated, ten sheets translated, at 0.001');
        self::assertSame(4, $mixed->calls, 'one call to write the two new sheets, three to translate the twelve sheets');
    }

    public function testAKindThatWasNeverCalledTakesTheMeanOfAllTheCalls(): void
    {
        $model = $this->supplierModel();
        $this->waitingSheets(10);
        $costs = new WritingCostRepository();
        $costs->record($model->id, WritingCostRepository::TRANSLATION, 4, '0.000400');
        $launcher = $this->launcher(new RecordingBus());

        self::assertSame('0.001000', $launcher->estimate($model->id)->cost, 'the writing of 10 sheets at the mean of the only calls made');

        $other = $this->supplierModel();
        $this->waitingSheets(0);
        $costs->record($other->id, WritingCostRepository::WRITING, 5, '0.005000');

        self::assertSame('0.000000', $launcher->estimate($other->id, ['de_DE'])->cost, 'no sheet waits for this model');
    }

    public function testTheMeanIsRoundedToTheEighthDecimal(): void
    {
        $model = $this->supplierModel();
        $costs = new WritingCostRepository();
        $costs->record($model->id, WritingCostRepository::WRITING, 3, '0.002000');

        self::assertSame('0.00066667', $costs->averagePerUnit($model->id));
    }

    public function testWithoutAnyHistoryTheCostIsUnknownAndTheCountsAreStillGiven(): void
    {
        $model = $this->supplierModel();
        $this->waitingSheets(3);

        $estimate = $this->launcher(new RecordingBus())->estimate($model->id, ['de_DE']);

        self::assertNull($estimate->cost);
        self::assertSame([3, 2, 2], [$estimate->sheets, $estimate->languages, $estimate->calls]);
    }

    private function aiModel(string $name, string $inputPrice, string $outputPrice, AiConnection $connection): AiModel
    {
        $model = (new AiModel())->setProvider('openai_compatible')->setName($name)->setInputPrice($inputPrice)->setOutputPrice($outputPrice)->setCurrency('USD')->setSupportsStructuredOutput(true)->setActive(true);
        $model->save();

        return $model;
    }

    /**
     * The standard range answers at 3 and 15 per million tokens, the fast one at 0.25 and 1.25.
     */
    private function assignRanges(): AiConnection
    {
        $connection = (new AiConnection())->setCode('estimate-'.uniqid())->setTitle('Estimate')->setProvider('openai_compatible')->setJurisdiction('eu')->setActive(true);
        $connection->save();

        foreach ([['standard', '3', '15'], ['fast', '0.25', '1.25']] as [$tier, $input, $output]) {
            (new AiTierAssignment())->setTier($tier)->setConnectionId($connection->getId())->setModelId($this->aiModel('estimate-'.$tier.'-'.uniqid(), $input, $output, $connection)->getId())->save();
        }

        return $connection;
    }

    public function testWithoutHistoryTheCostIsEstimatedFromTheSizeOfTheDataAndThePriceOfTheModelWithoutAnyCall(): void
    {
        $model = $this->supplierModel();
        $this->waitingSheets(10);
        $this->assignRanges();

        $estimate = $this->launcher(new RecordingBus())->estimate($model->id);

        // 10 sheets of 31 characters (the last one 32) are 78 tokens of data and two calls of 500 tokens of envelope:
        // 1078 tokens in at 3 and 10 x 400 tokens out at 15, per million tokens
        self::assertSame('0.063234', $estimate->cost);
        self::assertTrue($estimate->estimated);

        $withGerman = $this->launcher(new RecordingBus())->estimate($model->id, ['de_DE']);

        // the translation reads the 4000 tokens written and two envelopes, and writes 4000 tokens, at 0.25 and 1.25
        self::assertSame('0.069484', $withGerman->cost);
        self::assertTrue($withGerman->estimated);
    }

    public function testTheEstimateCountsTheVocabularyTheTranslationReads(): void
    {
        $model = $this->supplierModel();
        $this->waitingSheets(10);
        $this->assignRanges();
        $launcher = $this->launcher(new RecordingBus());
        $without = $launcher->estimate($model->id, ['de_DE'])->cost;

        foreach (\CatalogAssistant\Model\WritingSheetQuery::create()->find() as $sheet) {
            (new \Thelia\Model\ProductI18n())->setId($sheet->getProductId())->setLocale('de_DE')->setTitle(str_repeat('a', 200))->setChapo(str_repeat('b', 1000))->save();
        }

        // each sheet holds a title of 200 characters and a short description of 1000, read at most 600 characters
        // long: 800 characters a sheet, 2000 tokens for ten, at 0.25 per million tokens
        self::assertSame('0.069484', $without);
        self::assertSame('0.069984', $launcher->estimate($model->id, ['de_DE'])->cost);
    }

    public function testTheMeasureOfThePastCallsWinsOverTheEstimateAndIsNotMarkedAsOne(): void
    {
        $model = $this->supplierModel();
        $this->waitingSheets(10);
        $this->assignRanges();
        (new WritingCostRepository())->record($model->id, WritingCostRepository::WRITING, 2, '0.004000');

        $estimate = $this->launcher(new RecordingBus())->estimate($model->id);

        self::assertSame('0.020000', $estimate->cost);
        self::assertFalse($estimate->estimated);
    }

    public function testTheModelPinnedToTheUsageIsTheOneThatIsPriced(): void
    {
        $model = $this->supplierModel();
        $this->waitingSheets(10);
        $connection = $this->assignRanges();
        $pinned = $this->aiModel('estimate-pinned-'.uniqid(), '6', '30', $connection);
        (new AiUsageSetting())->setUsageId(SheetAuthor::USAGE)->setEnabled(true)->setCurrency('USD')->setPinnedModelId($pinned->getId())->save();

        self::assertSame('0.126468', $this->launcher(new RecordingBus())->estimate($model->id)->cost, 'twice the standard price');
    }

    public function testWithoutAnyModelForTheUsageTheCostStaysUnknownAndIsNotMarkedAsEstimated(): void
    {
        $model = $this->supplierModel();
        $this->waitingSheets(3);

        $estimate = $this->launcher(new RecordingBus())->estimate($model->id);

        self::assertNull($estimate->cost);
        self::assertFalse($estimate->estimated);
    }

    public function testTheTranslateModeIsEstimatedAtThePriceOfTheTranslationUsage(): void
    {
        $model = $this->supplierModel(WritingMode::Translate);
        $this->waitingSheets(10);
        $this->assignRanges();

        $estimate = $this->launcher(new RecordingBus())->estimate($model->id);

        // 78 tokens of data and two envelopes in, 4000 tokens out, at the price of the fast range
        self::assertSame('0.005270', $estimate->cost);
        self::assertTrue($estimate->estimated);
        self::assertSame(2, $estimate->calls);
    }

    public function testOnlyTheLastTenCallsOfTheModelCount(): void
    {
        $model = $this->supplierModel();
        $other = (new \CatalogAssistant\Supplier\SupplierModelRepository())->save(\CatalogAssistant\Supplier\SupplierModelDefinition::fromArray(array_replace(\CatalogAssistant\Tests\Unit\Supplier\SupplierModelDefinitionTest::example(), ['name' => 'Other '.uniqid()])));
        $costs = new WritingCostRepository();
        $costs->record($model->id, WritingCostRepository::WRITING, 1, '9.000000');

        for ($call = 0; $call < 10; ++$call) {
            $costs->record($model->id, WritingCostRepository::WRITING, 1, '0.001000');
        }

        $costs->record($other->id, WritingCostRepository::WRITING, 1, '5.000000');

        self::assertSame('0.00100000', $costs->averagePerUnit($model->id));
    }

    public function testAModelThatCallsNoAiForTheDefaultLanguageCostsNothingWithoutAnotherLanguage(): void
    {
        $model = $this->supplierModel(WritingMode::Verbatim);
        $this->waitingSheets(4);
        $launcher = $this->launcher(new RecordingBus());

        $estimate = $launcher->estimate($model->id);
        self::assertSame(['0.000000', 0, 1], [$estimate->cost, $estimate->calls, $estimate->languages]);

        self::assertNull($launcher->estimate($model->id, ['de_DE'])->cost, 'the translation has no history to measure on');
    }

    public function testNothingWaitingCostsNothing(): void
    {
        $model = $this->supplierModel();

        self::assertSame(['0.000000', 0], [$this->launcher(new RecordingBus())->estimate($model->id)->cost, $this->launcher(new RecordingBus())->estimate($model->id)->calls]);
    }
}
