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

namespace CatalogAssistant\Tests\Integration\Analysis;

use CatalogAssistant\Analysis\AnswerApplier;
use CatalogAssistant\Analysis\DepositAnalyzer;
use CatalogAssistant\Analysis\FileSampler;
use CatalogAssistant\Analysis\MarkPlanner;
use CatalogAssistant\Analysis\ReviewMarkRepository;
use CatalogAssistant\Analysis\SeriesArranger;
use CatalogAssistant\Analysis\SeriesRepository;
use CatalogAssistant\Analysis\SeriesService;
use CatalogAssistant\Profile\ProfileGenerator;
use CatalogAssistant\Recognition\SupplierRecognizer;
use CatalogAssistant\Referential\ShopReferential;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CatalogAssistant\Tests\Ai\ScriptedGateway;
use CatalogAssistant\Tests\Unit\Analysis\BuildsAnalysis;
use CsvImporter\Mapping\MappingValidator;
use Thelia\Model\Attribute;
use Thelia\Model\AttributeAv;
use Thelia\Model\Category;
use Thelia\Model\Lang;

/**
 * The analysis wired on the database of the test and a scripted gateway, with a small shop and the Acme supplier
 * written against it. Every name of the shop carries a suffix: the database may hold the demo catalogue.
 */
trait AnalysisFixtures
{
    use BuildsAnalysis;

    private function locale(): string
    {
        return Lang::getDefaultLanguage()->getLocale();
    }

    private function analyzer(ScriptedGateway $gateway): DepositAnalyzer
    {
        return new DepositAnalyzer(
            new FileSampler($this->opener()),
            new SupplierModelRepository(),
            new SupplierRecognizer(),
            new ShopReferential(),
            $this->fileAnalyzer($gateway),
            $this->resolver($gateway),
            new SeriesArranger(),
            new AnswerApplier(),
            new MarkPlanner(),
            new ReviewMarkRepository(),
            new SeriesRepository(),
        );
    }

    private function seriesService(): SeriesService
    {
        return new SeriesService(new SeriesRepository(), new SupplierModelRepository(), new AnswerApplier(), new MarkPlanner(), new ReviewMarkRepository(), new ProfileGenerator(new MappingValidator(), $this->ruleFactory()));
    }

    private function createCategory(int $parentId, string $title): Category
    {
        $category = new Category();
        $category->setParent($parentId)->setVisible(1)->setPosition(1)->setLocale($this->locale())->setTitle($title);
        $category->save();

        return $category;
    }

    /**
     * Categories "Casques zz > Jet zz", "Gants zz > Été zz", "Promotions zz", and the attribute "Taille zz" with its values.
     */
    private function createShop(): void
    {
        $helmets = $this->createCategory(0, 'Casques zz');
        $this->createCategory($helmets->getId(), 'Jet zz');
        $gloves = $this->createCategory(0, 'Gants zz');
        $this->createCategory($gloves->getId(), 'Été zz');
        $this->createCategory(0, 'Promotions zz');

        $attribute = new Attribute();
        $attribute->setPosition(1)->setLocale($this->locale())->setTitle('Taille zz')->save();

        foreach (['S', 'M', 'L', '2XL zz'] as $position => $title) {
            (new AttributeAv())->setAttributeId($attribute->getId())->setPosition($position + 1)->setLocale($this->locale())->setTitle($title)->save();
        }
    }

    /**
     * The Acme supplier of the unit tests, written against the shop of createShop().
     *
     * @return array<string, mixed>
     */
    private static function acmeShopData(string $name = 'Acme zz'): array
    {
        $data = self::acmeData();
        $data['name'] = $name;
        $data['categoryExclusions'] = ['Promotions zz'];
        $data['dictionaries']['families'] = ['CASQUES JET' => 'Casques zz > Jet zz', 'GANTS ETE' => 'Gants zz > Été zz'];
        $data['dictionaries']['attributeValues'] = ['Taille zz' => ['XXL' => '2XL zz']];
        $data['profile']['columns']['Taille']['name'] = 'Taille zz';
        $data['profile']['rules'] = [
            ['type' => 'map', 'column' => 'Famille', 'values' => $data['dictionaries']['families']],
            ['type' => 'map', 'column' => 'Taille', 'values' => ['XXL' => '2XL zz']],
        ];

        return $data;
    }

    private function saveAcme(string $name = 'Acme zz'): SupplierModelDefinition
    {
        return (new SupplierModelRepository())->save(SupplierModelDefinition::fromArray(self::acmeShopData($name)));
    }
}
