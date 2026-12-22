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

namespace CatalogAssistant\Tests\Integration\Absence;

use CatalogAssistant\Model\Map\SheetStateTableMap;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CatalogAssistant\Tests\Unit\Supplier\SupplierModelDefinitionTest;
use CsvImporter\Import\CatalogImportRunner;
use CsvImporter\Model\CsvImporterJob;
use Thelia\Model\Lang;
use Thelia\Model\Map\ProductTableMap;
use Thelia\Model\ProductQuery;

/**
 * Files of the invented supplier Acme, delivered one after the other: deposit, simulation, import, run by CsvImporter.
 * The host case gives store(), upload() and the preparations of PreparesImports.
 */
trait SupplierDeliveries
{
    protected ?SupplierModelDefinition $model = null;

    protected function acmeModel(): SupplierModelDefinition
    {
        if (null !== $this->model) {
            return $this->model;
        }

        $data = SupplierModelDefinitionTest::example();
        $data['name'] = 'Acme deliveries '.bin2hex(random_bytes(3));
        $data['files'][0]['pattern'] = 'acme_tarif_*.csv';
        $data['files'][0]['sheet'] = null;
        $profile = json_decode(str_replace('fr_FR', Lang::getDefaultLanguage()->getLocale(), (string) json_encode($data['profile'])), true, 32, \JSON_THROW_ON_ERROR);
        $profile['columns']['Descriptif'] = ['field' => 'description', 'locale' => Lang::getDefaultLanguage()->getLocale()];
        $data['profile'] = $profile;

        return $this->model = (new SupplierModelRepository())->save(SupplierModelDefinition::fromArray($data));
    }

    /**
     * A line of the tariff: "AA-1-S" is the variant S of the product "AA-1".
     */
    protected function line(string $reference, string $price = '40,00', string $family = 'CASQUES JET', string $stock = '5'): string
    {
        return implode(';', [$reference, 'CASQUE JET '.substr($reference, 0, 2), $family, 'Acme', $price, $stock, '1250', '', substr((string) strrchr($reference, '-'), 1), 'Jet helmet']);
    }

    /**
     * @param list<string> $lines
     */
    protected function depositTariff(array $lines, ?int $modelId = null): int
    {
        $tariff = "Référence;Désignation;Famille;Marque;Prix achat HT;Stock;Poids (g);EAN;Taille;Descriptif\n".implode("\n", $lines)."\n";
        $features = "Référence;Caractéristique;Valeur\nAA-1-S;Couleur;NR\nAA-1-S;Matière;ABS\n";

        return $this->store()->store([$this->upload('acme_tarif_2026.csv', $tariff), $this->upload('acme_caracteristiques_2026.csv', $features)], $modelId ?? $this->acmeModel()->id, null, null)->id;
    }

    protected function run_(CsvImporterJob $job): CsvImporterJob
    {
        static::getContainer()->get(CatalogImportRunner::class)->run($job);
        $job->reload();
        self::assertSame('done', $job->getStatus(), (string) $job->getError());
        ProductTableMap::clearInstancePool();
        SheetStateTableMap::clearInstancePool();

        return $job;
    }

    protected function simulated(int $depositId): CsvImporterJob
    {
        return $this->run_($this->prepare(true, $depositId, null)['job']);
    }

    /**
     * The import asked and run by CsvImporter, before what follows it.
     */
    protected function imported(int $depositId, bool $withdrawAbsent): CsvImporterJob
    {
        $this->simulated($depositId);

        return $this->run_($this->prepare(false, $depositId, null, null, $withdrawAbsent)['job']);
    }

    protected function idOf(string $reference): int
    {
        ProductTableMap::clearInstancePool();
        $product = ProductQuery::create()->findOneByRef($reference);
        self::assertNotNull($product, $reference.' exists');

        return $product->getId();
    }

    protected function isOnline(string $reference): bool
    {
        ProductTableMap::clearInstancePool();

        return (bool) ProductQuery::create()->findOneByRef($reference)->getVisible();
    }

    /**
     * @param list<string> $references
     */
    protected function putOnline(array $references, bool $online = true): void
    {
        ProductQuery::create()->filterByRef($references)->update(['Visible' => $online ? 1 : 0]);
        ProductTableMap::clearInstancePool();
    }
}
