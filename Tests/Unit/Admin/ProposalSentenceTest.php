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

namespace CatalogAssistant\Tests\Unit\Admin;

use CatalogAssistant\Admin\Presenter\ProposalSentence;
use CatalogAssistant\Analysis\Proposal;
use CatalogAssistant\Analysis\ProposalKind;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\Loader\ArrayLoader;
use Symfony\Component\Translation\Translator;

/**
 * A rule, a grouping or a line to leave out is told in a sentence of the language of the page, never as the technical
 * description the analysis keeps.
 */
final class ProposalSentenceTest extends TestCase
{
    private const DOMAIN = 'catalogassistant.bo.default-twig';

    private function sentence(string $locale, Proposal $proposal): string
    {
        $translator = new Translator($locale);
        $translator->addLoader('array', new ArrayLoader());
        $translator->addResource('array', require __DIR__.'/../../../I18n/backOffice/default-twig/'.$locale.'.php', $locale, self::DOMAIN);

        $sentence = (new ProposalSentence($translator))->of($proposal);

        return $translator->trans($sentence['label'], $sentence['parameters'], self::DOMAIN);
    }

    private static function proposal(ProposalKind $kind, array $details, array $parameters = []): Proposal
    {
        return new Proposal($kind, 'subject', 'Column', $parameters, ['accept' => true], [], 0.8, 'Because', 3, false, $details);
    }

    /**
     * @return iterable<string, array{Proposal, string, string}>
     */
    public static function sentences(): iterable
    {
        $unit = ['type' => 'unit', 'column' => 'Weight (g)', 'from' => 'g', 'to' => 'kg'];
        $map = ['type' => 'map', 'column' => 'Color', 'values' => ['Noir' => 'Black', 'Blanc' => 'White', 'Bleu' => 'Blue']];

        yield 'unit' => [self::proposal(ProposalKind::Rule, ['rule' => $unit]), 'Convertir les valeurs de la colonne « Weight (g) » des grammes en kilogrammes', 'Convert the values of the column "Weight (g)" from grams to kilograms'];
        yield 'map' => [self::proposal(ProposalKind::Rule, ['rule' => $map]), 'Remplacer 3 valeurs de la colonne « Color » : « Noir » par « Black », « Blanc » par « White », « Bleu » par « Blue »', 'Replace 3 values of the column "Color": "Noir" by "Black", "Blanc" by "White", "Bleu" by "Blue"'];
        yield 'one value' => [self::proposal(ProposalKind::Rule, ['rule' => ['type' => 'map', 'column' => 'Color', 'values' => ['Noir' => 'Black']]]), 'Remplacer une valeur de la colonne « Color » : « Noir » par « Black »', 'Replace a value of the column "Color": "Noir" by "Black"'];
        yield 'many values' => [self::proposal(ProposalKind::Rule, ['rule' => ['type' => 'map', 'column' => 'Color', 'values' => ['a' => '1', 'b' => '2', 'c' => '3', 'd' => '4', 'e' => '5', 'f' => '6', 'g' => '7']]]), 'Remplacer 7 valeurs de la colonne « Color » : « a » par « 1 », « b » par « 2 », « c » par « 3 », « d » par « 4 », « e » par « 5 » et 2 de plus', 'Replace 7 values of the column "Color": "a" by "1", "b" by "2", "c" by "3", "d" by "4", "e" by "5" and 2 more'];
        yield 'coefficient' => [self::proposal(ProposalKind::Rule, ['rule' => ['type' => 'coefficient', 'column' => 'Price', 'factor' => '1.5', 'ending' => '0.90']]), 'Multiplier les valeurs de la colonne « Price » par 1.5 et les terminer par 0.90', 'Multiply the values of the column "Price" by 1.5 and end them with 0.90'];
        yield 'filter out' => [self::proposal(ProposalKind::Rule, ['rule' => ['type' => 'filter', 'column' => 'Ref', 'notIn' => ['TOTAL'], 'reason' => 'x']]), 'Écarter les lignes dont la colonne « Ref » contient : "TOTAL"', 'Leave out the lines whose column "Ref" holds: "TOTAL"'];
        yield 'parent column' => [self::proposal(ProposalKind::Grouping, ['grouping' => ['parentColumn' => 'Parent']]), 'Regrouper les lignes en produits selon la colonne « Parent »', 'Gather the lines into products by the column "Parent"'];
        yield 'key columns' => [self::proposal(ProposalKind::Grouping, ['grouping' => ['keyColumns' => ['Model', 'Color'], 'prefix' => '']]), 'Regrouper les lignes en produits selon les colonnes "Model", "Color"', 'Gather the lines into products by the columns "Model", "Color"'];
        yield 'pattern' => [self::proposal(ProposalKind::Grouping, ['grouping' => ['parentColumn' => 'Parent 2'], 'rule' => ['type' => 'regex', 'column' => 'Ref', 'target' => 'Parent 2', 'pattern' => '/^(\w+)-/', 'replacement' => '$1']]), 'Regrouper les lignes en produits : le produit se lit dans la colonne « Ref » (expression régulière /^(\w+)-/)', 'Gather the lines into products: the product is read in the column "Ref" (regular expression /^(\w+)-/)'];
        yield 'spaces' => [self::proposal(ProposalKind::Rule, ['rule' => ['type' => 'regex', 'column' => 'Weight (g)', 'pattern' => '/\s+/', 'replacement' => '']]), 'Retirer les espaces des valeurs de la colonne « Weight (g) »', 'Remove the spaces from the values of the column "Weight (g)"'];
        yield 'regex removed' => [self::proposal(ProposalKind::Rule, ['rule' => ['type' => 'regex', 'column' => 'Ref', 'pattern' => '/-X$/', 'replacement' => '']]), 'Retirer des valeurs de la colonne « Ref » ce qui correspond à l\'expression régulière /-X$/', 'Remove from the values of the column "Ref" what matches the regular expression /-X$/'];
        yield 'regex replaced' => [self::proposal(ProposalKind::Rule, ['rule' => ['type' => 'regex', 'column' => 'Ref', 'pattern' => '/^A/', 'replacement' => 'B']]), 'Remplacer dans les valeurs de la colonne « Ref » ce qui correspond à l\'expression régulière /^A/ par « B »', 'Replace in the values of the column "Ref" what matches the regular expression /^A/ by "B"'];
        yield 'coefficient to another column' => [self::proposal(ProposalKind::Rule, ['rule' => ['type' => 'coefficient', 'column' => 'Cost', 'target' => 'Price', 'factor' => '1.8', 'decimals' => 0]]), 'Multiplier les valeurs de la colonne « Cost » par 1.8 (le résultat est écrit dans la colonne « Price »; arrondi à 0 décimales)', 'Multiply the values of the column "Cost" by 1.8 (the result is written in the column "Price"; rounded to 0 decimals)'];
        yield 'case with exceptions' => [self::proposal(ProposalKind::Rule, ['rule' => ['type' => 'case', 'column' => 'Name', 'keep' => ['USB', 'LED']]]), 'Écrire les valeurs de la colonne « Name » en minuscules, avec une majuscule au premier mot (laissées telles quelles : "USB", "LED")', 'Write the values of the column "Name" in lower case, with a capital on the first word (left as they are: "USB", "LED")'];
        yield 'line to leave out' => [self::proposal(ProposalKind::SkippedLine, [], ['%value%' => 'TOTAL', '%column%' => 'Ref', '%description%' => 'This line looks like a total']), 'Écarter la ligne « TOTAL » de la colonne « Ref » : Cette ligne ressemble à un total', 'Leave out the line "TOTAL" of the column "Ref": This line looks like a total'];
    }

