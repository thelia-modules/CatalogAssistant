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

use CatalogAssistant\Ai\AiCallFailed;
use CatalogAssistant\Ai\AiFailureReason;
use CatalogAssistant\Ai\StructuredCaller;
use CatalogAssistant\Analysis\NewValueResolver;
use CatalogAssistant\Analysis\ProfileRows;
use CatalogAssistant\Analysis\ProposalKind;
use CatalogAssistant\Analysis\ShopIndex;
use CatalogAssistant\Analysis\ValueMatcher;
use CatalogAssistant\Profile\ProfileGenerator;
use CatalogAssistant\Tests\Ai\ScriptedGateway;
use CatalogAssistant\Tests\TemporaryDirectory;
use CsvImporter\Mapping\MappingValidator;
use PHPUnit\Framework\TestCase;
use Thelia\Domain\Ai\Exception\AiBudgetExceededException;
use Thelia\Domain\Ai\Exception\InactiveAiUsageException;
use Thelia\Domain\Ai\UntrustedSource;

final class NewValueResolverTest extends TestCase
{
    use BuildsAnalysis;
    use TemporaryDirectory;

    private function index(): ShopIndex
    {
        return new ShopIndex($this->shop(), ['Promotions']);
    }

    public function testAFileWithoutAnyNewValueCostsNoRequest(): void
    {
        $gateway = new ScriptedGateway([]);

        $resolution = $this->resolver($gateway)->resolve($this->acme(), $this->deposit($this->knownLines()), $this->index(), 'fr_FR');

        self::assertSame([], $gateway->requests);
        self::assertSame([], $resolution->proposals);
        self::assertSame(0, $resolution->requests);
        self::assertEquals($this->acme(), $resolution->model);
    }

    public function testANewFamilyOfAnAbsentCategoryIsOneRequestAndOneQuestionToCreateThePath(): void
    {
        $lines = [...$this->knownLines(), ...array_map(static fn (int $number): string => \sprintf('BL-%d-M;Blouson %d;BLOUSONS HIVER;M;80,00', $number, $number), range(1, 12))];
        $gateway = new ScriptedGateway([self::matchesAnswer([['id' => 1, 'target' => 'Blousons > Hiver', 'alternatives' => [], 'certainty' => 0.9, 'reason' => 'Winter jackets']])]);

        $resolution = $this->resolver($gateway)->resolve($this->acme(), $this->deposit($lines), $this->index(), 'fr_FR');

        self::assertCount(1, $gateway->requests);
        self::assertSame(ValueMatcher::USAGE, $gateway->requests[0]->usageId);
        self::assertSame(1, $resolution->requests);
        self::assertCount(1, $resolution->proposals);

        $question = $resolution->proposals[0];

        self::assertSame(ProposalKind::Family, $question->kind);
        self::assertSame('BLOUSONS HIVER', $question->subject);
        self::assertSame(['category' => 'Blousons > Hiver'], $question->answer);
        self::assertTrue($question->creates, 'the category is not in the shop: the path to create is asked, whatever the certainty');
        self::assertSame(12, $question->rows);
        self::assertSame(0.9, $question->certainty);
        self::assertSame('Winter jackets', $question->reason);
        self::assertSame('Famille', $question->column);
        self::assertEquals($this->acme(), $resolution->model, 'nothing is written in the model before the answer');
    }

    public function testOnlyTheNewValuesAreSentToTheAi(): void
    {
        $lines = [...$this->knownLines(), 'X-1-M;Blouson;BLOUSONS HIVER;M;80,00', 'X-2-3XL;Blouson;CASQUES JET;3XL;80,00'];
        $gateway = new ScriptedGateway([self::matchesAnswer([
            ['id' => 1, 'target' => 'Blousons > Hiver', 'alternatives' => [], 'certainty' => 0.9, 'reason' => 'Jackets'],
            ['id' => 2, 'target' => '2XL', 'alternatives' => [], 'certainty' => 0.9, 'reason' => 'Same size'],
        ])]);

        $this->resolver($gateway)->resolve($this->acme(), $this->deposit($lines), $this->index(), 'fr_FR');

        $sent = $gateway->requests[0]->untrustedContents[0]->content;

        self::assertStringContainsString('BLOUSONS HIVER', $sent);
        self::assertStringContainsString('3XL', $sent);
        self::assertStringNotContainsString('CASQUES JET', $sent, 'a family of the dictionary is not asked again');
        self::assertStringNotContainsString('"value":"S"', $sent, 'a size the shop holds is not asked');
        self::assertStringNotContainsString('XXL', $sent, 'a size of the dictionary is not asked');
        self::assertSame(UntrustedSource::Document, $gateway->requests[0]->untrustedContents[0]->source);
    }

