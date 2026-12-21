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

use CatalogAssistant\Fingerprint\FingerprintRepository;
use CatalogAssistant\Model\WritingItemQuery;
use CatalogAssistant\Tests\Ai\ScriptedGateway;
use CatalogAssistant\Writing\ProductTextWriter;
use CatalogAssistant\Writing\WritingItemStatus;
use CatalogAssistant\Writing\WritingRunRepository;
use CatalogAssistant\Writing\WritingSheetRepository;
use CatalogAssistant\Writing\WritingStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use Thelia\Domain\Catalog\Product\ProductFacade;
use Thelia\Model\ProductI18n;
use Thelia\Model\ProductI18nQuery;
use Thelia\Test\IntegrationTestCase;

/**
 * The admin form of a product saves "<p></p>" in the texts it was given nothing for: such a text holds nothing, so
 * the sheet still lacks it.
 */
final class BlankHtmlTextTest extends IntegrationTestCase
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
     * @return iterable<string, array{string}>
     */
    public static function blankTexts(): iterable
    {
        yield 'empty paragraph' => ['<p></p>'];
        yield 'paragraph of a non-breaking space' => ['<p>&nbsp;</p>'];
        yield 'line break' => ['<br>'];
        yield 'spaces and an encoded space' => [" \n<p> &#32;&nbsp;\u{00A0}</p><br/> "];
    }

    private function writer(): ProductTextWriter
    {
        return new ProductTextWriter(static::getContainer()->get(ProductFacade::class), new FingerprintRepository());
    }

    /**
     * A sheet already written, whose product holds a short and a long description in the default language and
     * the given ones in German.
     */
    private function writtenSheet(string $germanChapo, string $germanDescription): int
    {
        $this->supplierModel();
        $id = $this->importRow('B'.uniqid(), ['Désignation' => 'Source', 'Taille' => 'M']);
        $sheets = new WritingSheetRepository();
        $sheets->markWritten($id, $sheets->find($id)->getSourceFingerprint());
        ProductI18nQuery::create()->filterById($id)->filterByLocale('fr_FR')->findOne()->setChapo('Court')->setDescription('<p>Long</p>')->save();
        (new ProductI18n())->setId($id)->setLocale('de_DE')->setTitle('Titel')->setChapo($germanChapo)->setDescription($germanDescription)->save();

        return $id;
    }

    #[DataProvider('blankTexts')]
    public function testABlankTextOfALanguageIsALackingTextForTheCandidateSheets(string $blank): void
    {
        $id = $this->writtenSheet($blank, $blank);
        $sheets = new WritingSheetRepository();

        self::assertSame(['chapo', 'description'], $sheets->emptyTexts($id, 'de_DE'));
        self::assertSame(['chapo', 'description'], $sheets->missingTexts($id, 'de_DE'));
        self::assertSame(['write' => [], 'translate' => [$id => ['de_DE']]], $sheets->waitingByKind($this->model->id, ['de_DE']));
        self::assertSame([$id], $sheets->waitingFor($this->model->id, ['de_DE']));
    }

    public function testATextThatHoldsSomethingOnceTheHtmlIsGoneIsPresent(): void
    {
        $id = $this->writtenSheet('<p>x</p>', '<p><strong>y</strong></p>');
        $sheets = new WritingSheetRepository();

        self::assertSame([], $sheets->emptyTexts($id, 'de_DE'));
        self::assertSame(['write' => [], 'translate' => []], $sheets->waitingByKind($this->model->id, ['de_DE']));
    }

    public function testABlankTextOfTheDefaultLanguageIsNotAskedForInAnotherLanguage(): void
    {
        $id = $this->writtenSheet('', '');
        ProductI18nQuery::create()->filterById($id)->filterByLocale('fr_FR')->findOne()->setChapo('<p></p>')->setDescription('<p>&nbsp;</p>')->save();

        self::assertSame([], (new WritingSheetRepository())->emptyTexts($id, 'de_DE'));
    }

    public function testTheEstimateCountsTheSheetWhoseTextsAreBlank(): void
    {
        $this->writtenSheet('<p></p>', '<p>&nbsp;</p>');

        $estimate = $this->launcher(new RecordingBus())->estimate($this->model->id, ['de_DE']);

        self::assertSame(1, $estimate->sheets);
        self::assertSame(1, $estimate->calls);
    }

    #[DataProvider('blankTexts')]
    public function testTheWriterTreatsABlankTextAsAbsentAndWritesIt(string $blank): void
    {
        $id = $this->createCategorisedProduct('BW-'.uniqid(), false, 'Titre');
        ProductI18nQuery::create()->filterById($id)->filterByLocale('fr_FR')->findOne()->setChapo($blank)->setDescription($blank)->save();
        $writer = $this->writer();

        self::assertSame(['title' => 'Titre'], $writer->current($id, 'fr_FR'));

        $result = $writer->write($id, 'fr_FR', ['chapo' => 'Nouveau court', 'description' => '<p>Nouveau long</p>']);

        self::assertSame([], $result->kept);
        self::assertSame(['chapo', 'description'], $result->written);
        $stored = ProductI18nQuery::create()->filterById($id)->filterByLocale('fr_FR')->findOne();
        self::assertSame(['Nouveau court', '<p>Nouveau long</p>'], [$stored->getChapo(), $stored->getDescription()]);
    }

    public function testTheWriterStillKeepsATextTypedByHand(): void
    {
        $id = $this->createCategorisedProduct('BW-'.uniqid(), false, 'Titre');
        ProductI18nQuery::create()->filterById($id)->filterByLocale('fr_FR')->findOne()->setChapo('<p>Typed</p>')->save();

        $result = $this->writer()->write($id, 'fr_FR', ['chapo' => 'Nouveau court']);

        self::assertSame(['chapo' => 'manually edited'], $result->kept);
        self::assertSame('<p>Typed</p>', ProductI18nQuery::create()->filterById($id)->filterByLocale('fr_FR')->findOne()->getChapo());
    }

    public function testADescriptionMadeOfOneImageIsNeverOverwrittenNorAskedFor(): void
    {
        $image = '<p><img src="/media/size-guide.jpg" alt=""></p>';
        $id = $this->createCategorisedProduct('BW-'.uniqid(), false, 'Titre');
        ProductI18nQuery::create()->filterById($id)->filterByLocale('fr_FR')->findOne()->setDescription($image)->save();
        $writer = $this->writer();

        self::assertSame(['title' => 'Titre', 'description' => $image], $writer->current($id, 'fr_FR'));

        $result = $writer->write($id, 'fr_FR', ['description' => '<p>Nouveau long</p>']);

        self::assertSame(['description' => 'manually edited'], $result->kept);
        self::assertSame([], $result->written);
        self::assertSame($image, ProductI18nQuery::create()->filterById($id)->filterByLocale('fr_FR')->findOne()->getDescription());
    }

    public function testASheetWhoseLanguageHoldsOnlyAnImageForADescriptionDoesNotLackIt(): void
    {
        $id = $this->writtenSheet('<p>x</p>', '<p><img src="/media/size-guide.jpg"></p>');

        self::assertSame([], (new WritingSheetRepository())->emptyTexts($id, 'de_DE'));
    }

    /**
     * What an earlier run, before an empty paragraph counted as no text, left behind: the sheet written, its texts of
     * the language refused as typed by hand, the run done.
     *
     * @param list<string> $fields
     */
    private function rememberARefusal(int $productId, int $modelId, string $locale, array $fields): void
    {
        $run = (new WritingRunRepository())->create($modelId, [$locale], [$productId], null);
        $refused = json_encode([$locale => array_fill_keys($fields, 'manually edited')], \JSON_THROW_ON_ERROR);
        WritingItemQuery::create()->filterByRunId($run->getId())->update(['Status' => WritingItemStatus::Written->value, 'Kept' => $refused]);
        $run->setStatus(WritingStatus::Done->value)->save();
    }

    public function testAnEmptyParagraphRefusedByAnEarlierRunIsAskedForAgainAndWritten(): void
    {
        $id = $this->writtenSheet('<p></p>', '<p></p>');
        $this->rememberARefusal($id, $this->model->id, 'de_DE', ['chapo', 'description']);
        $launcher = $this->launcher(new RecordingBus());

        self::assertSame([$id], (new WritingSheetRepository())->waitingFor($this->model->id, ['de_DE']), 'nothing was typed by hand, nothing is remembered');
        self::assertSame(1, $launcher->estimate($this->model->id, ['de_DE'])->sheets);
        self::assertSame(['chapo', 'description'], (new WritingSheetRepository())->missingTexts($id, 'de_DE'));

        $run = $launcher->launch($this->model->id, ['de_DE'])->progress->runId;
        $this->runner(new ScriptedGateway([$this->translation([$id])]))->run($run);

        $german = ProductI18nQuery::create()->filterById($id)->filterByLocale('de_DE')->findOne();
        self::assertSame(['Kurzbeschreibung '.$id, '<p>Beschreibung '.$id.'</p>'], [$german->getChapo(), $german->getDescription()]);
        self::assertSame([], (new WritingSheetRepository())->waitingFor($this->model->id, ['de_DE']));
    }

    public function testTheRefusalOfATextTheModuleWroteAndTheMerchantEmptiedIsKept(): void
    {
        $id = $this->writtenSheet('<p></p>', '<p>x</p>');
        $this->writer()->write($id, 'de_DE', ['chapo' => 'Vom Modul geschrieben']);
        ProductI18nQuery::create()->filterById($id)->filterByLocale('de_DE')->findOne()->setChapo('<p></p>')->save();
        $this->rememberARefusal($id, $this->model->id, 'de_DE', ['chapo']);

        self::assertSame([], (new WritingSheetRepository())->waitingFor($this->model->id, ['de_DE']), 'a text the module wrote, emptied by hand, is not paid for again each run');
    }

    public function testAnEmptyParagraphIsStillRefusedWhenTheTextOfTheLanguageIsTypedByHand(): void
    {
        $id = $this->writtenSheet('<p>Typed by hand</p>', '<p>x</p>');
        $this->rememberARefusal($id, $this->model->id, 'de_DE', ['chapo']);

        self::assertSame([], (new WritingSheetRepository())->waitingFor($this->model->id, ['de_DE']));
    }

    public function testADescriptionMadeOfOneImageIsLeftAloneByATranslationThatWritesTheOtherTexts(): void
    {
        $image = '<p><img src="/media/size-guide.jpg" alt=""></p>';
        $id = $this->writtenSheet('<p></p>', $image);

        $run = $this->launcher(new RecordingBus())->launch($this->model->id, ['de_DE'])->progress->runId;
        $this->runner(new ScriptedGateway([$this->translation([$id])]))->run($run);

        $german = ProductI18nQuery::create()->filterById($id)->filterByLocale('de_DE')->findOne();
        self::assertSame('Kurzbeschreibung '.$id, $german->getChapo());
        self::assertSame($image, $german->getDescription(), 'no fingerprint, not the text of the file: typed by hand');
    }
}
