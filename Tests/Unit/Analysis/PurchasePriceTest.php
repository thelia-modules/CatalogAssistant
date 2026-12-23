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
use CatalogAssistant\Analysis\FileAnalysis;
use CatalogAssistant\Analysis\InvalidAnswer;
use CatalogAssistant\Analysis\Proposal;
use CatalogAssistant\Analysis\ProposalKind;
use CatalogAssistant\Analysis\Question;
use CatalogAssistant\Analysis\SeriesArranger;
use CatalogAssistant\Profile\PurchasePrice;
use CatalogAssistant\Tests\Ai\ScriptedGateway;
use CatalogAssistant\Tests\TemporaryDirectory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A price column that says it is the price of the supplier is never imported as the selling price without a word of the
 * merchant: the analysis marks its question, which is never accepted in a block, and the coefficient it can carry is a
 * rule of the importer.
 */
final class PurchasePriceTest extends TestCase
{
    use BuildsAnalysis;
    use TemporaryDirectory;

    #[DataProvider('headers')]
    public function testAHeaderThatSaysPurchasePriceIsRecognised(string $header, bool $purchase): void
    {
        self::assertSame($purchase, (new PurchasePrice())->looksLikeOne($header), $header);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function headers(): iterable
    {
        yield 'prix achat' => ['Prix achat', true];
        yield 'prix d\'achat HT' => ['Prix d\'achat HT', true];
        yield 'in capitals with an accent' => ['PRIX D\'ACHAT NET', true];
        yield 'purchase price' => ['Purchase price', true];
        yield 'net dealer price' => ['Net dealer price', true];
        yield 'dealer price ex tax' => ['Dealer price excl. VAT', true];
        yield 'cost' => ['Unit cost', true];
        yield 'coût with an accent' => ['Coût HT', true];
        yield 'price of the reseller' => ['Prix revendeur HT', true];
        yield 'price of the supplier' => ['Prix fournisseur', true];
        yield 'wholesale' => ['Wholesale price', true];
        yield 'with underscores' => ['PRIX_ACHAT_HT', true];
        yield 'the initials of the purchase price' => ['PAHT', true];
        yield 'purchase price in one word with capitals' => ['PrixAchat', true];
        yield 'purchase price in one word with a tax' => ['PrixAchatHT', true];
        yield 'initials with dots' => ['P.A.', true];
        yield 'initials with dots and a tax' => ['P.A. HT', true];
        yield 'buy price' => ['Buy price', true];
        yield 'trade price' => ['Trade price', true];
        yield 'price for professionals' => ['Prix pro', true];
        yield 'net alone' => ['Net', true];
        yield 'net price' => ['Prix net', true];
        yield 'selling price' => ['Prix de vente', false];
        yield 'public price' => ['Prix public TTC', false];
        yield 'retail price' => ['Retail price', false];
        yield 'price alone' => ['Price', false];
        yield 'price in French' => ['Prix', false];
        yield 'a word that contains a keyword' => ['Prix Pantalon', false];
        yield 'a word that ends like a keyword' => ['Prix grossiste', false];
        yield 'tax inclusive only' => ['PVC TTC', false];
        yield 'selling price with a net' => ['Prix de vente net', false];
        yield 'selling price ex tax' => ['Prix de vente HT', false];
        yield 'public price with a net' => ['Prix public net', false];
        yield 'public price ex tax' => ['Prix public HT', false];
        yield 'recommended price' => ['Prix conseillé', false];
        yield 'recommended selling price' => ['Prix de vente conseillé HT', false];
        yield 'recommended price with a net' => ['Prix conseillé net', false];
        yield 'the initials of the recommended price' => ['PVC HT net', false];
        yield 'retail with a net' => ['Net retail price', false];
        yield 'retail ex tax' => ['Retail price HT', false];
        yield 'selling with a net' => ['Selling price net', false];
        yield 'selling in capitals' => ['SELLING PRICE', false];
    }

    public function testTheReasonOfTheAiIsNotReadBecauseItRepeatsTheQuestionItWasAsked(): void
    {
        $analysis = $this->analyse('Prix', 'price', [], 'The purchase price of the supplier');

        self::assertArrayNotHasKey(Proposal::PURCHASE_PRICE, $this->column($analysis, 'Prix')->details);
        self::assertFalse((new PurchasePrice())->looksLikeOne('Tarif'));
    }

    public function testACoefficientIsAcceptedFromOneToTenOnly(): void
    {
        $prices = new PurchasePrice();

        foreach (['1', '1.0', '1,8', '10', '9.999999'] as $factor) {
            self::assertSame('coefficient', $prices->ruleFor('Prix achat', $factor, null)['type'], $factor);
        }

        foreach (['0.99', '0.8', '10.1', '18', '100'] as $factor) {
            try {
                $prices->ruleFor('Prix achat', $factor, null);
                self::fail('The factor '.$factor.' must be refused.');
            } catch (InvalidAnswer $refused) {
                self::assertSame('The factor is a number from 1 to 10, like 1.8.', $refused->getMessage());
            }
        }
    }

    public function testACoefficientOnlyCountsOnTheColumnItWritesTheRulesOfTheColumnsAreNotMixedUp(): void
    {
        $prices = new PurchasePrice();
        $inPlace = ['type' => 'coefficient', 'column' => 'Prix achat', 'factor' => '1.8'];
        $elsewhere = ['type' => 'coefficient', 'column' => 'Prix achat', 'target' => 'Prix vente', 'factor' => '1.8'];

        self::assertTrue($prices->isPriced('Prix achat', [$inPlace]));
        self::assertFalse($prices->isPriced('Prix achat', [$elsewhere]), 'the column that is read stays raw');
        self::assertTrue($prices->isPriced('Prix vente', [$elsewhere]), 'the column that is written is priced');
        self::assertFalse($prices->isPriced('Prix achat', [['type' => 'regex', 'column' => 'Prix achat', 'pattern' => '/x/', 'replacement' => '']]));
    }

    public function testACoefficientIsAlwaysAfterTheRulesThatCleanItsColumn(): void
    {
        $prices = new PurchasePrice();
        $coefficient = $prices->ruleFor('Prix achat', '1.8', null);
        $clean = ['type' => 'regex', 'column' => 'Prix achat', 'pattern' => '/ EUR$/', 'replacement' => ''];
        $other = ['type' => 'regex', 'column' => 'Poids', 'pattern' => '/ kg$/', 'replacement' => ''];

        self::assertSame([$other, $clean, $coefficient], $prices->coefficientsLast([$other, $coefficient, $clean]));
        self::assertSame([$clean, $coefficient, $other], $prices->coefficientsLast([$coefficient, $clean, $other]));
        self::assertSame([$clean, $coefficient], $prices->coefficientsLast([$clean, $coefficient]));
        self::assertSame([$other, $coefficient], $prices->coefficientsLast([$other, $coefficient]), 'a rule of another column does not move it');

        $cells = ['Prix achat' => '40,50 EUR'];
        $set = $this->ruleFactory();

        self::assertSame('72,90', $set->fromArray($prices->coefficientsLast([$coefficient, $clean]))->apply($cells, ',')->cells['Prix achat'], 'the importer reads the cleaned cell');
        self::assertNull($set->fromArray([$coefficient, $clean])->apply($cells, ',')->cells, 'in the other order the importer refuses the cell');
    }

    public function testTheCoefficientIsARuleOfTheImporterThatGivesTheSellingPrice(): void
    {
        $prices = new PurchasePrice();
        $factory = $this->ruleFactory();

        $plain = $prices->ruleFor('Prix achat', '1,8', null);
        $ending = $prices->ruleFor('Prix achat', '1.8', '0,90');

        self::assertSame(['type' => 'coefficient', 'column' => 'Prix achat', 'factor' => '1.8'], $plain);
        self::assertSame(['type' => 'coefficient', 'column' => 'Prix achat', 'factor' => '1.8', 'ending' => '0.90'], $ending);
        self::assertSame('72,90', $factory->fromArray([$plain])->apply(['Prix achat' => '40,50'], ',')->cells['Prix achat']);
        self::assertSame('73,90', $factory->fromArray([$ending])->apply(['Prix achat' => '40,95'], ',')->cells['Prix achat'], 'rounded up to the ending');
    }

    #[DataProvider('refusedCoefficients')]
    public function testACoefficientThatIsNotAPositiveNumberIsRefused(mixed $factor, mixed $ending): void
    {
        $this->expectException(InvalidAnswer::class);

        (new PurchasePrice())->ruleFor('Prix achat', $factor, $ending);
    }

    /**
     * @return iterable<string, array{mixed, mixed}>
     */
    public static function refusedCoefficients(): iterable
    {
        yield 'no factor' => [null, null];
        yield 'empty factor' => ['', null];
        yield 'zero' => ['0', null];
        yield 'under one' => ['0.8', null];
        yield 'above ten' => ['18', null];
        yield 'negative' => ['-2', null];
        yield 'text' => ['twice', null];
        yield 'an ending that is not below one' => ['1.8', '1.5'];
        yield 'an ending that is text' => ['1.8', 'x'];
    }

    public function testAPurchasePriceColumnIsMarkedAndMappedButNeverTurnedIntoASellingPrice(): void
    {
        $analysis = $this->analyse('Prix achat');
        $price = $this->column($analysis, 'Prix achat');

        self::assertTrue($price->details[Proposal::PURCHASE_PRICE]);
        self::assertTrue($price->mustBeAnswered());
        self::assertSame(0.95, $price->certainty, 'the AI is sure of the column: the question is asked anyway');
        self::assertSame('price', $analysis->candidate->profile['columns']['Prix achat']['field'], 'the column is mapped as the AI proposed');
        self::assertSame([], $analysis->candidate->profile['rules'], 'no margin is invented');
    }

    public function testAPromoPriceColumnIsMarkedToo(): void
    {
        self::assertTrue($this->column($this->analyse('Prix achat promo', 'promo_price'), 'Prix achat promo')->mustBeAnswered());
    }

    public function testAColumnThatIsNotMarkedWhenTheHeaderIsASellingPrice(): void
    {
        self::assertArrayNotHasKey(Proposal::PURCHASE_PRICE, $this->column($this->analyse('Prix de vente'), 'Prix de vente')->details);
        self::assertArrayNotHasKey(Proposal::PURCHASE_PRICE, $this->column($this->analyse('Prix'), 'Prix')->details);
    }

    public function testAColumnThatIsNotAPriceIsNeverMarkedWhateverItsHeader(): void
    {
        $analysis = $this->analyse('Prix achat', 'feature');

        self::assertArrayNotHasKey(Proposal::PURCHASE_PRICE, $this->column($analysis, 'Prix achat')->details);
    }

    public function testACoefficientTheAnalysisProposesOnTheColumnCoversItButTheColumnStaysMarked(): void
    {
        $rule = ['rule' => ['type' => 'coefficient', 'column' => 'Prix achat', 'factor' => '1.8', 'ending' => '0.90'], 'certainty' => 0.9, 'reason' => 'The selling price is 1.8 times the purchase price'];

        $price = $this->column($this->analyse('Prix achat', 'price', [$rule]), 'Prix achat');

        self::assertTrue($price->isPurchasePrice(), 'the coefficient is a question the merchant can refuse');
        self::assertTrue($price->details[Proposal::PRICED_BY_RULE]);
        self::assertFalse($price->mustBeAnswered(), 'asked like the others while the coefficient stands');
        self::assertTrue((new Question(1, 1, 1, $price, 'open', null))->isAcceptableInBlock(0.5));
        self::assertTrue($price->withoutCoefficient()->mustBeAnswered(), 'refused, the question must be answered');
    }

    public function testACoefficientThatWritesAnotherColumnDoesNotCoverTheColumnItReads(): void
    {
        $rule = ['rule' => ['type' => 'coefficient', 'column' => 'Prix achat', 'target' => 'Prix vente', 'factor' => '1.8'], 'certainty' => 0.9, 'reason' => 'The selling price is 1.8 times the purchase price'];

        $price = $this->column($this->analyse('Prix achat', 'price', [$rule]), 'Prix achat');

        self::assertTrue($price->mustBeAnswered(), 'the column mapped as the price is still raw');
    }

    public function testAPurchasePriceIsAlwaysAnsweredByTheMerchantWhateverTheThresholdOrTheLimit(): void
    {
        $price = $this->column($this->analyse('Prix achat'), 'Prix achat');
        $question = new Question(1, 1, 1, $price, 'open', null);

        self::assertFalse($question->isAcceptableInBlock(0.5), 'never accepted in a block');

        $others = array_map(static fn (int $number): Proposal => new Proposal(ProposalKind::Family, 'FAMILY '.$number, 'Famille', [], ['category' => 'Casques'], [], 0.9, 'Reason', 100 + $number), range(1, 5));

        $arranged = (new SeriesArranger())->arrange([...$others, $price], 0.8, 0);

        self::assertSame([$price], $arranged['questions'], 'asked even when the series is full');
        self::assertCount(5, $arranged['overflow']);
    }

    public function testTheSentencesOfThePurchasePriceAreTranslatedAndKeepTheirPlaceholders(): void
    {
        $french = require __DIR__.'/../../../I18n/backOffice/default-twig/fr_FR.php';
        $english = require __DIR__.'/../../../I18n/backOffice/default-twig/en_US.php';
        $messages = [
            PurchasePrice::NOTE,
            'The selling price, as it stands',
            'Do not import the price',
            'Selling price: the purchase price multiplied by %factor%',
            'Apply a coefficient',
            'Coefficient (the selling price is the purchase price times it)',
            'Rounded up to the ending (optional, like 0.90)',
            '%count% column(s) that look like a purchase price have no answer: the proposed answers never answer them',
            'This column looks like a purchase price: say that it is imported as it stands, or give the coefficient that makes the selling price.',
            'The factor is a number from 1 to 10, like 1.8.',
            'The ending is a fraction below one, like 0.90.',
        ];

        foreach ($messages as $message) {
            self::assertArrayHasKey($message, $english, $message);
            self::assertArrayHasKey($message, $french, $message);
            self::assertNotSame($message, $french[$message], $message);

            foreach (['%factor%', '%count%'] as $placeholder) {
                self::assertSame(substr_count($message, $placeholder), substr_count($french[$message], $placeholder), $message);
            }
        }
    }

    private function column(FileAnalysis $analysis, string $header): Proposal
    {
        return array_values(array_filter($analysis->proposals, static fn (Proposal $proposal): bool => ProposalKind::Column === $proposal->kind && $header === $proposal->column))[0];
    }

    /**
     * @param list<array<string, mixed>> $rules
     */
    private function analyse(string $header, string $field = 'price', array $rules = [], string $reason = 'The header says so'): FileAnalysis
    {
        $column = static fn (string $name, string $target, ?string $locale = null, ?string $named = null): array => ['column' => $name, 'field' => $target, 'name' => $named, 'locale' => $locale, 'certainty' => 0.95, 'reason' => $reason];
        $answer = [
            'files' => [['file' => 0, 'role' => 'price', 'layout' => 'wide', 'key' => 'Référence', 'nameColumn' => null, 'valueColumn' => null, 'keep' => null]],
            'decimalSeparator' => ',',
            'columns' => [$column('Référence', 'reference'), $column('Désignation', 'title', 'fr_FR'), $column('Famille', 'category'), $column($header, $field, null, 'feature' === $field ? 'Prix' : null)],
            'rules' => $rules,
            'grouping' => null,
            'defaultCategory' => null,
        ];
        $path = $this->writeFile('tarif.csv', "Référence;Désignation;Famille;$header\nHJ-1;Casque jet;CASQUES JET;40,50\nHJ-2;Casque jet;CASQUES JET;41,50\n");

        return $this->fileAnalyzer(new ScriptedGateway([ScriptedGateway::structured($answer)]))->analyse('New supplier', [new DepositInput($path, 'tarif.csv')], $this->shop(), 'fr_FR', 0.8, ['Promotions']);
    }
}