    public function testAMatchTheAiIsSureOfGoesIntoTheDictionariesWithoutAQuestion(): void
    {
        $lines = [...$this->knownLines(), 'X-1-M;Casque;CASQUES MODULABLES;3XL;80,00'];
        $gateway = new ScriptedGateway([self::matchesAnswer([
            ['id' => 1, 'target' => 'casques > jet', 'alternatives' => [], 'certainty' => 0.85, 'reason' => 'Flip-up helmets'],
            ['id' => 2, 'target' => '2xl', 'alternatives' => [], 'certainty' => 0.95, 'reason' => 'Same size'],
        ])]);

        $resolution = $this->resolver($gateway)->resolve($this->acme(), $this->deposit($lines), $this->index(), 'fr_FR');

        self::assertSame([], $resolution->proposals);
        self::assertSame('Casques > Jet', $resolution->model->dictionaries['families']['CASQUES MODULABLES'], 'the path is the one the shop writes');
        self::assertSame('2XL', $resolution->model->dictionaries['attributeValues']['Taille']['3XL']);
        self::assertContains(['type' => 'map', 'column' => 'Famille', 'values' => ['CASQUES JET' => 'Casques > Jet', 'GANTS ETE' => 'Gants > Été', 'CASQUES MODULABLES' => 'Casques > Jet']], $resolution->model->profile['rules'], 'the import applies what the dictionary says');
        self::assertCount(2, $resolution->applied);
    }

    public function testAMatchUnderTheThresholdIsAQuestionAndAtTheThresholdItIsNot(): void
    {
        $lines = [...$this->knownLines(), 'X-1-M;Casque;CASQUES MODULABLES;M;80,00', 'X-2-M;Gants;GANTS HIVER;M;80,00'];
        $gateway = new ScriptedGateway([self::matchesAnswer([
            ['id' => 1, 'target' => 'Gants > Été', 'alternatives' => ['Casques > Jet'], 'certainty' => 0.79, 'reason' => 'Maybe gloves'],
            ['id' => 2, 'target' => 'Gants > Été', 'alternatives' => [], 'certainty' => 0.8, 'reason' => 'Gloves'],
        ])]);

        $resolution = $this->resolver($gateway)->resolve($this->acme(), $this->deposit($lines), $this->index(), 'fr_FR');

        self::assertCount(1, $resolution->proposals);
        self::assertSame(0.79, $resolution->proposals[0]->certainty);
        self::assertSame(['Casques > Jet'], $resolution->proposals[0]->choices);
        self::assertSame('CASQUES MODULABLES', $resolution->proposals[0]->subject);
        self::assertArrayHasKey('GANTS HIVER', $resolution->model->dictionaries['families']);
        self::assertArrayNotHasKey('CASQUES MODULABLES', $resolution->model->dictionaries['families']);
    }

    public function testANewValueOfAnAttributeThatMatchesNothingIsAlwaysAQuestion(): void
    {
        $lines = [...$this->knownLines(), 'X-1-3XL;Casque;CASQUES JET;3XL;80,00'];
        $gateway = new ScriptedGateway([self::matchesAnswer([['id' => 1, 'target' => null, 'alternatives' => [], 'certainty' => 0.99, 'reason' => 'No such size']])]);

        $resolution = $this->resolver($gateway)->resolve($this->acme(), $this->deposit($lines), $this->index(), 'fr_FR');

        self::assertCount(1, $resolution->proposals);
        self::assertSame(ProposalKind::AttributeValue, $resolution->proposals[0]->kind);
        self::assertSame(['value' => '3XL'], $resolution->proposals[0]->answer, 'the value is kept as it is unless the merchant says otherwise');
        self::assertSame(['attribute' => 'Taille', 'isNew' => true], $resolution->proposals[0]->details);
    }

