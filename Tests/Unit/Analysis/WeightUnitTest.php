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

namespace CatalogAssistant\Tests\Unit\Analysis;

use CatalogAssistant\Analysis\DepositInput;
use CatalogAssistant\Analysis\Proposal;
use CatalogAssistant\Analysis\ProposalKind;
use CatalogAssistant\Profile\WeightUnit;
use CatalogAssistant\Tests\Ai\ScriptedGateway;
use CatalogAssistant\Tests\TemporaryDirectory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The catalogue keeps the weight in kilograms: a column of the weight whose header gives its unit is converted by a rule
 * the analysis adds, and the model that has none is told apart.
 */
final class WeightUnitTest extends TestCase
{
    use BuildsAnalysis;
    use TemporaryDirectory;

    #[DataProvider('headers')]
    public function testTheUnitOfAHeaderIsReadBetweenBracketsOrAsItsLastWord(string $header, ?string $unit): void
    {
        self::assertSame($unit, (new WeightUnit())->of($header));
    }

    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function headers(): iterable
    {
        yield 'grams between brackets' => ['Poids (g)', 'g'];
        yield 'grams in capitals between brackets' => ['POIDS (G)', 'g'];
        yield 'spaces inside the brackets' => ['Poids ( gr )', 'g'];
        yield 'square brackets' => ['Weight [oz]', 'oz'];
        yield 'last word' => ['Poids g', 'g'];
        yield 'after an underscore' => ['POIDS_G', 'g'];
        yield 'written in full' => ['Poids en grammes', 'g'];
        yield 'milligrams' => ['Poids (mg)', 'mg'];
        yield 'pounds' => ['Weight lb', 'lb'];
        yield 'kilograms' => ['Poids (kg)', 'kg'];
        yield 'no unit' => ['Poids', null];
        yield 'a word that ends like a unit' => ['Poids net brut', null];
        yield 'a word that only contains a unit' => ['Grammage', null];
        yield 'a unit in the middle' => ['Poids g net', null];
        yield 'with the word "en" between brackets' => ['Poids (en g)', 'g'];
        yield 'with a point after the unit' => ['Poids (gr.)', 'g'];
        yield 'with an s after the unit' => ['Poids (grs)', 'g'];
        yield 'per piece' => ['Poids unitaire g/pce', 'g'];
        yield 'the word weight and group' => ['Weight group', null];
        yield 'a word that contains gr' => ['Ingrédients', null];
        yield 'grammage again' => ['Grammage', null];
        yield 'a word that ends with the letter of a unit' => ['Packaging', null];
    }

    public function testAConversionToKilogramsIsARuleOfTheImporterThatGivesTheExpectedWeight(): void
    {
        $units = new WeightUnit();
        $factory = $this->ruleFactory();

        foreach ([['g', '1614', '1,614'], ['mg', '1500', '0,0015'], ['lb', '2', '0,907185'], ['oz', '16', '0,453592']] as [$unit, $value, $kilograms]) {
            $rule = $units->ruleFor('Poids', $unit);

            self::assertNotNull($rule, $unit);
            self::assertSame($kilograms, $factory->fromArray([$rule])->apply(['Poids' => $value], ',')->cells['Poids'], $unit);
        }

        self::assertNull($units->ruleFor('Poids', 'kg'), 'a weight in kilograms needs no rule');
    }

    public function testTheAnalysisMarksTheWeightColumnAndTheAnswerWeightCarriesTheConversion(): void
    {
        $analysis = $this->analyse($this->weightAnswer());
        $column = array_values(array_filter($analysis->proposals, static fn (Proposal $proposal): bool => ProposalKind::Column === $proposal->kind && 'Poids (g)' === $proposal->column))[0];

        self::assertSame('g', $column->details['weightUnit']);
        self::assertCount(0, array_filter($analysis->proposals, static fn (Proposal $proposal): bool => ProposalKind::Rule === $proposal->kind), 'the conversion is not a question of its own');
        self::assertSame([['type' => 'unit', 'column' => 'Poids (g)', 'from' => 'g', 'to' => 'kg']], $analysis->candidate->profile['rules']);
    }

    public function testTheConversionIsTriedAfterTheRulesTheAnalysisKeepsForTheColumn(): void
    {
        $answer = $this->weightAnswer();
        $answer['rules'] = [['rule' => ['type' => 'regex', 'column' => 'Poids (g)', 'pattern' => '/ g$/', 'replacement' => ''], 'certainty' => 0.9, 'reason' => 'The weight is followed by its unit']];

        $analysis = $this->analyse($answer, 'Poids (g)', ['HJ-1;Casque jet;CASQUES JET;1614 g;40,50', 'HJ-2;Casque jet;CASQUES JET;850 g;41,50']);
        $column = array_values(array_filter($analysis->proposals, static fn (Proposal $proposal): bool => ProposalKind::Column === $proposal->kind && 'Poids (g)' === $proposal->column))[0];

        self::assertSame('g', $column->details['weightUnit'], 'once the unit is cut off, the weight can be converted');
    }

    public function testAWeightAlreadyConvertedByTheAnswerIsNotConvertedTwice(): void
    {
        $answer = $this->weightAnswer();
        $answer['rules'] = [['rule' => ['type' => 'unit', 'column' => 'Poids (g)', 'from' => 'g', 'to' => 'kg'], 'certainty' => 0.9, 'reason' => 'The weight is in grams']];

        $analysis = $this->analyse($answer);
        $column = array_values(array_filter($analysis->proposals, static fn (Proposal $proposal): bool => ProposalKind::Column === $proposal->kind && 'Poids (g)' === $proposal->column))[0];

        self::assertArrayNotHasKey('weightUnit', $column->details);
        self::assertCount(1, array_filter($analysis->proposals, static fn (Proposal $proposal): bool => ProposalKind::Rule === $proposal->kind));
        self::assertCount(1, $analysis->candidate->profile['rules']);
    }

