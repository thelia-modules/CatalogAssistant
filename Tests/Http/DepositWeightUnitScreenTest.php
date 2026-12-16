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

namespace CatalogAssistant\Tests\Http;

use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CatalogAssistant\Tests\Unit\Supplier\SupplierModelDefinitionTest;
use Thelia\Model\Lang;

/**
 * The catalog keeps the weight in kilograms: a supplier model that reads a weight in grams without converting it is told
 * apart on the page of the deposit, before the simulation.
 */
final class DepositWeightUnitScreenTest extends DepositScreenTestCase
{
    private const TARIFF = "Référence;Désignation;Famille;Marque;Prix achat HT;Stock;Poids (g);EAN;Taille;Descriptif;Couleur\nCA-100-S;CASQUE JET ABS;CASQUES JET;Acme;40,00;5;1614;;S;Jet helmet;Noir\n";

    public function testAModelThatReadsAWeightInGramsWithoutARuleIsWarnedBeforeTheSimulation(): void
    {
        $this->loginAs($this->factory->admin());
        $id = $this->depositFiles(['acme_tarif_2026.csv' => self::TARIFF], (string) $this->modelWithRules(static fn (array $rule): bool => 'unit' !== $rule['type'])->id);

        $warning = $this->get('/admin/catalog-assistant/deposit/'.$id)->filter('[data-testid="catalog-assistant-deposit-weight-units"]');

        self::assertCount(1, $warning);
        $lines = $warning->filter('[data-testid="catalog-assistant-deposit-weight-unit"]');
        self::assertCount(1, $lines);
        self::assertSame('Poids (g)', $lines->attr('data-column'));
        self::assertStringContainsString('Poids (g)', $lines->text());
        self::assertStringContainsString('"g"', $lines->text());
        self::assertStringContainsString('kg', $lines->text());
    }

    public function testNoWarningWhenARuleConvertsTheWeight(): void
    {
        $this->loginAs($this->factory->admin());
        $id = $this->depositFiles(['acme_tarif_2026.csv' => self::TARIFF], (string) $this->modelWithRules(static fn (array $rule): bool => true)->id);

        self::assertCount(0, $this->get('/admin/catalog-assistant/deposit/'.$id)->filter('[data-testid="catalog-assistant-deposit-weight-units"]'));
    }

    /**
     * The example supplier, with the rules of its profile that the filter keeps.
     *
     * @param callable(array<string, mixed>): bool $keep
     */
    private function modelWithRules(callable $keep): SupplierModelDefinition
    {
        $model = SupplierModelDefinitionTest::example();
        $model['files'][0]['pattern'] = 'acme_tarif_*.csv';
        $model['files'][0]['sheet'] = null;
        $locale = Lang::getDefaultLanguage()->getLocale();
        $profile = json_decode(str_replace('fr_FR', $locale, (string) json_encode($model['profile'])), true, 32, \JSON_THROW_ON_ERROR);
        $profile['rules'] = array_values(array_filter($profile['rules'], $keep));
        $model['profile'] = $profile;

        return (new SupplierModelRepository())->save(SupplierModelDefinition::fromArray($model));
    }
}