    public function testTheValuesOfAnAttributeTheShopDoesNotHoldAreNotAsked(): void
    {
        $data = self::acmeData();
        $data['profile']['columns']['Taille']['name'] = 'Couleur';
        $model = \CatalogAssistant\Supplier\SupplierModelDefinition::fromArray($data);
        $gateway = new ScriptedGateway([]);

        $resolution = $this->resolver($gateway)->resolve($model, $this->deposit([...$this->knownLines(), 'X-1-M;Casque;CASQUES JET;Violet;80,00']), $this->index(), 'fr_FR');

        self::assertSame([], $gateway->requests);
        self::assertSame([], $resolution->proposals);
    }

    public function testAFamilyTheAiSendsToAnExcludedCategoryIsRefusedThenAskedAgain(): void
    {
        $lines = [...$this->knownLines(), 'X-1-M;Casque;SOLDES;M;80,00'];
        $gateway = new ScriptedGateway([
            self::matchesAnswer([['id' => 1, 'target' => 'Promotions > Soldes', 'alternatives' => [], 'certainty' => 0.9, 'reason' => 'On sale']]),
            self::matchesAnswer([['id' => 1, 'target' => 'Casques > Jet', 'alternatives' => [], 'certainty' => 0.5, 'reason' => 'Helmets']]),
        ]);

        $resolution = $this->resolver($gateway)->resolve($this->acme(), $this->deposit($lines), $this->index(), 'fr_FR');

        self::assertCount(2, $gateway->requests);
        self::assertStringContainsString('excluded', $gateway->requests[1]->messages[1]->content);
        self::assertSame(['category' => 'Casques > Jet'], $resolution->proposals[0]->answer);
    }

    public function testAnAttributeValueOutsideTheExistingValuesIsRefused(): void
    {
        $lines = [...$this->knownLines(), 'X-1-3XL;Casque;CASQUES JET;3XL;80,00'];
        $gateway = new ScriptedGateway([
            self::matchesAnswer([['id' => 1, 'target' => 'Géant', 'alternatives' => [], 'certainty' => 0.9, 'reason' => 'Big']]),
            self::matchesAnswer([['id' => 1, 'target' => '2XL', 'alternatives' => [], 'certainty' => 0.9, 'reason' => 'Same']]),
        ]);

        $resolution = $this->resolver($gateway)->resolve($this->acme(), $this->deposit($lines), $this->index(), 'fr_FR');

        self::assertCount(2, $gateway->requests);
        self::assertSame('2XL', $resolution->model->dictionaries['attributeValues']['Taille']['3XL']);
        self::assertStringNotContainsString('Géant', $gateway->requests[1]->messages[1]->content, 'the refusal names the position, never a value');
    }

    public function testANewValueInALineAFilterRuleLeavesOutIsNotAsked(): void
    {
        $data = self::acmeData();
        $data['profile']['rules'][] = ['type' => 'filter', 'column' => 'Famille', 'notIn' => ['SPARE PARTS'], 'reason' => 'Not sold'];
        $model = \CatalogAssistant\Supplier\SupplierModelDefinition::fromArray($data);
        $gateway = new ScriptedGateway([]);

        $resolution = $this->resolver($gateway)->resolve($model, $this->deposit([...$this->knownLines(), 'P-1;Pièce;SPARE PARTS;M;5,00']), $this->index(), 'fr_FR');

        self::assertSame([], $gateway->requests);
        self::assertSame([], $resolution->proposals);
    }