    #[DataProvider('sentences')]
    public function testTheSentenceIsInTheLanguageOfThePageAndHoldsNoTechnicalText(Proposal $proposal, string $french, string $english): void
    {
        $inFrench = $this->sentence('fr_FR', $proposal);
        $inEnglish = $this->sentence('en_US', $proposal);

        self::assertStringStartsWith($french, $inFrench);
        self::assertStringStartsWith($english, $inEnglish);

        foreach (['values=', 'from=', 'to=', 'the columns "', 'type='] as $technical) {
            self::assertStringNotContainsString($technical, $inFrench);
        }
    }

    public function testAValueTheAiWroteIsCutInTheSentence(): void
    {
        $long = str_repeat('x', 300);
        $proposal = self::proposal(ProposalKind::Rule, ['rule' => ['type' => 'map', 'column' => $long, 'values' => [$long => $long]]]);

        $sentence = $this->sentence('en_US', $proposal);

        self::assertLessThan(500, mb_strlen($sentence));
        self::assertStringContainsString('…', $sentence);
    }

    public function testAProposalWithNothingToBuildASentenceFromKeepsTheSentenceOfItsKind(): void
    {
        $proposal = self::proposal(ProposalKind::Rule, [], ['%column%' => 'Weight', '%description%' => 'unit, from=g']);

        self::assertSame(ProposalKind::Rule->template(), (new ProposalSentence(new Translator('fr_FR')))->of($proposal)['label']);
    }

    public function testTheReasonOfALineToLeaveOutIsTranslatedAndTheReasonOfTheAiIsKept(): void
    {
        $translator = new Translator('fr_FR');
        $translator->addLoader('array', new ArrayLoader());
        $translator->addResource('array', require __DIR__.'/../../../I18n/backOffice/default-twig/fr_FR.php', 'fr_FR', self::DOMAIN);
        $sentences = new ProposalSentence($translator);

        $line = new Proposal(ProposalKind::SkippedLine, 'TOTAL', 'Ref', [], ['accept' => true], [], 0.9, 'This line looks like a total', 1);
        $rule = self::proposal(ProposalKind::Rule, []);

        self::assertSame('Cette ligne ressemble à un total', $sentences->reason($line));
        self::assertSame('Because', $sentences->reason($rule));
    }
}
