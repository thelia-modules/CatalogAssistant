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

use CatalogAssistant\Analysis\InvalidAnswer;
use CatalogAssistant\Analysis\Proposal;
use CatalogAssistant\Analysis\ProposalKind;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use PHPUnit\Framework\TestCase;

final class AnswerApplierTest extends TestCase
{
    use BuildsAnalysis;

    private function proposal(ProposalKind $kind, string $subject, ?string $column = null, array $answer = [], array $details = []): Proposal
    {
        return new Proposal($kind, $subject, $column, [], $answer, [], 0.5, 'Because', 3, false, $details);
    }

    private function bare(): SupplierModelDefinition
    {
        $data = self::acmeData();
        $data['profile']['columns'] = [];
        $data['profile']['rules'] = [];
        $data['dictionaries'] = ['families' => [], 'attributeValues' => [], 'units' => [], 'references' => [], 'features' => []];

        return SupplierModelDefinition::fromArray($data);
    }

    public function testAColumnAnswerWritesTheTargetInTheProfileAndIgnoreRemovesIt(): void
    {
        $model = $this->applier()->apply($this->bare(), $this->proposal(ProposalKind::Column, 'Taille', 'Taille'), ['field' => 'attribute', 'name' => null, 'locale' => null]);

        self::assertSame(['field' => 'attribute', 'name' => 'Taille'], $model->profile['columns']['Taille'], 'an attribute without a name takes the header');

        $model = $this->applier()->apply($model, $this->proposal(ProposalKind::Column, 'Taille', 'Taille'), ['field' => 'ignore']);

        self::assertArrayNotHasKey('Taille', $model->profile['columns']);
    }

    public function testAColumnAnswerWithAFieldTheCatalogDoesNotKnowOrALanguageOnANumberIsRefused(): void
    {
        foreach ([['field' => 'colour'], ['field' => 'price', 'locale' => 'fr_FR'], ['field' => 'title', 'locale' => 'french']] as $answer) {
            try {
                $this->applier()->apply($this->bare(), $this->proposal(ProposalKind::Column, 'Prix', 'Prix'), $answer);
                self::fail('This answer must be refused.');
            } catch (InvalidAnswer) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testARuleIsAddedOnceWhenAcceptedAndNotAtAllWhenRefused(): void
    {
        $rule = ['type' => 'filter', 'column' => 'REF', 'notIn' => ['TOTAL'], 'reason' => 'Not an article'];
        $proposal = $this->proposal(ProposalKind::SkippedLine, 'TOTAL', 'REF', ['accept' => true], ['rule' => $rule]);

        $once = $this->applier()->apply($this->bare(), $proposal, ['accept' => true]);
        $twice = $this->applier()->apply($once, $proposal, ['accept' => true]);
        $refused = $this->applier()->apply($this->bare(), $proposal, ['accept' => false]);

        self::assertSame([$rule], $twice->profile['rules']);
        self::assertSame([], $refused->profile['rules']);
    }

    public function testAGroupingAnswerWritesTheGroupingAndItsRule(): void
    {
        $rule = ['type' => 'regex', 'column' => 'Désignation', 'target' => 'Product reference', 'pattern' => '/^(.+) \d+$/', 'replacement' => '$1'];
        $proposal = $this->proposal(ProposalKind::Grouping, 'grouping', null, ['accept' => true], ['grouping' => ['parentColumn' => 'Product reference'], 'rule' => $rule]);

        $model = $this->applier()->apply($this->bare(), $proposal, ['accept' => true]);

        self::assertSame(['parentColumn' => 'Product reference'], $model->profile['grouping']);
        self::assertSame([$rule], $model->profile['rules']);
    }

    public function testAFamilyIsRememberedAndTheMapRuleOfItsColumnFollowsTheDictionary(): void
    {
        $proposal = $this->proposal(ProposalKind::Family, 'BLOUSONS HIVER', 'Famille');

        $model = $this->applier()->apply($this->bare(), $proposal, ['category' => 'Blousons > Hiver']);
        $model = $this->applier()->apply($model, $this->proposal(ProposalKind::Family, 'GILETS', 'Famille'), ['category' => 'Gilets']);

        self::assertSame(['BLOUSONS HIVER' => 'Blousons > Hiver', 'GILETS' => 'Gilets'], $model->dictionaries['families']);
        self::assertSame([['type' => 'map', 'column' => 'Famille', 'values' => ['BLOUSONS HIVER' => 'Blousons > Hiver', 'GILETS' => 'Gilets']]], $model->profile['rules'], 'one map rule, not two');
    }

    public function testACategoryThePathOfWhichIsEmptyTooDeepOrExcludedIsRefused(): void
    {
        foreach (['', '>', 'A > B > C > D > E > F > G > H > I', 'Promotions > Soldes', 'promotions'] as $path) {
            try {
                $this->applier()->apply($this->bare(), $this->proposal(ProposalKind::Family, 'X', 'Famille'), ['category' => $path]);
                self::fail(\sprintf('"%s" must be refused.', $path));
            } catch (InvalidAnswer) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testAnAttributeValueMappedToItselfNeedsNoRule(): void
    {
        $proposal = new Proposal(ProposalKind::AttributeValue, '3XL', 'Taille', [], ['value' => '3XL'], [], 0.5, 'Because', 2, false, ['attribute' => 'Taille']);

        $kept = $this->applier()->apply($this->bare(), $proposal, ['value' => '3XL']);
        $mapped = $this->applier()->apply($kept, $proposal, ['value' => '2XL']);

        self::assertSame(['3XL' => '3XL'], $kept->dictionaries['attributeValues']['Taille']);
        self::assertSame([], $kept->profile['rules']);
        self::assertSame([['type' => 'map', 'column' => 'Taille', 'values' => ['3XL' => '2XL']]], $mapped->profile['rules']);
    }

    public function testADefaultCategoryAndAReferenceAreWrittenAndNoDefaultClearsIt(): void
    {
        $model = $this->applier()->apply($this->bare(), $this->proposal(ProposalKind::DefaultCategory, 'default'), ['category' => 'Casques']);
        $model = $this->applier()->apply($model, $this->proposal(ProposalKind::Reference, 'CA-200'), ['category' => 'Casques > Modulables']);

        self::assertSame('Casques', $model->defaultCategory);
        self::assertSame(['CA-200' => 'Casques > Modulables'], $model->dictionaries['references']);
        self::assertNull($this->applier()->apply($model, $this->proposal(ProposalKind::DefaultCategory, 'default'), ['category' => null])->defaultCategory);
    }

    public function testEveryProposalIsAppliedColumnsFirst(): void
    {
        $proposals = [
            $this->proposal(ProposalKind::DefaultCategory, 'default', null, ['category' => 'Casques']),
            $this->proposal(ProposalKind::Rule, '0', 'Désignation', ['accept' => true], ['rule' => ['type' => 'case', 'column' => 'Désignation', 'keep' => []]]),
            $this->proposal(ProposalKind::Column, 'REF', 'REF', ['field' => 'reference', 'name' => null, 'locale' => null]),
        ];

        $model = $this->applier()->applyAll($this->bare(), $proposals);

        self::assertSame(['REF' => ['field' => 'reference']], $model->profile['columns']);
        self::assertCount(1, $model->profile['rules']);
        self::assertSame('Casques', $model->defaultCategory);
    }
}