    public function testMoreValuesThanARequestHoldsAreCutIntoSeveralRequests(): void
    {
        $count = 230;
        $lines = [...$this->knownLines(), ...array_map(static fn (int $number): string => \sprintf('N-%d;Casque;FAMILY %d;M;80,00', $number, $number), range(1, $count))];
        $answer = static fn (int $size): \Thelia\Domain\Ai\AiResponse => self::matchesAnswer(array_map(static fn (int $id): array => ['id' => $id, 'target' => 'Casques > Jet', 'alternatives' => [], 'certainty' => 0.9, 'reason' => 'Helmets'], range(1, $size)));
        $gateway = new ScriptedGateway([$answer(100), $answer(100), $answer(30)]);

        $resolution = $this->resolver($gateway)->resolve($this->acme(), $this->deposit($lines), $this->index(), 'fr_FR');

        self::assertCount(3, $gateway->requests);
        self::assertSame(3, $resolution->requests);
        self::assertCount($count + 2, $resolution->model->dictionaries['families']);
    }

    public function testNoCategoryIsAskedForTheProductsWhenTheProfileCannotReadTheirReference(): void
    {
        $data = self::acmeData();
        unset($data['profile']['columns']['Famille']);
        $data['profile']['rules'] = [['type' => 'map', 'column' => 'Désignation', 'values' => ['Casque jet noir' => 'Casque jet']]];
        $data['profile']['grouping'] = ['keyColumns' => ['Désignation'], 'prefix' => 'P-'];
        $model = \CatalogAssistant\Supplier\SupplierModelDefinition::fromArray($data);
        $gateway = new ScriptedGateway([]);

        $resolution = $this->resolver($gateway)->resolve($model, $this->deposit(['A-1;Casque jet noir;X;S;40,00', 'B-1;Gants été;X;M;20,00']), $this->index(), 'fr_FR');

        self::assertSame([], $gateway->requests);
        self::assertSame(0, $resolution->requests);
        self::assertSame([], $resolution->proposals);
        self::assertSame(0, $resolution->deferredReferences);
    }

    public function testAFileWithoutFamilyColumnAsksForTheCategoryOfEachProductByLotsOfTitles(): void
    {
        $data = self::acmeData();
        unset($data['profile']['columns']['Famille']);
        $data['profile']['rules'] = [];
        $data['profile']['grouping'] = ['keyColumns' => ['Désignation'], 'prefix' => 'P-'];
        $model = \CatalogAssistant\Supplier\SupplierModelDefinition::fromArray($data);
        $lines = ['A-1;Casque jet noir;X;S;40,00', 'A-2;Casque jet noir;X;M;40,00', 'B-1;Gants été;X;M;20,00'];
        $gateway = new ScriptedGateway([self::matchesAnswer([
            ['id' => 1, 'target' => 'Casques > Jet', 'alternatives' => [], 'certainty' => 0.9, 'reason' => 'Helmet'],
            ['id' => 2, 'target' => 'Gants > Été', 'alternatives' => [], 'certainty' => 0.9, 'reason' => 'Gloves'],
        ])]);

        $resolution = $this->resolver($gateway)->resolve($model, $this->deposit($lines), $this->index(), 'fr_FR');

        self::assertCount(1, $gateway->requests);
        self::assertStringContainsString('Casque jet noir', $gateway->requests[0]->untrustedContents[0]->content);
        self::assertCount(2, $resolution->model->dictionaries['references']);
        self::assertContains('Casques > Jet', $resolution->model->dictionaries['references']);

        $again = new ScriptedGateway([]);
        $second = $this->resolver($again)->resolve($resolution->model, $this->deposit($lines), $this->index(), 'fr_FR');

        self::assertSame([], $again->requests, 'a product whose category is known is not asked again');
        self::assertSame([], $second->proposals);
    }

    public function testAnExhaustedBudgetAndAnInactiveUsageGiveAReadableFailure(): void
    {
        $lines = [...$this->knownLines(), 'X-1-M;Casque;CASQUES MODULABLES;M;80,00'];

        foreach ([[new AiBudgetExceededException(ValueMatcher::USAGE), AiFailureReason::BudgetExceeded], [new InactiveAiUsageException(ValueMatcher::USAGE), AiFailureReason::InactiveUsage]] as [$exception, $reason]) {
            try {
                $this->resolver(new ScriptedGateway([$exception]))->resolve($this->acme(), $this->deposit($lines), $this->index(), 'fr_FR');
                self::fail('The failure of the AI must come out.');
            } catch (AiCallFailed $failed) {
                self::assertSame($reason, $failed->reason);
                self::assertNotSame('', $failed->getMessage());
            }
        }
    }

