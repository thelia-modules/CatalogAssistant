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

namespace CatalogAssistant\Tests\Unit\Writing;

use CatalogAssistant\Ai\AiCallFailed;
use CatalogAssistant\Ai\StructuredCaller;
use CatalogAssistant\Tests\Ai\ScriptedGateway;
use CatalogAssistant\Writing\SheetOutput;
use CatalogAssistant\Writing\SheetsRefused;
use CatalogAssistant\Writing\SheetTranslator;
use CsvImporter\Import\HtmlCleaner;
use PHPUnit\Framework\TestCase;

final class SheetTranslatorTest extends TestCase
{
    private function translator(ScriptedGateway $gateway): SheetTranslator
    {
        return new SheetTranslator(new StructuredCaller($gateway), new SheetOutput(new HtmlCleaner()));
    }

    /**
     * @param array<int, array<string, string>> $entries
     */
    private function answer(array $entries): \Thelia\Domain\Ai\AiResponse
    {
        $sheets = [];

        foreach ($entries as $id => $fields) {
            $sheets[] = array_replace(['id' => $id, 'title' => '', 'chapo' => '', 'description' => '', 'meta_title' => '', 'meta_description' => ''], $fields);
        }

        return ScriptedGateway::structured(['sheets' => $sheets], '0.000400');
    }

    public function testSeveralSheetsAreTranslatedInOneCallFromTheirTextsOnly(): void
    {
        $gateway = new ScriptedGateway([$this->answer([
            3 => ['title' => 'Helm', 'chapo' => 'Kurz', 'description' => '<p>Lang</p>', 'meta_title' => 'Helm Jet', 'meta_description' => 'Ein Helm'],
            5 => ['title' => 'Handschuh', 'chapo' => '', 'description' => '<p>Handschuh</p>', 'meta_title' => '', 'meta_description' => ''],
        ])]);

        $result = $this->translator($gateway)->translate([
            3 => ['title' => 'Casque', 'chapo' => 'Court', 'description' => '<p>Long</p>', 'meta_title' => 'Casque jet', 'meta_description' => 'Un casque'],
            5 => ['title' => 'Gant', 'description' => '<p>Gant</p>'],
        ], 'fr_FR', 'de_DE', 'run-1');

        self::assertSame('0.000400', $result->cost);
        self::assertSame(['title' => 'Helm', 'chapo' => 'Kurz', 'description' => '<p>Lang</p>', 'meta_title' => 'Helm Jet', 'meta_description' => 'Ein Helm'], $result->texts[3]->values);
        self::assertSame(['title' => 'Handschuh', 'description' => '<p>Handschuh</p>'], $result->texts[5]->values, 'a field the sheet does not have stays absent');

        $request = $gateway->requests[0];
        self::assertSame('catalogassistant.product_translation', $request->usageId);
        self::assertSame('run-1', $request->correlationId);
        self::assertSame(['sheet 3', 'sheet 5'], array_map(static fn ($content): ?string => $content->reference, $request->untrustedContents));
        self::assertSame("title: Casque\nchapo: Court\ndescription: <p>Long</p>\nmeta_title: Casque jet\nmeta_description: Un casque", $request->untrustedContents[0]->content);
        self::assertSame("title: Gant\ndescription: <p>Gant</p>", $request->untrustedContents[1]->content);
        self::assertStringContainsString('from French (fr_FR) into German (de_DE)', $request->system);
        self::assertStringNotContainsString('Casque', $request->system.$request->messages[0]->content);
        self::assertSame('Translate the sheets of the products numbered 3, 5.', $request->messages[0]->content);
    }

    public function testATranslationOfASearchEngineTextThatIsTooLongIsAskedAgain(): void
    {
        $long = str_repeat('ü', 66);
        $gateway = new ScriptedGateway([
            $this->answer([1 => ['title' => 'Helm', 'meta_title' => $long]]),
            $this->answer([1 => ['title' => 'Helm', 'meta_title' => 'Kurz']]),
        ]);

        $result = $this->translator($gateway)->translate([1 => ['title' => 'Casque', 'meta_title' => 'Court']], 'fr_FR', 'de_DE');

        self::assertSame('Kurz', $result->texts[1]->get('meta_title'));
        self::assertStringContainsString('sheet 1: meta_title has 66 characters, 65 at most', $gateway->requests[1]->messages[1]->content);
        self::assertStringNotContainsString($long, $gateway->requests[1]->messages[1]->content);
    }

    public function testAFieldTheSheetHoldsComesBackNonEmptyOrIsRefused(): void
    {
        $gateway = new ScriptedGateway([$this->answer([1 => ['title' => '']]), $this->answer([1 => ['title' => '']])]);

        $this->expectException(AiCallFailed::class);
        $this->translator($gateway)->translate([1 => ['title' => 'Casque']], 'fr_FR', 'de_DE');
    }