    public function testAWeightInKilogramsOrWithoutUnitGetsNoRule(): void
    {
        foreach (['Poids (kg)', 'Poids'] as $header) {
            $answer = $this->weightAnswer($header);

            $analysis = $this->analyse($answer, $header);

            self::assertSame([], $analysis->candidate->profile['rules'], $header);
        }
    }

    public function testAColumnThatIsNotTheWeightGetsNoRuleWhateverItsHeader(): void
    {
        $answer = $this->weightAnswer();
        $answer['columns'][3]['field'] = 'feature';
        $answer['columns'][3]['name'] = 'Poids';

        self::assertSame([], $this->analyse($answer)->candidate->profile['rules']);
    }

    public function testAWeightTheRuleCannotReadIsLeftAsItIs(): void
    {
        $analysis = $this->analyse($this->weightAnswer(), 'Poids (g)', ['HJ-1;Casque jet;CASQUES JET;lourd;40,50']);

        self::assertSame([], $analysis->candidate->profile['rules'], 'the rule would fail on the sample: it is not proposed');
    }

    public function testAModelThatHasNoRuleForAWeightInGramsIsToldApart(): void
    {
        $units = new WeightUnit();
        $model = static fn (array $rules, string $header = 'Poids (g)') => self::acmeWith(['columns' => [$header => ['field' => 'weight']], 'rules' => $rules]);

        self::assertSame([['column' => 'Poids (g)', 'unit' => 'g']], $units->unconverted($model([])));
        self::assertSame([], $units->unconverted($model([['type' => 'unit', 'column' => 'Poids (g)', 'from' => 'g', 'to' => 'kg']])));
        self::assertSame([], $units->unconverted($model([['type' => 'coefficient', 'column' => 'x', 'target' => 'Poids (g)', 'factor' => '0.001', 'decimals' => 3]])), 'a rule that writes the column converts it');
        self::assertSame([], $units->unconverted($model([], 'Poids (kg)')));
        self::assertSame([], $units->unconverted(self::acmeWith(['columns' => ['Poids (g)' => ['field' => 'feature', 'name' => 'Poids']], 'rules' => []])));
    }

    public function testTheSentencesOfTheConversionAreTranslated(): void
    {
        $french = require __DIR__.'/../../../I18n/backOffice/default-twig/fr_FR.php';
        $english = require __DIR__.'/../../../I18n/backOffice/default-twig/en_US.php';

        foreach ([WeightUnit::NOTE] as $message) {
            self::assertArrayHasKey($message, $english);
            self::assertArrayHasKey($message, $french);
            self::assertNotSame($message, $french[$message]);
            self::assertSame(substr_count($message, '%unit%'), substr_count($french[$message], '%unit%'), 'the French sentence keeps the unit');
        }
    }

    /**
     * @param array<string, mixed> $profile
     */
    private static function acmeWith(array $profile): \CatalogAssistant\Supplier\SupplierModelDefinition
    {
        $data = self::acmeData();
        $data['profile'] = ['version' => 2, 'sheet' => null, 'grouping' => null, 'defaultCombination' => null] + $profile;

        return \CatalogAssistant\Supplier\SupplierModelDefinition::fromArray($data);
    }

    /**
     * @return array<string, mixed>
     */
    private function weightAnswer(string $weightHeader = 'Poids (g)'): array
    {
        $column = static fn (string $name, string $field, ?string $locale = null): array => ['column' => $name, 'field' => $field, 'name' => null, 'locale' => $locale, 'certainty' => 0.95, 'reason' => 'The header says so'];

        return [
            'files' => [['file' => 0, 'role' => 'price', 'layout' => 'wide', 'key' => 'Référence', 'nameColumn' => null, 'valueColumn' => null, 'keep' => null]],
            'decimalSeparator' => ',',
            'columns' => [$column('Référence', 'reference'), $column('Désignation', 'title', 'fr_FR'), $column('Famille', 'category'), $column($weightHeader, 'weight'), $column('Prix achat', 'price')],
            'rules' => [],
            'grouping' => null,
            'defaultCategory' => null,
        ];
    }

    /**
     * @param array<string, mixed> $answer
     * @param list<string>|null    $lines  the lines of the file, the weight in the fourth column
     */
    private function analyse(array $answer, string $weightHeader = 'Poids (g)', ?array $lines = null): \CatalogAssistant\Analysis\FileAnalysis
    {
        $lines ??= ['HJ-1;Casque jet;CASQUES JET;1614;40,50', 'HJ-2;Casque jet;CASQUES JET;850;41,50', 'HJ-3;Gants;GANTS ETE;;20,00'];

        $path = $this->writeFile('tarif.csv', "Référence;Désignation;Famille;$weightHeader;Prix achat\n".implode("\n", $lines)."\n");
        $gateway = new ScriptedGateway([ScriptedGateway::structured($answer)]);

        return $this->fileAnalyzer($gateway)->analyse('New supplier', [new DepositInput($path, 'tarif.csv')], $this->shop(), 'fr_FR', 0.8, ['Promotions']);
    }
}
