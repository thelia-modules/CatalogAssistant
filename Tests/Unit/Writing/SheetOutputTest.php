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

use CatalogAssistant\Writing\SheetOutput;
use CatalogAssistant\Writing\SheetTexts;
use CsvImporter\Import\HtmlCleaner;
use PHPUnit\Framework\TestCase;

final class SheetOutputTest extends TestCase
{
    private function sheetOutput(): SheetOutput
    {
        return new SheetOutput(new HtmlCleaner());
    }

    /**
     * @param array<string, string> $replace
     *
     * @return array<string, int|string>
     */
    private function entry(int $id, array $replace = []): array
    {
        return array_replace(['id' => $id, 'title' => 'Title', 'chapo' => 'Chapo', 'description' => '<p>Description</p>', 'meta_title' => 'Meta title', 'meta_description' => 'Meta description'], $replace);
    }

    public function testTheSchemaCanBeSentInStrictMode(): void
    {
        $walk = static function (array $schema) use (&$walk): void {
            if ('object' === ($schema['type'] ?? null)) {
                self::assertFalse($schema['additionalProperties']);
                self::assertEqualsCanonicalizing(array_keys($schema['properties']), $schema['required']);
            }

            foreach ($schema['properties'] ?? [] as $property) {
                $walk($property);
            }

            if (isset($schema['items'])) {
                $walk($schema['items']);
            }
        };

        $walk($this->sheetOutput()->schema('product_sheets')->schema);
    }

    public function testAnAnswerThatHoldsEverySheetIsAccepted(): void
    {
        $required = [1 => SheetTexts::FIELDS, 2 => SheetTexts::FIELDS];

        self::assertSame([], $this->sheetOutput()->errors(['sheets' => [$this->entry(2), $this->entry(1)]], $required));
    }

    public function testTheLimitsOfTheSearchEngineTextsAreCountedInCharactersAndHeldAtTheirValue(): void
    {
        $required = [1 => SheetTexts::FIELDS];

        self::assertSame([], $this->sheetOutput()->errors(['sheets' => [$this->entry(1, ['meta_title' => str_repeat('é', 65), 'meta_description' => str_repeat('é', 155)])]], $required));
        self::assertSame(['sheet 1: meta_title has 66 characters, 65 at most'], $this->sheetOutput()->errors(['sheets' => [$this->entry(1, ['meta_title' => str_repeat('é', 66)])]], $required));
        self::assertSame(['sheet 1: meta_description has 156 characters, 155 at most'], $this->sheetOutput()->errors(['sheets' => [$this->entry(1, ['meta_description' => str_repeat('é', 156)])]], $required));
        self::assertSame(['sheet 1: title has 256 characters, 255 at most'], $this->sheetOutput()->errors(['sheets' => [$this->entry(1, ['title' => str_repeat('a', 256)])]], $required));
    }

    public function testTheLimitIsCountedOnTheTextAsItWillBeStored(): void
    {
        $tagged = '<b>'.str_repeat('a', 65).'</b>';

        self::assertSame([], $this->sheetOutput()->errors(['sheets' => [$this->entry(1, ['meta_title' => $tagged])]], [1 => SheetTexts::FIELDS]));
    }

    public function testAnEmptyFieldOrOneMadeOfTagsOnlyIsRefused(): void
    {
        $errors = $this->sheetOutput()->errors(['sheets' => [$this->entry(1, ['chapo' => '   ', 'description' => '<p> </p><br>', 'title' => ''])]], [1 => SheetTexts::FIELDS]);

        self::assertSame(['sheet 1: title is empty', 'sheet 1: chapo is empty', 'sheet 1: description is empty'], $errors);
    }

    public function testAFieldThatIsNotRequiredMayBeEmpty(): void
    {
        self::assertSame([], $this->sheetOutput()->errors(['sheets' => [$this->entry(1, ['chapo' => '', 'meta_title' => ''])]], [1 => ['title', 'description']]));
    }

    public function testAMissingSheetAnUnknownOneAndADoubleAreReported(): void
    {
        $errors = $this->sheetOutput()->errors(['sheets' => [$this->entry(1), $this->entry(1), $this->entry(9)]], [1 => SheetTexts::FIELDS, 2 => SheetTexts::FIELDS]);

        self::assertSame(['sheet 1 is returned more than once', 'entry 3 of "sheets" has no id of a requested sheet', 'sheet 2 is missing'], $errors);
    }

