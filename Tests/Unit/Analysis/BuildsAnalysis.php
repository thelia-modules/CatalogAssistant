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

use CatalogAssistant\Ai\StructuredCaller;
use CatalogAssistant\Analysis\AnalysisInterpreter;
use CatalogAssistant\Analysis\AnswerApplier;
use CatalogAssistant\Analysis\DepositInput;
use CatalogAssistant\Analysis\FileAnalyzer;
use CatalogAssistant\Analysis\FileSampler;
use CatalogAssistant\Analysis\NewValueResolver;
use CatalogAssistant\Analysis\ProfileRows;
use CatalogAssistant\Analysis\ValueMatcher;
use CatalogAssistant\Merge\ReaderFactoryWorkSourceOpener;
use CatalogAssistant\Profile\ProfileGenerator;
use CatalogAssistant\Referential\ShopSnapshot;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Tests\Ai\ScriptedGateway;
use CsvImporter\Mapping\MappingValidator;
use CsvImporter\Parsing\NumberParser;
use CsvImporter\Reader\ReaderFactory;
use CsvImporter\Rule\RuleSetFactory;

/**
 * The analysis services wired by hand on a scripted gateway, and a small supplier to try them on. Needs the
 * TemporaryDirectory trait for the files.
 */
trait BuildsAnalysis
{
    private function opener(): ReaderFactoryWorkSourceOpener
    {
        return new ReaderFactoryWorkSourceOpener(new ReaderFactory());
    }

    private function ruleFactory(): RuleSetFactory
    {
        return new RuleSetFactory(new NumberParser());
    }

    private function applier(): AnswerApplier
    {
        return new AnswerApplier();
    }

    private function fileAnalyzer(ScriptedGateway $gateway): FileAnalyzer
    {
        return new FileAnalyzer(
            new StructuredCaller($gateway),
            new FileSampler($this->opener()),
            new AnalysisInterpreter($this->ruleFactory(), new ProfileGenerator(new MappingValidator(), $this->ruleFactory()), $this->applier()),
        );
    }

    private function resolver(ScriptedGateway $gateway): NewValueResolver
    {
        return new NewValueResolver($this->opener(), $this->ruleFactory(), new ValueMatcher(new StructuredCaller($gateway)), $this->applier(), new ProfileRows($this->opener(), $this->ruleFactory()), new ProfileGenerator(new MappingValidator(), $this->ruleFactory()));
    }

    /**
     * @return array<string, mixed>
     */
    private static function acmeData(): array
    {
        return [
            'name' => 'Acme',
            'version' => 1,
            'recognition' => ['headers' => ['REF', 'Désignation', 'Famille', 'Taille', 'Prix']],
            'joinKey' => 'REF',
            'decimalSeparator' => ',',
            'files' => [['role' => 'price', 'pattern' => null, 'sheet' => null, 'layout' => 'wide', 'key' => 'REF']],
            'certaintyThreshold' => 0.8,
            'defaultCategory' => null,
            'categoryExclusions' => ['Promotions'],
            'dictionaries' => [
                'families' => ['CASQUES JET' => 'Casques > Jet', 'GANTS ETE' => 'Gants > Été'],
                'attributeValues' => ['Taille' => ['XXL' => '2XL']],
                'units' => [],
                'references' => [],
                'features' => [],
            ],
            'instruction' => '',
            'profile' => [
                'version' => 2,
                'sheet' => null,
                'columns' => [
                    'REF' => ['field' => 'reference'],
                    'Désignation' => ['field' => 'title', 'locale' => 'fr_FR'],
                    'Famille' => ['field' => 'category'],
                    'Taille' => ['field' => 'attribute', 'name' => 'Taille'],
                    'Prix' => ['field' => 'price'],
                ],
                'rules' => [
                    ['type' => 'map', 'column' => 'Famille', 'values' => ['CASQUES JET' => 'Casques > Jet', 'GANTS ETE' => 'Gants > Été']],
                    ['type' => 'map', 'column' => 'Taille', 'values' => ['XXL' => '2XL']],
                ],
                'grouping' => null,
                'defaultCombination' => null,
            ],
        ];
    }

    private function acme(): SupplierModelDefinition
    {
        return SupplierModelDefinition::fromArray(self::acmeData());
    }

    private function shop(): ShopSnapshot
    {
        $category = static fn (int $id, string $path, int $parent = 0): array => ['id' => $id, 'path' => $path, 'parentId' => $parent, 'visible' => true];

        return new ShopSnapshot(
            [$category(1, 'Casques'), $category(2, 'Casques > Jet', 1), $category(3, 'Gants'), $category(4, 'Gants > Été', 3), $category(5, 'Promotions')],
            [['id' => 1, 'title' => 'Taille', 'values' => [['id' => 1, 'title' => 'S'], ['id' => 2, 'title' => 'M'], ['id' => 3, 'title' => 'L'], ['id' => 4, 'title' => '2XL'], ['id' => 5, 'title' => 'Taille unique']]]],
            [],
            [],
            [],
        );
    }

    /**
     * A deposit of one file of the Acme supplier.
     *
     * @param list<string> $lines rows of the file, without the header
     *
     * @return list<DepositInput>
     */
    private function deposit(array $lines, string $name = 'acme.csv'): array
    {
        return [new DepositInput($this->writeFile($name, "REF;Désignation;Famille;Taille;Prix\n".implode("\n", $lines)."\n"), $name)];
    }

    /**
     * @return list<string>
     */
    private function knownLines(): array
    {
        return ['CA-100-S;Casque jet;CASQUES JET;S;40,00', 'CA-100-M;Casque jet;CASQUES JET;M;40,00', 'CA-100-L;Casque jet;CASQUES JET;L;42,00', 'GA-1-XXL;Gants ete;GANTS ETE;XXL;20,00'];
    }

    /**
     * @param list<array<string, mixed>> $matches
     */
    private static function matchesAnswer(array $matches): \Thelia\Domain\Ai\AiResponse
    {
        return ScriptedGateway::structured(['matches' => $matches]);
    }
}