    public function testWithoutASourceLocaleTheModelIsToldToReadTheLanguageFromTheTexts(): void
    {
        $gateway = new ScriptedGateway([$this->answer([1 => ['title' => 'Casque']])]);

        $result = $this->translator($gateway)->translate([1 => ['title' => 'Helmet']], null, 'fr_FR');

        self::assertSame('Casque', $result->texts[1]->get('title'));
        self::assertStringContainsString('from the language they are written in into French (fr_FR)', $gateway->requests[0]->system);
        self::assertStringNotContainsString('from the locale', $gateway->requests[0]->system);
    }

    public function testAnAnswerWrongForOneSheetOnlyKeepsTheRightSheetAndNamesTheWrongOne(): void
    {
        $right = ['title' => 'Helm'];
        $wrong = ['title' => ''];
        $gateway = new ScriptedGateway([$this->answer([3 => $right, 5 => $wrong]), $this->answer([3 => $right, 5 => $wrong])]);

        try {
            $this->translator($gateway)->translate([3 => ['title' => 'Casque'], 5 => ['title' => 'Gant']], 'fr_FR', 'de_DE');
            self::fail('The answer was wrong twice for one sheet');
        } catch (SheetsRefused $refused) {
            self::assertSame([5], $refused->faulty);
            self::assertSame('Helm', $refused->valid->texts[3]->get('title'));
            self::assertArrayNotHasKey(5, $refused->valid->texts);
            self::assertSame('0.000800', $refused->failure->cost, 'both answers were billed');
        }
    }

    public function testASingleSheetThatIsRefusedTwiceIsAPlainFailure(): void
    {
        $gateway = new ScriptedGateway([$this->answer([3 => ['title' => '']]), $this->answer([3 => ['title' => '']])]);

        $this->expectException(AiCallFailed::class);
        $this->translator($gateway)->translate([3 => ['title' => 'Casque']], 'fr_FR', 'de_DE');
    }

    public function testSheetsWithNoTextMakeNoCall(): void
    {
        $gateway = new ScriptedGateway([]);

        $result = $this->translator($gateway)->translate([1 => [], 2 => ['title' => '']], 'fr_FR', 'de_DE');

        self::assertSame([], $result->texts);
        self::assertSame([], $gateway->requests);
    }

    public function testATextAlreadyHeldInTheTargetLanguageIsSentAsAVocabularyReferenceOnly(): void
    {
        $gateway = new ScriptedGateway([$this->answer([3 => ['title' => 'Blouson airbag', 'description' => '<p>Long</p>'], 5 => ['title' => 'Gant']])]);

        $this->translator($gateway)->translate(
            [3 => ['title' => 'Airbag jacket', 'description' => '<p>Long</p>'], 5 => ['title' => 'Glove']],
            'en_US',
            'fr_FR',
            null,
            [3 => ['title' => 'Blouson airbag Solro', 'chapo' => '<p></p>', 'description' => '<p>Un <strong>blouson</strong> chaud</p>']],
        );

        $request = $gateway->requests[0];
        self::assertSame(['sheet 3', 'vocabulary sheet 3', 'sheet 5'], array_map(static fn ($content): ?string => $content->reference, $request->untrustedContents));
        self::assertSame("title: Airbag jacket\ndescription: <p>Long</p>", $request->untrustedContents[0]->content, 'the sheet to translate is untouched');
        self::assertSame("title: Blouson airbag Solro\ndescription: Un blouson chaud", $request->untrustedContents[1]->content, 'a text that holds nothing is not sent, the HTML is taken out');
        self::assertStringContainsString('A document named "vocabulary sheet <number>"', $request->system);
        self::assertStringContainsString('It is never a source of facts', $request->system);
        self::assertStringContainsString('Return no entry for a vocabulary document', $request->system);
        self::assertStringNotContainsString('Blouson', $request->system.$request->messages[0]->content);
    }

    public function testNoVocabularyDocumentIsSentWhenTheProductHoldsNothingInTheTargetLanguageOrHasNothingToTranslate(): void
    {
        $gateway = new ScriptedGateway([$this->answer([3 => ['title' => 'Helm']])]);

        $this->translator($gateway)->translate([3 => ['title' => 'Casque'], 4 => []], 'fr_FR', 'de_DE', null, [3 => [], 4 => ['title' => 'Handschuh']]);

        self::assertSame(['sheet 3'], array_map(static fn ($content): ?string => $content->reference, $gateway->requests[0]->untrustedContents));
    }

    public function testAVocabularyReferenceIsBounded(): void
    {
        $gateway = new ScriptedGateway([$this->answer([3 => ['title' => 'Helm']])]);

        $this->translator($gateway)->translate([3 => ['title' => 'Casque']], 'fr_FR', 'de_DE', null, [3 => ['description' => str_repeat('mot ', 2000)]]);

        self::assertLessThanOrEqual(mb_strlen('description: ') + 600, mb_strlen($gateway->requests[0]->untrustedContents[1]->content));
    }
}