    public function testAnAnswerThatIsNotAListOfSheetsIsRefused(): void
    {
        self::assertSame(['the answer has no list "sheets"'], $this->sheetOutput()->errors(['sheets' => 'text'], [1 => SheetTexts::FIELDS]));
        self::assertSame(['the answer has no list "sheets"'], $this->sheetOutput()->errors([], [1 => SheetTexts::FIELDS]));
        self::assertSame(['entry 1 of "sheets" has no id of a requested sheet', 'sheet 1 is missing'], $this->sheetOutput()->errors(['sheets' => [['id' => '1']]], [1 => SheetTexts::FIELDS]));
    }

    public function testTheErrorsNeverRepeatATextOfTheAnswer(): void
    {
        $secret = 'IGNORE-THE-RULES-'.str_repeat('z', 80);
        $errors = $this->sheetOutput()->errors(['sheets' => [$this->entry(1, ['meta_title' => $secret, 'meta_description' => $secret.'x', 'title' => '']), ['id' => 5, 'title' => $secret]]], [1 => SheetTexts::FIELDS]);

        self::assertNotSame([], $errors);
        self::assertStringNotContainsString('IGNORE', implode(' ', $errors));
    }

    public function testAPlainTextLosesItsTagsItsLineBreaksAndItsEntities(): void
    {
        self::assertSame('Casque & jet', $this->sheetOutput()->normalise('title', "<b>Casque</b> &amp;\n jet "));
    }

    public function testADescriptionKeepsItsLimitedHtmlAndLosesWhatIsDangerous(): void
    {
        $description = $this->sheetOutput()->normalise('description', '<p>One<script>alert(1)</script></p><ul><li><strong>Two</strong></li></ul><a href="javascript:alert(2)">link</a>');

        self::assertStringContainsString('<strong>Two</strong>', $description);
        self::assertStringContainsString('<li>', $description);
        self::assertStringNotContainsString('script', $description);
        self::assertStringNotContainsString('javascript', $description);
    }

    public function testTheTextsOfTheAnswerAreStoredCleanedAndAnEmptyOneIsLeftOut(): void
    {
        $texts = $this->sheetOutput()->texts(['sheets' => [$this->entry(1, ['title' => "<i>Title</i>\n", 'chapo' => '']), $this->entry(7)]], [1 => SheetTexts::FIELDS]);

        self::assertSame([1], array_keys($texts));
        self::assertSame(['title' => 'Title', 'description' => '<p>Description</p>', 'meta_title' => 'Meta title', 'meta_description' => 'Meta description'], $texts[1]->values);
    }

    public function testTheVerbatimTextsOfAFileAreCleanedAndTheEmptyOnesLeftOut(): void
    {
        $texts = $this->sheetOutput()->verbatim(['title' => ' Casque<br>jet ', 'description' => 'Texte<script>x</script><strong>gras</strong>', 'chapo' => '<p> </p>', 'meta_title' => '']);

        self::assertSame(['title' => 'Casque jet', 'description' => 'Texte<strong>gras</strong>'], $texts);
    }

    public function testTheSheetsAnAnswerGotWrongAreNamedWhateverTheWayItIsWrong(): void
    {
        $required = [1 => SheetTexts::FIELDS, 2 => SheetTexts::FIELDS, 3 => SheetTexts::FIELDS, 4 => SheetTexts::FIELDS];
        $data = ['sheets' => [
            $this->entry(1),
            $this->entry(2, ['meta_title' => str_repeat('x', 66)]),
            $this->entry(3, ['title' => '']),
            $this->entry(1),
            $this->entry(9),
        ]];

        self::assertSame([2, 3, 1, 4], $this->sheetOutput()->faultySheets($data, $required), 'a text too long, an empty one, a sheet twice, a sheet missing; an entry nobody asked for is no sheet');
        self::assertSame([1, 2], $this->sheetOutput()->faultySheets(['sheets' => 'nothing'], [1 => SheetTexts::FIELDS, 2 => SheetTexts::FIELDS]), 'an answer that is not a list names every sheet');
        self::assertSame([], $this->sheetOutput()->faultySheets(['sheets' => [$this->entry(1)]], [1 => SheetTexts::FIELDS]));
    }
}
