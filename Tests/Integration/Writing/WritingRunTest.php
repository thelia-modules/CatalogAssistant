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

use CatalogAssistant\Ai\AiCallFailed;
use CatalogAssistant\Ai\MonthlyCeiling;
use CatalogAssistant\CatalogAssistant;
use CatalogAssistant\Fingerprint\FingerprintRepository;
use CatalogAssistant\Listener\ManualEditGuard;
use CatalogAssistant\Model\FingerprintQuery;
use CatalogAssistant\Model\WritingCostQuery;
use CatalogAssistant\Model\WritingItemQuery;
use CatalogAssistant\Model\WritingRunQuery;
use CatalogAssistant\Sheet\SheetStateRepository;
use CatalogAssistant\Sheet\SheetStatus;
use CatalogAssistant\Supplier\WritingMode;
use CatalogAssistant\Tests\Ai\ScriptedGateway;
use CatalogAssistant\Tests\Ai\SpendingGateway;
use CatalogAssistant\Writing\ProductTextWriter;
use CatalogAssistant\Writing\RunWriting;
use CatalogAssistant\Writing\SheetAuthor;
use CatalogAssistant\Writing\SheetTranslator;
use CatalogAssistant\Writing\WritingCostRepository;
use CatalogAssistant\Writing\WritingRefused;
use CatalogAssistant\Writing\WritingRunner;
use CatalogAssistant\Writing\WritingRunRepository;
use CatalogAssistant\Writing\WritingSheetRepository;
use CatalogAssistant\Writing\WritingStatus;
use CsvImporter\Event\RowWrittenEvent;
use CsvImporter\Import\HtmlCleaner;
use Thelia\Domain\Ai\AiGatewayInterface;
use Thelia\Domain\Ai\AiMessageRole;
use Thelia\Domain\Ai\AiRequest;
use Thelia\Domain\Ai\AiResponse;
use Thelia\Domain\Ai\Exception\AiBudgetExceededException;
use Thelia\Domain\Ai\Exception\AiProviderUnavailableException;
use Thelia\Domain\Ai\Exception\InactiveAiUsageException;
use Thelia\Model\Map\ProductI18nTableMap;
use Thelia\Model\ProductI18n;
use Thelia\Model\ProductI18nQuery;
use Thelia\Model\ProductQuery;
use Thelia\Test\IntegrationTestCase;

