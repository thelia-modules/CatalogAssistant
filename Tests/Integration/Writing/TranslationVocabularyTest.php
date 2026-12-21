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
use CatalogAssistant\Tests\Ai\ScriptedGateway;
use CatalogAssistant\Writing\ProductTextWriter;
use CsvImporter\Event\RowWrittenEvent;
use Thelia\Domain\Catalog\Product\ProductFacade;
use Thelia\Model\ProductI18n;
use Thelia\Test\IntegrationTestCase;

/**
 * A text the file gave in the language of a translation reaches the translation as a reference of vocabulary.
 */
final class TranslationVocabularyTest extends IntegrationTestCase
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

    private function importATitle(int $productId, string $reference, string $locale, string $title): void
    {
        (new ProductI18n())->setId($productId)->setLocale($locale)->setTitle($title)->save();
        $this->dispatcher()->dispatch(new RowWrittenEvent(1, (int) $this->profileId, 2, $productId, $productId + 1000, false, ['REF' => $reference, 'Désignation' => 'Source '.$reference, 'Taille' => 'M'], [
            ['field' => 'title', 'name' => null, 'locale' => $locale, 'value' => $title],
        ]));
    }

    public function testTheTitleTheFileGaveInTheTargetLanguageIsSentWithTheTranslationAsVocabularyOnly(): void
    {
        $model = $this->supplierModel();
        $a = $this->importRow('A', ['Désignation' => 'Source A', 'Taille' => 'M']);
        $b = $this->importRow('B', ['Désignation' => 'Source B', 'Taille' => 'M']);
        $c = $this->importRow('C', ['Désignation' => 'Source C', 'Taille' => 'M']);
        $this->importATitle($a, 'A', 'de_DE', 'Jacke aus der Datei');
        (new ProductI18n())->setId($c)->setLocale('de_DE')->setTitle('Von Hand getippt')->save();

        $gateway = new ScriptedGateway([$this->answer([$a, $b]), $this->translation([$a, $b]), $this->answer([$c]), $this->translation([$c])]);
        $run = $this->launcher(new RecordingBus())->launch($model->id, ['de_DE'])->progress->runId;
        $this->runner($gateway)->run($run);

        $translations = array_values(array_filter($gateway->requests, static fn ($request): bool => 'catalogassistant.product_translation' === $request->usageId));
        $references = array_map(static fn ($content): ?string => $content->reference, $translations[0]->untrustedContents);

        self::assertSame(['sheet '.$a, 'vocabulary sheet '.$a, 'sheet '.$b], $references, 'only the product that holds an imported text in German has a reference');
        self::assertSame('title: Jacke aus der Datei', $translations[0]->untrustedContents[1]->content);
        self::assertStringNotContainsString('Jacke aus der Datei', $translations[0]->system.$translations[0]->messages[0]->content);

        self::assertCount(2, $translations, 'the second sheet written is translated on its own');
        $others = array_map(static fn ($content): ?string => $content->reference, $translations[1]->untrustedContents);
        self::assertNotContains('vocabulary sheet '.$c, $others, 'a text typed by hand is not a text of the file');
    }

    public function testOnlyTheTextsAnImportWroteAreTheTextsOfTheFile(): void
    {
        $this->supplierModel();
        $a = $this->importRow('A', ['Désignation' => 'Source A', 'Taille' => 'M']);
        $this->importATitle($a, 'A', 'de_DE', 'Jacke aus der Datei');
        $writer = new ProductTextWriter(static::getContainer()->get(ProductFacade::class), new FingerprintRepository());

        self::assertSame(['title' => 'Jacke aus der Datei'], $writer->importedTexts($a, 'de_DE'));
        self::assertSame(['title' => 'Source A'], $writer->importedTexts($a, 'fr_FR'));
        self::assertSame([], $writer->importedTexts($a, 'en_US'));

        $writer->write($a, 'de_DE', ['title' => 'Von dem Modul geschrieben'], [], true, true);

        self::assertSame([], $writer->importedTexts($a, 'de_DE'), 'a text the module wrote is not a text of the file');
    }

    public function testATextOfTheFileThatTheMerchantCorrectedSinceIsNoLongerVocabulary(): void
    {
        $this->supplierModel();
        $a = $this->importRow('A', ['Désignation' => 'Source A', 'Taille' => 'M']);
        $this->importATitle($a, 'A', 'de_DE', 'Jacke aus der Datei');
        $writer = new ProductTextWriter(static::getContainer()->get(ProductFacade::class), new FingerprintRepository());

        self::assertSame(['title' => 'Jacke aus der Datei'], $writer->importedTexts($a, 'de_DE'));

        \Thelia\Model\ProductI18nQuery::create()->filterById($a)->filterByLocale('de_DE')->findOne()->setTitle('Jacke von Hand verbessert')->save();

        self::assertSame([], $writer->importedTexts($a, 'de_DE'));
    }
}