    public function testTheValuesBeyondTheBoundOfAColumnAreCountedAndLeftForANextRun(): void
    {
        $lines = [...$this->knownLines(), ...array_map(static fn (int $number): string => \sprintf('N-%d;Casque;FAMILY %d;M;80,00', $number, $number), range(1, 5))];
        $gateway = new ScriptedGateway([self::matchesAnswer(array_map(static fn (int $id): array => ['id' => $id, 'target' => 'Casques > Jet', 'alternatives' => [], 'certainty' => 0.9, 'reason' => 'Helmets'], range(1, 3)))]);
        $resolver = new NewValueResolver($this->opener(), $this->ruleFactory(), new ValueMatcher(new StructuredCaller($gateway)), $this->applier(), new ProfileRows($this->opener(), $this->ruleFactory()), new ProfileGenerator(new MappingValidator(), $this->ruleFactory()), 5);

        $resolution = $resolver->resolve($this->acme(), $this->deposit($lines), $this->index(), 'fr_FR');

        self::assertSame(2, $resolution->deferredValues, 'FAMILY 4 and FAMILY 5 were not counted: the two known families took two places of the bound');
        self::assertSame(3, substr_count($gateway->requests[0]->untrustedContents[0]->content, '"kind":"family"'));
        self::assertArrayNotHasKey('FAMILY 5', $resolution->model->dictionaries['families']);
    }

    public function testNothingIsDeferredUnderTheBound(): void
    {
        $lines = [...$this->knownLines(), 'X-1-M;Casque;CASQUES MODULABLES;M;80,00'];
        $gateway = new ScriptedGateway([self::matchesAnswer([['id' => 1, 'target' => 'Casques > Jet', 'alternatives' => [], 'certainty' => 0.9, 'reason' => 'Helmets']])]);

        self::assertSame(0, $this->resolver($gateway)->resolve($this->acme(), $this->deposit($lines), $this->index(), 'fr_FR')->deferredValues);
    }

    public function testAssociatedCategoriesAreKeptOnlyWhenTheMatchIsCertainAndTheyAreCategoriesOfTheShop(): void
    {
        $lines = [...$this->knownLines(), 'X-1-M;Casque;CASQUES MODULABLES;M;80,00', 'X-2-M;Gants;GANTS HIVER;M;80,00'];
        $associated = ['Gants > Été', 'Promotions > Soldes', 'Nowhere > Unknown', 'Casques > Jet', 'gants > été'];
        $gateway = new ScriptedGateway([self::matchesAnswer([
            ['id' => 1, 'target' => 'Casques > Jet', 'alternatives' => [], 'associated' => $associated, 'certainty' => 0.9, 'reason' => 'Certain'],
            ['id' => 2, 'target' => 'Gants > Été', 'alternatives' => [], 'associated' => ['Casques > Jet'], 'certainty' => 0.5, 'reason' => 'Unsure'],
        ])]);

        $resolution = $this->resolver($gateway)->resolve($this->acme(), $this->deposit($lines), $this->index(), 'fr_FR');

        self::assertSame(['Gants > Été'], $resolution->applied[0]->details['associated'], 'the excluded, the unknown, the main and the repeated ones are dropped');
        self::assertSame('GANTS HIVER', $resolution->proposals[0]->subject);
        self::assertArrayNotHasKey('associated', $resolution->proposals[0]->details, 'an uncertain match associates nothing');
    }

    public function testAMatchWithoutAssociatedCategoriesCarriesNone(): void
    {
        $lines = [...$this->knownLines(), 'X-1-M;Casque;CASQUES MODULABLES;M;80,00'];
        $gateway = new ScriptedGateway([self::matchesAnswer([['id' => 1, 'target' => 'Casques > Jet', 'alternatives' => [], 'certainty' => 0.9, 'reason' => 'Certain']])]);

        self::assertSame([], $this->resolver($gateway)->resolve($this->acme(), $this->deposit($lines), $this->index(), 'fr_FR')->applied[0]->details);
    }
}