final class WritingRunTest extends IntegrationTestCase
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

    /**
     * @return array<string, int> product ids by reference
     */
    private function importFiveSheets(): array
    {
        $ids = [];

        foreach (['A', 'B', 'C', 'D', 'E'] as $reference) {
            $ids[$reference] = $this->importRow($reference, ['Désignation' => 'Source '.$reference, 'Description' => '<p>Source description '.$reference.'</p>', 'Taille' => 'M']);
        }

        return $ids;
    }

    private function importATitle(int $productId, string $locale, string $title): void
    {
        (new ProductI18n())->setId($productId)->setLocale($locale)->setTitle($title)->save();
        $this->dispatcher()->dispatch(new RowWrittenEvent(1, (int) $this->profileId, 2, $productId, $productId + 1000, false, ['REF' => 'A', 'Désignation' => 'Source A', 'Taille' => 'M'], [
            ['field' => 'title', 'name' => null, 'locale' => $locale, 'value' => $title],
        ]));
    }

    /**
     * @return list<string>
     */
    private function referencesOf(AiRequest $request): array
    {
        return array_map(static fn ($content): string => (string) $content->reference, $request->untrustedContents);
    }

    /**
     * @param list<AiRequest> $requests
     *
     * @return list<string>
     */
    private function usagesOf(array $requests): array
    {
        return array_map(static fn (AiRequest $request): string => $request->usageId, $requests);
    }

    public function testASheetWithdrawnAfterTheLaunchIsNotWritten(): void
    {
        $model = $this->supplierModel();
        $ids = $this->importFiveSheets();
        $launcher = $this->launcher(new RecordingBus());
        $runId = $launcher->launch($model->id)->progress->runId;
        (new SheetStateRepository())->set($ids['B'], SheetStatus::Withdrawn, null, $model->id);
        $gateway = new ScriptedGateway([$this->answer([$ids['A']]), $this->answer([$ids['C'], $ids['D']]), $this->answer([$ids['E']])]);

        $this->runner($gateway)->run($runId);

        self::assertSame('Source B', $this->titleOf($ids['B']));
        self::assertSame(['sheet '.$ids['A'], 'sheet '.$ids['C'], 'sheet '.$ids['D'], 'sheet '.$ids['E']], array_merge(...array_map($this->referencesOf(...), $gateway->requests)));
        self::assertSame(0, $launcher->progress($runId)->pending);
    }

    public function testAHaltAtTheCapPausesTheRunAndTheResumeWritesOnlyTheSheetsThatWait(): void
    {
        $model = $this->supplierModel();
        $ids = $this->importFiveSheets();
        $launcher = $this->launcher($bus = new RecordingBus());

        $launch = $launcher->launch($model->id);
        $runId = $launch->progress->runId;

        self::assertTrue($launch->started);
        self::assertSame(5, $launch->progress->total);
        self::assertEquals([new RunWriting($runId)], $bus->messages);

        $gateway = new ScriptedGateway([
            $this->answer([$ids['A'], $ids['B']]),
            new AiBudgetExceededException(SheetAuthor::USAGE),
            $this->answer([$ids['C'], $ids['D']]),
            $this->answer([$ids['E']]),
        ]);
        $runner = $this->runner($gateway);

        $runner->run($runId);

        $paused = $launcher->progress($runId);
        self::assertSame(WritingStatus::Paused, $paused->status);
        self::assertSame(AiCallFailed::budgetExceeded()->getMessage(), $paused->message);
        self::assertSame([2, 3, 0], [$paused->written, $paused->pending, $paused->toReview]);
        self::assertCount(2, $gateway->requests);
        self::assertSame('Written title '.$ids['A'], $this->titleOf($ids['A']));
        self::assertSame('Written title '.$ids['B'], $this->titleOf($ids['B']));
        self::assertSame('Source C', $this->titleOf($ids['C']));
        self::assertSame('0.001000', $paused->cost);

        self::assertTrue($launcher->resume($runId));
        $runner->run($runId);

        $done = $launcher->progress($runId);
        self::assertSame(WritingStatus::Done, $done->status);
        self::assertSame([5, 0, 0], [$done->written, $done->pending, $done->toReview]);
        self::assertCount(4, $gateway->requests, 'two calls before the cap (the second refused), then (C, D) and (E)');
        self::assertSame(['sheet '.$ids['C'], 'sheet '.$ids['D']], $this->referencesOf($gateway->requests[2]));
        self::assertSame(['sheet '.$ids['E']], $this->referencesOf($gateway->requests[3]));
        self::assertSame('0.003000', $done->cost, 'three calls were answered');
        self::assertSame([SheetAuthor::USAGE], array_values(array_unique($this->usagesOf($gateway->requests))), 'no language ticked: no translation request');
        self::assertSame('Written title '.$ids['E'], $this->titleOf($ids['E']));
    }

    public function testASheetWrittenAfterAFailedWritingLosesTheReasonOfTheFailure(): void
    {
        $model = $this->supplierModel();
        $a = $this->importRow('A', ['Désignation' => 'Source A', 'Taille' => 'M']);
        $launcher = $this->launcher(new RecordingBus());
        $first = $launcher->launch($model->id)->progress->runId;
        $unusable = ScriptedGateway::structured(['sheets' => []]);
        $this->runner(new ScriptedGateway([$unusable, $unusable]))->run($first);
        $states = new SheetStateRepository();

        self::assertSame(SheetStatus::ToReview, $states->statusOf($a));
        self::assertArrayHasKey('writing', $states->reasonsOf($a));

        $second = $launcher->launch($model->id)->progress->runId;
        $this->runner(new ScriptedGateway([$this->answer([$a])]))->run($second);

        self::assertSame(SheetStatus::Imported, $states->statusOf($a));
        self::assertSame([], $states->reasonsOf($a));
    }

    public function testTheMonthlyCeilingOfTheModulePausesTheRunAndRaisingItLetsTheResumeFinish(): void
    {
        $model = $this->supplierModel();
        $ids = $this->importFiveSheets();
        $launcher = $this->launcher(new RecordingBus());
        $runId = $launcher->launch($model->id)->progress->runId;
        SpendingGateway::spend('1.9995');
        $script = new ScriptedGateway([
            $this->answer([$ids['A'], $ids['B']]),
            $this->answer([$ids['C'], $ids['D']]),
            $this->answer([$ids['E']]),
        ]);
        $runner = $this->runner(new SpendingGateway($script), ceiling: new MonthlyCeiling());

        $runner->run($runId);

        $paused = $launcher->progress($runId);
        self::assertSame(WritingStatus::Paused, $paused->status);
        self::assertSame(AiCallFailed::monthlyCeilingReached()->getMessage(), $paused->message);
        self::assertSame([2, 3, 0], [$paused->written, $paused->pending, $paused->toReview]);
        self::assertCount(1, $script->requests);
        self::assertSame('Written title '.$ids['A'], $this->titleOf($ids['A']));

        CatalogAssistant::setConfigValue('ai_monthly_ceiling', '5');
        self::assertTrue($launcher->resume($runId));
        $runner->run($runId);

        self::assertSame(WritingStatus::Done, $launcher->progress($runId)->status);
        self::assertCount(3, $script->requests);
        self::assertSame('Written title '.$ids['E'], $this->titleOf($ids['E']));
    }

    public function testATickedLanguageAddsTranslationRequestsAndTheSheetsAreReadableInIt(): void
    {
        $model = $this->supplierModel();
        $a = $this->importRow('A', ['Désignation' => 'Source A', 'Taille' => 'M']);
        $b = $this->importRow('B', ['Désignation' => 'Source B', 'Taille' => 'M']);
        $launcher = $this->launcher(new RecordingBus());
        $runId = $launcher->launch($model->id, ['de_DE'])->progress->runId;

        $gateway = new ScriptedGateway([$this->answer([$a, $b]), $this->translation([$a, $b])]);
        $this->runner($gateway)->run($runId);

        self::assertSame([SheetAuthor::USAGE, SheetTranslator::USAGE], $this->usagesOf($gateway->requests));
        self::assertSame('Titel '.$a, $this->titleOf($a, 'de_DE'));
        self::assertSame('Titel '.$b, $this->titleOf($b, 'de_DE'));
        self::assertSame('Meta Titel '.$a, ProductI18nQuery::create()->filterById($a)->filterByLocale('de_DE')->findOne()->getMetaTitle());
        self::assertSame('Written title '.$a, $this->titleOf($a), 'the default language stays as it was written');
        self::assertStringContainsString('title: Written title '.$a, $gateway->requests[1]->untrustedContents[0]->content, 'the translation starts from the text of the default language');
        self::assertSame('0.002000', $launcher->progress($runId)->cost);
    }

    public function testALanguageTickedAfterTheWritingTranslatesTheSheetsAlreadyWrittenWithoutWritingThemAgain(): void
    {
        $model = $this->supplierModel();
        $a = $this->importRow('A', ['Désignation' => 'Source A', 'Taille' => 'M']);
        $b = $this->importRow('B', ['Désignation' => 'Source B', 'Taille' => 'M']);
        $launcher = $this->launcher(new RecordingBus());
        $first = $launcher->launch($model->id)->progress->runId;
        $gateway = new ScriptedGateway([$this->answer([$a, $b])]);
        $this->runner($gateway)->run($first);

        self::assertSame([], (new WritingSheetRepository())->waitingFor($model->id), 'with no language ticked nothing waits');
        self::assertSame([$a, $b], (new WritingSheetRepository())->waitingFor($model->id, ['de_DE']), 'a ticked language the sheets do not hold waits');
        self::assertSame(2, $launcher->estimate($model->id, ['de_DE'])->sheets, 'the estimate counts them');

        $second = $launcher->launch($model->id, ['de_DE'])->progress->runId;
        $translations = new ScriptedGateway([$this->translation([$a, $b])]);
        $this->runner($translations)->run($second);

        self::assertSame([SheetTranslator::USAGE], $this->usagesOf($translations->requests), 'the default language is not written a second time');
        self::assertSame('Titel '.$a, $this->titleOf($a, 'de_DE'));
        self::assertSame('Written title '.$a, $this->titleOf($a), 'the text of the default language is untouched');
        self::assertSame([], (new WritingSheetRepository())->waitingFor($model->id, ['de_DE']), 'once translated nothing waits');
    }

    public function testASheetWhoseTitleCameFromTheFileInTheLanguageStillWaitsForTheTextsAndItsTitleIsTranslatedFromTheWrittenOne(): void
    {
        $model = $this->supplierModel();
        $a = $this->importRow('A', ['Désignation' => 'Source A', 'Taille' => 'M']);
        $this->importATitle($a, 'de_DE', 'Titel aus der Datei');
        $launcher = $this->launcher(new RecordingBus());
        $first = $launcher->launch($model->id)->progress->runId;
        $this->runner(new ScriptedGateway([$this->answer([$a])]))->run($first);
        $sheets = new WritingSheetRepository();

        self::assertSame('Titel aus der Datei', $this->titleOf($a, 'de_DE'), 'the title of the file is there');
        self::assertSame([$a], $sheets->waitingFor($model->id, ['de_DE']), 'the written sheet lacks the other texts in the language');
        self::assertSame(1, $launcher->estimate($model->id, ['de_DE'])->sheets, 'the estimate counts that translation');
        self::assertSame(1, $launcher->estimate($model->id, ['de_DE'])->calls);

        $second = $launcher->launch($model->id, ['de_DE'])->progress->runId;
        $gateway = new ScriptedGateway([$this->translation([$a])]);
        $this->runner($gateway)->run($second);

        $german = ProductI18nQuery::create()->filterById($a)->filterByLocale('de_DE')->findOne();
        self::assertSame('Titel '.$a, $german->getTitle(), 'the title of the file is replaced by the translation of the title the module wrote');
        self::assertSame('Kurzbeschreibung '.$a, $german->getChapo());
        self::assertSame('<p>Beschreibung '.$a.'</p>', $german->getDescription());
        self::assertSame('Meta Titel '.$a, $german->getMetaTitle());
        self::assertSame([], $sheets->waitingFor($model->id, ['de_DE']), 'once translated nothing waits');
        self::assertSame([], $sheets->missingTexts($a, 'de_DE'));
    }

    public function testATitleOfTheFileIsReplacedByATranslationOfASheetTheRunWritesAndTranslatesTogether(): void
    {
        $model = $this->supplierModel();
        $a = $this->importRow('A', ['Désignation' => 'Source A', 'Taille' => 'M']);
        $this->importATitle($a, 'de_DE', 'Titel aus der Datei');
        $launcher = $this->launcher(new RecordingBus());
        $runId = $launcher->launch($model->id, ['de_DE'])->progress->runId;

        $this->runner(new ScriptedGateway([$this->answer([$a]), $this->translation([$a])]))->run($runId);

        self::assertSame('Titel '.$a, $this->titleOf($a, 'de_DE'), 'the two titles say the same');
        self::assertSame('Written title '.$a, $this->titleOf($a), 'the title of the default language is written as before');
        self::assertSame('Meta Titel '.$a, ProductI18nQuery::create()->filterById($a)->filterByLocale('de_DE')->findOne()->getMetaTitle());
    }

    public function testATitleTypedByHandInTheLanguageIsNeverReplacedByTheTranslation(): void
    {
        $model = $this->supplierModel();
        $a = $this->importRow('A', ['Désignation' => 'Source A', 'Taille' => 'M']);
        $this->importATitle($a, 'de_DE', 'Titel aus der Datei');
        ProductI18nQuery::create()->filterById($a)->filterByLocale('de_DE')->update(['Title' => 'Titel von Hand']);
        ProductI18nTableMap::clearInstancePool();
        $launcher = $this->launcher(new RecordingBus());
        $runId = $launcher->launch($model->id, ['de_DE'])->progress->runId;

        $this->runner(new ScriptedGateway([$this->answer([$a]), $this->translation([$a])]))->run($runId);

        $german = ProductI18nQuery::create()->filterById($a)->filterByLocale('de_DE')->findOne();
        self::assertSame('Titel von Hand', $german->getTitle());
        self::assertSame('Kurzbeschreibung '.$a, $german->getChapo(), 'the other texts are written');
        self::assertSame(SheetStatus::Imported, (new SheetStateRepository())->statusOf($a), 'a text left alone is not a reason to review the sheet');
        self::assertSame([], (new SheetStateRepository())->reasonsOf($a));
    }

    public function testATitleOfTheFileStaysWhenTheModuleDidNotRewriteTheTitleOfTheDefaultLanguage(): void
    {
        $model = $this->supplierModel(WritingMode::Verbatim);
        $a = $this->importRow('A', ['Désignation' => 'Source A', 'Description' => '<p>Source description</p>', 'Taille' => 'M']);
        $this->importATitle($a, 'de_DE', 'Titel aus der Datei');
        $launcher = $this->launcher(new RecordingBus());
        $runId = $launcher->launch($model->id, ['de_DE'])->progress->runId;

        $this->runner(new ScriptedGateway([$this->translation([$a])]))->run($runId);

        self::assertSame('Source A', $this->titleOf($a), 'the title of the default language is the one of the file');
        self::assertSame('Titel aus der Datei', $this->titleOf($a, 'de_DE'));
        self::assertSame('<p>Beschreibung '.$a.'</p>', ProductI18nQuery::create()->filterById($a)->filterByLocale('de_DE')->findOne()->getDescription(), 'the translation still writes the texts the language lacks');
    }

    public function testATitleOfTheFileStaysWhenTheDefaultTitleWasEditedByHandBeforeTheWriting(): void
    {
        $model = $this->supplierModel();
        $a = $this->importRow('A', ['Désignation' => 'Source A', 'Taille' => 'M']);
        $this->importATitle($a, 'de_DE', 'Titel aus der Datei');
        ProductI18nQuery::create()->filterById($a)->filterByLocale('fr_FR')->update(['Title' => 'Titre de la main']);
        ProductI18nTableMap::clearInstancePool();
        $launcher = $this->launcher(new RecordingBus());
        $runId = $launcher->launch($model->id, ['de_DE'])->progress->runId;

        $this->runner(new ScriptedGateway([$this->answer([$a]), $this->translation([$a])]))->run($runId);

        self::assertSame('Titre de la main', $this->titleOf($a), 'the title of the default language was not written by the module');
        self::assertSame('Titel aus der Datei', $this->titleOf($a, 'de_DE'));
    }

    public function testALanguageWhoseTitleTheWriterRefusedDoesNotMakeTheSheetWaitAgain(): void
    {
        $model = $this->supplierModel();
        $a = $this->importRow('A', ['Désignation' => 'Source A', 'Taille' => 'M']);
        $b = $this->importRow('B', ['Désignation' => 'Source B', 'Taille' => 'M']);
        $launcher = $this->launcher(new RecordingBus());
        $first = $launcher->launch($model->id, ['de_DE'])->progress->runId;
        $this->runner(new ScriptedGateway([$this->answer([$a, $b]), $this->translation([$a, $b])]))->run($first);

        ProductI18nQuery::create()->filterById($a)->filterByLocale('de_DE')->update(['Title' => '']);
        ProductI18nTableMap::clearInstancePool();
        $sheets = new WritingSheetRepository();

        self::assertSame([$a], $sheets->waitingFor($model->id, ['de_DE']), 'the title emptied by hand is missing');

        $second = $launcher->launch($model->id, ['de_DE'])->progress->runId;
        $gateway = new ScriptedGateway([$this->translation([$a])]);
        $this->runner($gateway)->run($second);

        self::assertCount(1, $gateway->requests, 'the translation was asked for once');
        self::assertSame('', (string) $this->titleOf($a, 'de_DE'), 'the title emptied by hand is not written back');
        self::assertSame([], $sheets->waitingFor($model->id, ['de_DE']), 'the sheet is not offered again for a title the writer refuses');
        self::assertSame(0, $launcher->estimate($model->id, ['de_DE'])->sheets, 'nor counted by the estimate');
    }

    public function testATextTheTranslationLeftEmptyIsNotAskedForAgainUntilTheDefaultTextChanges(): void
    {
        $model = $this->supplierModel(WritingMode::Verbatim);
        $a = $this->importRow('A', ['Désignation' => '', 'Description' => '<p>Source description</p>', 'Taille' => 'M']);
        $launcher = $this->launcher(new RecordingBus());
        $runId = $launcher->launch($model->id, ['de_DE'])->progress->runId;

        $gateway = new ScriptedGateway([$this->translation([$a])]);
        $this->runner($gateway)->run($runId);

        $sheets = new WritingSheetRepository();
        self::assertCount(1, $gateway->requests);
        self::assertSame('', (string) $this->titleOf($a), 'the default language has no title to translate');
        self::assertSame('<p>Beschreibung '.$a.'</p>', ProductI18nQuery::create()->filterById($a)->filterByLocale('de_DE')->findOne()->getDescription());
        self::assertSame(['title'], $sheets->emptyTexts($a, 'de_DE'), 'the language still has no title: the translation had none to give');
        self::assertSame([], $sheets->missingTexts($a, 'de_DE'), 'it is not asked for again');
        self::assertSame([], $sheets->waitingFor($model->id, ['de_DE']), 'the sheet does not wait');
        self::assertSame(0, $launcher->estimate($model->id, ['de_DE'])->sheets, 'nor is it counted by the estimate');
        self::assertSame(SheetStatus::Imported, (new SheetStateRepository())->statusOf($a), 'an empty text is not a reason to review the sheet');

        ProductI18nQuery::create()->filterById($a)->filterByLocale('fr_FR')->update(['Title' => 'Titre corrigé à la main']);
        ProductI18nTableMap::clearInstancePool();

        self::assertSame([$a], $sheets->waitingFor($model->id, ['de_DE']), 'the text it was translated from changed: the sheet waits again');
        self::assertSame(1, $launcher->estimate($model->id, ['de_DE'])->sheets);
        self::assertSame(['title'], $sheets->missingTexts($a, 'de_DE'));
    }

    public function testAShortDescriptionLeftEmptyIsNotAskedForAgainUntilTheDefaultOneChanges(): void
    {
        $model = $this->supplierModel();
        $a = $this->importRow('A', ['Désignation' => 'Source A', 'Taille' => 'M']);
        $launcher = $this->launcher(new RecordingBus());
        $this->runner(new ScriptedGateway([$this->answer([$a]), $this->translation([$a])]))->run($launcher->launch($model->id, ['de_DE'])->progress->runId);

        $this->emptyByHand($a, 'chapo', 'Chapo');
        $sheets = new WritingSheetRepository();
        self::assertSame(['chapo'], $sheets->missingTexts($a, 'de_DE'), 'the language lacks the short description');

        WritingItemQuery::create()->update(['Kept' => json_encode(['de_DE' => ['chapo' => WritingSheetRepository::leftEmptyReason('Written short description '.$a)]], \JSON_THROW_ON_ERROR)]);

        self::assertSame([], $sheets->missingTexts($a, 'de_DE'), 'the translation left it empty: it is not asked for again');
        self::assertSame([], $sheets->waitingFor($model->id, ['de_DE']));
        self::assertSame(0, $launcher->estimate($model->id, ['de_DE'])->sheets);

        ProductI18nQuery::create()->filterById($a)->filterByLocale('fr_FR')->update(['Chapo' => 'Chapô corrigé à la main']);
        ProductI18nTableMap::clearInstancePool();

        self::assertSame(['chapo'], $sheets->missingTexts($a, 'de_DE'), 'the short description it was translated from changed');
        self::assertSame([$a], $sheets->waitingFor($model->id, ['de_DE']));
        self::assertSame(1, $launcher->estimate($model->id, ['de_DE'])->sheets);
    }

    public function testATranslationThatGivesAnEmptyShortDescriptionIsRefusedNotRemembered(): void
    {
        $model = $this->supplierModel();
        $a = $this->importRow('A', ['Désignation' => 'Source A', 'Taille' => 'M']);
        $launcher = $this->launcher(new RecordingBus());
        $runId = $launcher->launch($model->id, ['de_DE'])->progress->runId;
        $withoutShortDescription = ScriptedGateway::structured(['sheets' => [[
            'id' => $a,
            'title' => 'Titel '.$a,
            'chapo' => '',
            'description' => '<p>Beschreibung '.$a.'</p>',
            'meta_title' => 'Meta Titel '.$a,
            'meta_description' => 'Meta Beschreibung '.$a,
        ]]]);

        $this->runner(new ScriptedGateway([$this->answer([$a]), $withoutShortDescription, $withoutShortDescription]))->run($runId);

        self::assertSame(['writing' => AiCallFailed::invalidOutput()->getMessage()], (new SheetStateRepository())->reasonsOf($a), 'the sheet goes to review');
        self::assertNull($this->titleOf($a, 'de_DE'), 'nothing of the translation is written');
        self::assertSame([$a], (new WritingSheetRepository())->waitingFor($model->id, ['de_DE']), 'the sheet is still offered');
    }

    public function testASearchEngineTextKeptForWantOfATitleIsAskedAgainOnceTheLanguageHasATitle(): void
    {
        $model = $this->supplierModel();
        $a = $this->importRow('A', ['Désignation' => 'Source A', 'Taille' => 'M']);
        $launcher = $this->launcher(new RecordingBus());
        $this->runner(new ScriptedGateway([$this->answer([$a]), $this->translation([$a])]))->run($launcher->launch($model->id, ['de_DE'])->progress->runId);

        ProductI18nQuery::create()->filterById($a)->filterByLocale('de_DE')->update(['Title' => '']);
        ProductI18nTableMap::clearInstancePool();
        $this->runner(new ScriptedGateway([$this->translation([$a])]))->run($launcher->launch($model->id, ['de_DE'])->progress->runId);

        $sheets = new WritingSheetRepository();
        $kept = $this->keptOfTheLastRun($a);
        self::assertSame(ProductTextWriter::NO_TITLE, $kept['de_DE']['meta_title'] ?? null, 'the search engine text waits for a title');
        self::assertSame([], $sheets->waitingFor($model->id, ['de_DE']));

        ProductI18nQuery::create()->filterById($a)->filterByLocale('de_DE')->update(['Title' => 'Titel von Hand', 'MetaTitle' => '']);
        ProductI18nTableMap::clearInstancePool();

        self::assertSame(['meta_title'], $sheets->missingTexts($a, 'de_DE'), 'the language has a title now: the refusal is not remembered');
        self::assertSame([$a], $sheets->waitingFor($model->id, ['de_DE']));
    }

    public function testWhatAnEarlierRunKeptIsForgottenOnceALaterRunWroteTheLanguage(): void
    {
        $model = $this->supplierModel();
        $a = $this->importRow('A', ['Désignation' => 'Source A', 'Taille' => 'M']);
        $launcher = $this->launcher(new RecordingBus());
        $this->runner(new ScriptedGateway([$this->answer([$a]), $this->translation([$a])]))->run($launcher->launch($model->id, ['de_DE'])->progress->runId);

        self::assertSame(['fr_FR' => [], 'de_DE' => []], $this->keptOfTheLastRun($a), 'a run that kept nothing says so for each language it wrote');

        ProductI18nQuery::create()->filterById($a)->filterByLocale('de_DE')->update(['MetaTitle' => '']);
        ProductI18nTableMap::clearInstancePool();
        WritingItemQuery::create()->update(['Kept' => json_encode(['de_DE' => ['meta_title' => ManualEditGuard::REFUSAL]], \JSON_THROW_ON_ERROR)]);
        $sheets = new WritingSheetRepository();

        self::assertSame([], $sheets->missingTexts($a, 'de_DE'), 'an earlier run refused this text the module wrote and the merchant emptied: it is not asked for');

        $this->emptyByHand($a, 'meta_title', 'MetaTitle');
        $this->emptyByHand($a, 'chapo', 'Chapo');
        $this->runner(new ScriptedGateway([$this->translation([$a])]))->run($launcher->launch($model->id, ['de_DE'])->progress->runId);

        self::assertSame(['de_DE' => []], $this->keptOfTheLastRun($a), 'the later run wrote both texts and kept nothing');

        $this->emptyByHand($a, 'meta_title', 'MetaTitle');

        self::assertSame(['meta_title'], $sheets->missingTexts($a, 'de_DE'), 'the refusal of the earlier run is not remembered any more');
    }

    public function testAnInactiveOrDefaultLanguageCannotBeTicked(): void
    {
        $model = $this->supplierModel();
        $launcher = $this->launcher(new RecordingBus());

        foreach (['fr_FR', 'ru_RU', 'xx_XX'] as $locale) {
            try {
                $launcher->launch($model->id, [$locale]);
                self::fail('The language '.$locale.' was accepted');
            } catch (WritingRefused) {
                $this->addToAssertionCount(1);
            }
        }

        $this->expectException(WritingRefused::class);
        $launcher->launch($model->id + 9999);
    }

    public function testAnAnswerRefusedTwiceForEverySheetAsksForEachSheetAloneThenSendsThemToReview(): void
    {
        $model = $this->supplierModel();
        $a = $this->importRow('A', ['Désignation' => 'Source A', 'Taille' => 'M']);
        $b = $this->importRow('B', ['Désignation' => 'Source B', 'Taille' => 'M']);
        $launcher = $this->launcher(new RecordingBus());
        $runId = $launcher->launch($model->id)->progress->runId;
        $tooLong = str_repeat('x', 70);

        $gateway = new ScriptedGateway([
            $this->answer([$a, $b], $tooLong), $this->answer([$a, $b], $tooLong),
            $this->answer([$a], $tooLong), $this->answer([$a], $tooLong),
            $this->answer([$b], $tooLong), $this->answer([$b], $tooLong),
        ]);
        $this->runner($gateway)->run($runId);

        $progress = $launcher->progress($runId);
        self::assertSame(WritingStatus::Done, $progress->status);
        self::assertSame([0, 2, 0], [$progress->written, $progress->toReview, $progress->pending]);
        self::assertCount(6, $gateway->requests, 'the batch twice, then each sheet alone twice');
        self::assertSame(['sheet '.$a], $this->referencesOf($gateway->requests[2]));
        self::assertSame(['sheet '.$b], $this->referencesOf($gateway->requests[4]));
        self::assertSame('0.006000', $progress->cost, 'the answers that were refused were billed too');

        $retry = $gateway->requests[1]->messages[1];
        self::assertSame(AiMessageRole::User, $retry->role);
        self::assertStringContainsString('meta_title has 70 characters, 65 at most', $retry->content);
        self::assertStringNotContainsString($tooLong, $retry->content);

        self::assertSame('Source A', $this->titleOf($a));
        self::assertSame(SheetStatus::ToReview, (new SheetStateRepository())->statusOf($a));
        self::assertSame(['writing' => AiCallFailed::invalidOutput()->getMessage()], (new SheetStateRepository())->reasonsOf($a));
        self::assertSame([$a, $b], (new WritingSheetRepository())->waitingFor($model->id), 'the sheets wait for the next run');
    }

    /**
     * @return AiResponse an answer where the sheet $good is right and the sheet $bad has a search engine title that is too long
     */
    private function oneRightOneWrong(int $good, int $bad): AiResponse
    {
        $entry = static fn (int $id, string $metaTitle): array => [
            'id' => $id,
            'title' => 'Written title '.$id,
            'chapo' => 'Written short description '.$id,
            'description' => '<p>Written description '.$id.'</p>',
            'meta_title' => $metaTitle,
            'meta_description' => 'Written meta description '.$id,
        ];

        return ScriptedGateway::structured(['sheets' => [$entry($good, 'Meta '.$good), $entry($bad, str_repeat('x', 70))]]);
    }

    public function testAnAnswerWrongForOneSheetOnlyKeepsTheOthersAndAsksAgainForTheWrongOneAlone(): void
    {
        $model = $this->supplierModel();
        $a = $this->importRow('A', ['Désignation' => 'Source A', 'Taille' => 'M']);
        $b = $this->importRow('B', ['Désignation' => 'Source B', 'Taille' => 'M']);
        $launcher = $this->launcher(new RecordingBus());
        $runId = $launcher->launch($model->id)->progress->runId;

        $gateway = new ScriptedGateway([$this->oneRightOneWrong($a, $b), $this->oneRightOneWrong($a, $b), $this->answer([$b])]);
        $this->runner($gateway)->run($runId);

        $progress = $launcher->progress($runId);
        self::assertSame([2, 0, 0], [$progress->written, $progress->toReview, $progress->pending]);
        self::assertCount(3, $gateway->requests, 'the batch twice, then the wrong sheet alone');
        self::assertSame(['sheet '.$b], $this->referencesOf($gateway->requests[2]));
        self::assertSame('Written title '.$a, $this->titleOf($a));
        self::assertSame('Meta '.$a, ProductI18nQuery::create()->filterById($a)->filterByLocale('fr_FR')->findOne()->getMetaTitle(), 'the text of the right sheet comes from the answer that was refused as a whole');
        self::assertSame('Written title '.$b, $this->titleOf($b));
        self::assertSame('0.003000', $progress->cost);
    }

    public function testASheetThatIsWrongAgainWhenAskedAloneIsTheOnlyOneSentToReview(): void
    {
        $model = $this->supplierModel();
        $a = $this->importRow('A', ['Désignation' => 'Source A', 'Taille' => 'M']);
        $b = $this->importRow('B', ['Désignation' => 'Source B', 'Taille' => 'M']);
        $launcher = $this->launcher(new RecordingBus());
        $runId = $launcher->launch($model->id)->progress->runId;
        $tooLong = str_repeat('x', 70);

        $gateway = new ScriptedGateway([$this->oneRightOneWrong($a, $b), $this->oneRightOneWrong($a, $b), $this->answer([$b], $tooLong), $this->answer([$b], $tooLong)]);
        $this->runner($gateway)->run($runId);

        $progress = $launcher->progress($runId);
        self::assertSame([1, 1, 0], [$progress->written, $progress->toReview, $progress->pending]);
        self::assertSame('Written title '.$a, $this->titleOf($a));
        self::assertSame('Source B', $this->titleOf($b));
        self::assertSame(SheetStatus::ToReview, (new SheetStateRepository())->statusOf($b));
        self::assertSame([$b], (new WritingSheetRepository())->waitingFor($model->id));
    }

    public function testTheCostOfAnAnswerThatWasRefusedIsKeptEvenWhenTheRunStopsOnTheSecondTry(): void
    {
        $model = $this->supplierModel();
        $a = $this->importRow('A', ['Désignation' => 'Source A', 'Taille' => 'M']);
        $launcher = $this->launcher(new RecordingBus());
        $runId = $launcher->launch($model->id)->progress->runId;

        $gateway = new ScriptedGateway([$this->answer([$a], str_repeat('x', 70)), new AiBudgetExceededException(SheetAuthor::USAGE)]);
        $this->runner($gateway)->run($runId);

        $progress = $launcher->progress($runId);
        self::assertSame(WritingStatus::Paused, $progress->status);
        self::assertSame('0.001000', $progress->cost, 'the first answer was billed');
        self::assertSame(['0.001000'], array_map(static fn ($call): string => $call->getCost(), WritingCostQuery::create()->filterBySupplierModelId($model->id)->find()->getData()));
    }

    public function testATranslationRefusedTwiceKeepsTheDefaultLanguageAndSendsTheSheetToReview(): void
    {
        $model = $this->supplierModel();
        $a = $this->importRow('A', ['Désignation' => 'Source A', 'Taille' => 'M']);
        $launcher = $this->launcher(new RecordingBus());
        $runId = $launcher->launch($model->id, ['de_DE'])->progress->runId;
        $broken = ScriptedGateway::structured(['sheets' => [['id' => $a, 'title' => '', 'chapo' => '', 'description' => '', 'meta_title' => '', 'meta_description' => '']]]);

        $gateway = new ScriptedGateway([$this->answer([$a]), $broken, $broken]);
        $this->runner($gateway)->run($runId);

        $progress = $launcher->progress($runId);
        self::assertSame(WritingStatus::Done, $progress->status);
        self::assertSame([0, 1], [$progress->written, $progress->toReview]);
        self::assertSame('Written title '.$a, $this->titleOf($a));
        self::assertNull($this->titleOf($a, 'de_DE'));
        self::assertSame(['writing' => AiCallFailed::invalidOutput()->getMessage()], (new SheetStateRepository())->reasonsOf($a));
    }

    public function testTheVerbatimModeCallsNoAiAndKeepsTheCleanedTextOfTheFile(): void
    {
        $model = $this->supplierModel(WritingMode::Verbatim);
        $source = 'Casque<br>jet <script>alert(1)</script><strong>ABS</strong>';
        $a = $this->importRow('A', ['Désignation' => 'Source A', 'Description' => $source, 'Taille' => 'M']);
        $launcher = $this->launcher(new RecordingBus());
        $runId = $launcher->launch($model->id)->progress->runId;

        $gateway = new ScriptedGateway([]);
        $this->runner($gateway)->run($runId);

        $description = ProductI18nQuery::create()->filterById($a)->filterByLocale('fr_FR')->findOne()->getDescription();
        self::assertSame([], $gateway->requests);
        self::assertSame(trim((new HtmlCleaner())->clean($source)), $description);
        self::assertStringNotContainsString('script', $description);
        self::assertStringContainsString('<strong>ABS</strong>', $description);
        self::assertSame(WritingStatus::Done, $launcher->progress($runId)->status);
        self::assertSame('0', $launcher->progress($runId)->cost);
    }

    public function testTheTranslateModeTranslatesTheTextOfTheFileIntoTheDefaultLanguageThenIntoTheTickedOnes(): void
    {
        $model = $this->supplierModel(WritingMode::Translate);
        $a = $this->importRow('A', ['Désignation' => 'Jet helmet', 'Description' => '<p>Jet helmet in ABS</p>', 'Taille' => 'M']);
        $launcher = $this->launcher(new RecordingBus());
        $runId = $launcher->launch($model->id, ['de_DE'])->progress->runId;

        $gateway = new ScriptedGateway([
            ScriptedGateway::structured(['sheets' => [['id' => $a, 'title' => 'Casque jet', 'chapo' => '', 'description' => '<p>Casque jet en ABS</p>', 'meta_title' => '', 'meta_description' => '']]]),
            $this->translation([$a]),
        ]);
        $this->runner($gateway)->run($runId);

        self::assertSame([SheetTranslator::USAGE, SheetTranslator::USAGE], $this->usagesOf($gateway->requests), 'no writing request: the text of the file is translated, then the ticked language');
        self::assertStringContainsString('title: Jet helmet', $gateway->requests[0]->untrustedContents[0]->content, 'the first request holds the text of the file');
        self::assertStringContainsString('into French (fr_FR)', $gateway->requests[0]->system);
        self::assertStringContainsString('the language they are written in', $gateway->requests[0]->system, 'the file does not say its language');
        self::assertSame('Casque jet', $this->titleOf($a), 'the default language holds the translation, not the English of the file');
        self::assertSame('<p>Casque jet en ABS</p>', ProductI18nQuery::create()->filterById($a)->filterByLocale('fr_FR')->findOne()->getDescription());
        self::assertStringContainsString('title: Casque jet', $gateway->requests[1]->untrustedContents[0]->content, 'the next language starts from the translation');
        self::assertSame('Titel '.$a, $this->titleOf($a, 'de_DE'));
        self::assertSame('0.002000', $launcher->progress($runId)->cost);
        self::assertSame('0.00100000', (new WritingCostRepository())->averagePerUnit($model->id, WritingCostRepository::TRANSLATION));
    }

    public function testTheTranslateModeWithoutTextInTheFileCallsNothing(): void
    {
        $model = $this->supplierModel(WritingMode::Translate);
        $this->importRow('A', ['Taille' => 'M']);
        $launcher = $this->launcher(new RecordingBus());

        $gateway = new ScriptedGateway([]);
        $this->runner($gateway)->run($launcher->launch($model->id)->progress->runId);

        self::assertSame([], $gateway->requests);
    }

    public function testAnUpdatedProductTheModuleNeverSawIsNotRewritten(): void
    {
        $model = $this->supplierModel();
        $legacy = $this->createCategorisedProduct('LEGACY', true, 'Legacy');

        $this->importRow('LEGACY', ['Désignation' => 'Legacy', 'Taille' => 'M'], $legacy);

        self::assertSame(0, $this->launcher(new RecordingBus())->launch($model->id)->progress->total);
    }

    public function testAnOnlineSheetStaysOnlineWhenItsTextsAreWrittenAgain(): void
    {
        $model = $this->supplierModel();
        $a = $this->importRow('A', ['Désignation' => 'Source A', 'Taille' => 'M']);
        $launcher = $this->launcher(new RecordingBus());
        $this->runner(new ScriptedGateway([$this->answer([$a])]))->run($launcher->launch($model->id)->progress->runId);

        ProductQuery::create()->filterById($a)->update(['Visible' => 1]);
        $this->importRow('A', ['Désignation' => 'Source A', 'Taille' => 'L'], $a);

        $this->runner(new ScriptedGateway([$this->answer([$a])]))->run($launcher->launch($model->id)->progress->runId);

        self::assertSame(1, (int) ProductQuery::create()->findPk($a)->getVisible());
    }

    public function testALaunchWhileARunHoldsTheSheetsDoesNotAskForThemTwice(): void
    {
        $model = $this->supplierModel();
        $this->importFiveSheets();
        $launcher = $this->launcher($bus = new RecordingBus());

        self::assertSame(5, $launcher->launch($model->id)->progress->total);
        self::assertSame(0, $launcher->launch($model->id)->progress->total);
        self::assertCount(1, $bus->messages);
    }

    public function testTheKindOfRefusalDecidesBetweenAPauseAndAFailure(): void
    {
        $model = $this->supplierModel();
        $a = $this->importRow('A', ['Désignation' => 'Source A', 'Taille' => 'M']);
        $launcher = $this->launcher(new RecordingBus());
        $runId = $launcher->launch($model->id)->progress->runId;
        $runner = $this->runner(new ScriptedGateway([new AiProviderUnavailableException('main', true), new InactiveAiUsageException(SheetAuthor::USAGE), $this->answer([$a])]));

        $runner->run($runId);
        self::assertSame(WritingStatus::Paused, $launcher->progress($runId)->status);
        self::assertSame(AiCallFailed::providerUnavailable()->getMessage(), $launcher->progress($runId)->message);

        $launcher->resume($runId);
        $runner->run($runId);
        $failed = $launcher->progress($runId);
        self::assertSame(WritingStatus::Failed, $failed->status);
        self::assertSame(AiCallFailed::inactiveUsage()->getMessage(), $failed->message);
        self::assertSame(1, $failed->pending);

        $launcher->resume($runId);
        $runner->run($runId);
        self::assertSame(WritingStatus::Done, $launcher->progress($runId)->status);
        self::assertSame('Written title '.$a, $this->titleOf($a));
    }

    public function testAnUnexpectedErrorFailsTheRunWithAReadableMessageAndIsNotHidden(): void
    {
        $model = $this->supplierModel();
        $this->importRow('A', ['Désignation' => 'Source A', 'Taille' => 'M']);
        $launcher = $this->launcher(new RecordingBus());
        $runId = $launcher->launch($model->id)->progress->runId;

        try {
            $this->runner(new ScriptedGateway([new \RuntimeException('boom')]))->run($runId);
            self::fail('The error was swallowed');
        } catch (\RuntimeException $exception) {
            self::assertSame('boom', $exception->getMessage());
        }

        self::assertSame(WritingStatus::Failed, $launcher->progress($runId)->status);
        self::assertSame(WritingRunner::UNEXPECTED_ERROR, $launcher->progress($runId)->message);
    }

    public function testARunIsTakenOnlyOnce(): void
    {
        $model = $this->supplierModel();
        $a = $this->importRow('A', ['Désignation' => 'Source A', 'Taille' => 'M']);
        $launcher = $this->launcher(new RecordingBus());
        $runId = $launcher->launch($model->id)->progress->runId;
        $gateway = new ScriptedGateway([$this->answer([$a])]);
        $runner = $this->runner($gateway);

        $runner->run($runId);
        $runner->run($runId);

        self::assertCount(1, $gateway->requests);

        try {
            $launcher->resume($runId);
            self::fail('A run that is done was started again');
        } catch (WritingRefused) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(WritingRefused::class);
        $launcher->resume($runId + 9999);
    }

    public function testARunThatAnotherWorkerHoldsIsNotTakenAgain(): void
    {
        $model = $this->supplierModel();
        $this->importRow('A', ['Désignation' => 'Source A', 'Taille' => 'M']);
        $launcher = $this->launcher(new RecordingBus());
        $runId = $launcher->launch($model->id)->progress->runId;
        WritingRunQuery::create()->filterById($runId)->update(['Status' => WritingStatus::Running->value, 'Message' => 'held', 'HeartbeatAt' => (new \DateTimeImmutable('-1 minute'))->format('Y-m-d H:i:s')]);
        \CatalogAssistant\Model\Map\WritingRunTableMap::clearInstancePool();
        $gateway = new ScriptedGateway([]);

        $this->runner($gateway)->run($runId);

        self::assertSame([], $gateway->requests);
        self::assertSame(WritingStatus::Running, $launcher->progress($runId)->status);
    }

    /**
     * @param int|null $minutesAgo when the run last beat, null when it never did
     */
    private function runThatSaysItRuns(int $modelId, ?int $minutesAgo): int
    {
        $runId = $this->launcher(new RecordingBus())->launch($modelId)->progress->runId;
        WritingRunQuery::create()->filterById($runId)->update(['Status' => WritingStatus::Running->value, 'HeartbeatAt' => null === $minutesAgo ? null : (new \DateTimeImmutable('-'.$minutesAgo.' minutes'))->format('Y-m-d H:i:s')]);
        \CatalogAssistant\Model\Map\WritingRunTableMap::clearInstancePool();

        return $runId;
    }

    public function testARunWhoseWorkerDiedIsTakenAgainAndItsSheetsAreWrittenWithoutNewRun(): void
    {
        $model = $this->supplierModel();
        $a = $this->importRow('A', ['Désignation' => 'Source A', 'Taille' => 'M']);
        $runId = $this->runThatSaysItRuns($model->id, intdiv(WritingRunRepository::STALE_AFTER_SECONDS, 60) + 5);
        $launcher = $this->launcher($bus = new RecordingBus());

        self::assertSame([$a], (new WritingSheetRepository())->waitingFor($model->id), 'the sheets of a run without a worker are not held');
        self::assertTrue($launcher->resume($runId), 'the run is started again');
        self::assertEquals([new RunWriting($runId)], $bus->messages);

        $gateway = new ScriptedGateway([$this->answer([$a])]);
        $this->runner($gateway)->run($runId);

        self::assertSame(WritingStatus::Done, $launcher->progress($runId)->status);
        self::assertSame('Written title '.$a, $this->titleOf($a));
    }

    public function testAWorkerCanTakeARunThatSaysItRunsWhenItHasNotBeatenForTooLong(): void
    {
        $model = $this->supplierModel();
        $a = $this->importRow('A', ['Désignation' => 'Source A', 'Taille' => 'M']);
        $runId = $this->runThatSaysItRuns($model->id, 30);

        $gateway = new ScriptedGateway([$this->answer([$a])]);
        $this->runner($gateway)->run($runId);

        self::assertCount(1, $gateway->requests);
        self::assertSame(WritingStatus::Done, $this->launcher(new RecordingBus())->progress($runId)->status);
        self::assertNotNull(WritingRunQuery::create()->findPk($runId)->getHeartbeatAt(), 'the worker beats');
    }

    public function testTheRunBeatsAtEachBatch(): void
    {
        $model = $this->supplierModel();
        $a = $this->importRow('A', ['Désignation' => 'Source A', 'Taille' => 'M']);
        $b = $this->importRow('B', ['Désignation' => 'Source B', 'Taille' => 'M']);
        $c = $this->importRow('C', ['Désignation' => 'Source C', 'Taille' => 'M']);
        $runId = $this->launcher(new RecordingBus())->launch($model->id)->progress->runId;

        // the first call of the AI takes so long that the beat of the claim is an hour old when the second batch starts
        $gateway = new class(new ScriptedGateway([$this->answer([$a, $b]), $this->answer([$c])]), $runId) implements AiGatewayInterface {
            private bool $aged = false;

            public function __construct(private readonly ScriptedGateway $inner, private readonly int $runId)
            {
            }

            public function complete(AiRequest $request): AiResponse
            {
                if (!$this->aged) {
                    $this->aged = true;
                    WritingRunQuery::create()->filterById($this->runId)->update(['HeartbeatAt' => (new \DateTimeImmutable('-1 hour'))->format('Y-m-d H:i:s')]);
                }

                return $this->inner->complete($request);
            }

            public function stream(AiRequest $request): iterable
            {
                return $this->inner->stream($request);
            }
        };

        $this->runner($gateway)->run($runId);

        \CatalogAssistant\Model\Map\WritingRunTableMap::clearInstancePool();
        self::assertGreaterThan(new \DateTimeImmutable('-2 minutes'), WritingRunQuery::create()->findPk($runId)->getHeartbeatAt(), 'the second batch beat again');
    }

    public function testARunThatNeverBeatIsTakenAsALostOne(): void
    {
        $model = $this->supplierModel();
        $a = $this->importRow('A', ['Désignation' => 'Source A', 'Taille' => 'M']);
        $runId = $this->runThatSaysItRuns($model->id, null);

        $gateway = new ScriptedGateway([$this->answer([$a])]);
        $this->runner($gateway)->run($runId);

        self::assertCount(1, $gateway->requests);
    }

    public function testARunThatBeatRecentlyStaysHeldAndCannotBeStartedAgain(): void
    {
        $model = $this->supplierModel();
        $this->importRow('A', ['Désignation' => 'Source A', 'Taille' => 'M']);
        $runId = $this->runThatSaysItRuns($model->id, 5);

        self::assertSame([], (new WritingSheetRepository())->waitingFor($model->id), 'a worker is on these sheets');
        $this->expectException(WritingRefused::class);
        $this->launcher(new RecordingBus())->resume($runId);
    }

    public function testASheetAnotherRunAlreadyWroteIsNotWrittenAgainByARunThatWasHoldingIt(): void
    {
        $model = $this->supplierModel();
        $a = $this->importRow('A', ['Désignation' => 'Source A', 'Taille' => 'M']);
        $runId = $this->launcher(new RecordingBus())->launch($model->id)->progress->runId;
        $sheets = new WritingSheetRepository();
        $sheets->markWritten($a, $sheets->find($a)->getSourceFingerprint());

        $gateway = new ScriptedGateway([]);
        $this->runner($gateway)->run($runId);

        self::assertSame([], $gateway->requests);
        self::assertSame([1, 0], [$this->launcher(new RecordingBus())->progress($runId)->written, $this->launcher(new RecordingBus())->progress($runId)->pending]);
    }

    public function testAStopDuringTheTranslationResumesWithTheTranslationOnly(): void
    {
        $model = $this->supplierModel();
        $a = $this->importRow('A', ['Désignation' => 'Source A', 'Taille' => 'M']);
        $b = $this->importRow('B', ['Désignation' => 'Source B', 'Taille' => 'M']);
        $launcher = $this->launcher(new RecordingBus());
        $runId = $launcher->launch($model->id, ['de_DE'])->progress->runId;
        $gateway = new ScriptedGateway([$this->answer([$a, $b]), new AiBudgetExceededException(SheetTranslator::USAGE), $this->translation([$a, $b])]);
        $runner = $this->runner($gateway);

        $runner->run($runId);

        self::assertSame(WritingStatus::Paused, $launcher->progress($runId)->status);
        self::assertSame(2, $launcher->progress($runId)->pending, 'the sheets are not done until every language is');
        self::assertSame('Written title '.$a, $this->titleOf($a));
        self::assertNull($this->titleOf($a, 'de_DE'));

        $launcher->resume($runId);
        $runner->run($runId);

        self::assertSame([SheetAuthor::USAGE, SheetTranslator::USAGE, SheetTranslator::USAGE], $this->usagesOf($gateway->requests), 'the default language is not written a second time');
        self::assertSame('Titel '.$b, $this->titleOf($b, 'de_DE'));
        self::assertSame(2, $launcher->progress($runId)->written);
    }

    public function testARunTheWorkerDidNotTakeWritesNothing(): void
    {
        $model = $this->supplierModel();
        $this->importRow('A', ['Désignation' => 'Source A', 'Taille' => 'M']);
        $launcher = $this->launcher(new RecordingBus());
        $runId = $launcher->launch($model->id)->progress->runId;
        WritingRunQuery::create()->filterById($runId)->update(['Status' => WritingStatus::Done->value]);

        $gateway = new ScriptedGateway([]);
        $this->runner($gateway)->run($runId);

        self::assertSame([], $gateway->requests);
        self::assertSame(1, $launcher->progress($runId)->pending);
    }

    public function testAQueueThatRefusesTheRunLeavesItWaitingToBeStartedAgain(): void
    {
        $model = $this->supplierModel();
        $a = $this->importRow('A', ['Désignation' => 'Source A', 'Taille' => 'M']);

        $launch = $this->launcher(new RecordingBus(true))->launch($model->id);

        self::assertFalse($launch->started);
        self::assertSame(WritingStatus::Queued, $launch->progress->status);

        $this->runner(new ScriptedGateway([$this->answer([$a])]))->run($launch->progress->runId);
        self::assertSame(WritingStatus::Done, $this->launcher(new RecordingBus())->progress($launch->progress->runId)->status);
    }

    public function testTheTextsWrittenCarryTheFingerprintTheImportGuardReads(): void
    {
        $model = $this->supplierModel();
        $a = $this->importRow('A', ['Désignation' => 'Source A', 'Taille' => 'M']);
        $launcher = $this->launcher(new RecordingBus());
        $this->runner(new ScriptedGateway([$this->answer([$a])]))->run($launcher->launch($model->id)->progress->runId);

        $fingerprints = new FingerprintRepository();
        $stored = ProductI18nQuery::create()->filterById($a)->filterByLocale('fr_FR')->findOne();

        foreach (['title' => $stored->getTitle(), 'chapo' => $stored->getChapo(), 'description' => $stored->getDescription(), 'meta_title' => $stored->getMetaTitle(), 'meta_description' => $stored->getMetaDescription()] as $field => $value) {
            self::assertSame($fingerprints->hashOf($value), $fingerprints->find($a, null, $field, null, 'fr_FR'), $field);
        }
    }

    public function testTheCostsOfTheCallsAreKeptForTheNextEstimate(): void
    {
        $model = $this->supplierModel();
        $a = $this->importRow('A', ['Désignation' => 'Source A', 'Taille' => 'M']);
        $b = $this->importRow('B', ['Désignation' => 'Source B', 'Taille' => 'M']);
        $launcher = $this->launcher(new RecordingBus());
        $this->runner(new ScriptedGateway([$this->answer([$a, $b]), $this->translation([$a, $b])]))->run($launcher->launch($model->id, ['de_DE'])->progress->runId);

        $costs = new WritingCostRepository();
        self::assertSame('0.00050000', $costs->averagePerUnit($model->id), 'two calls of 0.001 for two sheets each');
        self::assertSame('0.00050000', $costs->averagePerUnit($model->id, WritingCostRepository::TRANSLATION));
        self::assertSame(1, WritingRunQuery::create()->count());
    }

    /**
     * A text of a language emptied, and the fingerprint of what the module wrote in it forgotten, so that a later writing may fill it.
     */
    private function emptyByHand(int $productId, string $field, string $column): void
    {
        ProductI18nQuery::create()->filterById($productId)->filterByLocale('de_DE')->update([$column => '']);
        FingerprintQuery::create()->filterByProductId($productId)->filterByField($field)->filterByLocale('de_DE')->delete();
        ProductI18nTableMap::clearInstancePool();
    }

    /**
     * @return array<string, array<string, string>> what the latest run kept, by language
     */
    private function keptOfTheLastRun(int $productId): array
    {
        $kept = WritingItemQuery::create()->filterByProductId($productId)->orderById(\Propel\Runtime\ActiveQuery\Criteria::DESC)->findOne()->getKept();

        return null === $kept ? [] : json_decode($kept, true, 4, \JSON_THROW_ON_ERROR);
    }
}
