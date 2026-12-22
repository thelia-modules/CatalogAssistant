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

use CatalogAssistant\Analysis\FileSampler;
use CatalogAssistant\Deposit\DepositRepository;
use CatalogAssistant\Deposit\DepositStore;
use CatalogAssistant\Merge\CollisionStore;
use CatalogAssistant\Merge\ReaderFactoryWorkSourceOpener;
use CatalogAssistant\Model\Map\DepositTableMap;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CsvImporter\Reader\ReaderFactory;

final class DepositCollisionsScreenTest extends DepositScreenTestCase
{
    private const TARIFF = "Référence;Désignation;Famille;Marque;Prix achat HT;Stock;Poids (g);EAN;Taille;Descriptif;Couleur\nCA-100-S;CASQUE JET ABS;CASQUES JET;Acme;40,00;5;1250;;S;Jet helmet;Noir\nCA-100-M;CASQUE JET ABS;CASQUES JET;Acme;40,00;5;1250;;M;Jet helmet;Noir\n";
    private const FEATURES = "Référence;Caractéristique;Valeur\nCA-100-S;Couleur;NR\nCA-100-M;Couleur;NR\nCA-100-S;Matière;ABS\n";
    private const FEATURES_WITHOUT_COLLISION = "Référence;Caractéristique;Valeur\nCA-100-S;Matière;ABS\n";

    public function testTheSimulationPageWarnsOnceForEachColumnTheFilesGiveTwice(): void
    {
        $this->loginAs($this->factory->admin());
        $model = $this->savedModel();
        $id = $this->depositFiles(['acme_tarif_2026.csv' => self::TARIFF, 'acme_caracteristiques_2026.csv' => self::FEATURES], (string) $model->id);

        self::assertCount(0, $this->get('/admin/catalog-assistant/deposit/'.$id)->filter('[data-testid="catalog-assistant-deposit-collisions"]'), 'nothing is merged yet');

        $this->simulate($id);
        $page = $this->get('/admin/catalog-assistant/deposit/'.$id);

        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-deposit-collisions"]'));
        $lines = $page->filter('[data-testid="catalog-assistant-deposit-collision"]');
        self::assertCount(1, $lines);
        self::assertSame('Couleur', $lines->attr('data-column'));
        self::assertStringContainsString('Couleur (feature)', $lines->text());
        self::assertStringContainsString('2', $lines->text());
    }

    public function testNoWarningWhenTheFilesDoNotCollide(): void
    {
        $this->loginAs($this->factory->admin());
        $model = $this->savedModel();
        $id = $this->depositFiles(['acme_tarif_2026.csv' => self::TARIFF, 'acme_caracteristiques_2026.csv' => self::FEATURES_WITHOUT_COLLISION], (string) $model->id);

        $this->simulate($id);

        self::assertCount(0, $this->get('/admin/catalog-assistant/deposit/'.$id)->filter('[data-testid="catalog-assistant-deposit-collisions"]'));
    }

    public function testTheCollisionsLiveInTheFolderOfTheDepositAndGoWithIt(): void
    {
        $this->loginAs($this->factory->admin());
        $model = $this->savedModel();
        $id = $this->depositFiles(['acme_tarif_2026.csv' => self::TARIFF, 'acme_caracteristiques_2026.csv' => self::FEATURES], (string) $model->id);
        $this->simulate($id);

        DepositTableMap::clearInstancePool();
        $directory = \dirname((new DepositRepository())->find($id)->paths()[0]);
        $file = $directory.'/'.CollisionStore::FILE;

        self::assertFileExists($file);
        self::assertSame('0600', substr(\sprintf('%o', fileperms($file)), -4));

        (new DepositStore((string) static::getContainer()->getParameter('kernel.project_dir'), new FileSampler(new ReaderFactoryWorkSourceOpener(new ReaderFactory())), new DepositRepository(), new SupplierModelRepository()))->discard($id);

        self::assertDirectoryDoesNotExist($directory);
    }

    public function testTheWarningsOfAMergeThatChangedAreNotShown(): void
    {
        $this->loginAs($this->factory->admin());
        $model = $this->savedModel();
        $id = $this->depositFiles(['acme_tarif_2026.csv' => self::TARIFF, 'acme_caracteristiques_2026.csv' => self::FEATURES], (string) $model->id);
        $this->simulate($id);

        DepositTableMap::clearInstancePool();
        $directory = \dirname((new DepositRepository())->find($id)->paths()[0]);
        $file = $directory.'/'.CollisionStore::FILE;
        $data = json_decode((string) file_get_contents($file), true);
        $data['signature'] = 'another merge';
        file_put_contents($file, json_encode($data));

        self::assertCount(0, $this->get('/admin/catalog-assistant/deposit/'.$id)->filter('[data-testid="catalog-assistant-deposit-collisions"]'));
    }

    public function testTheSimulationPageNamesTheFileWhoseRepeatedReferencesAreLeftOut(): void
    {
        $this->loginAs($this->factory->admin());
        $model = $this->savedModel();
        $tariff = self::TARIFF."CA-100-S;CASQUE JET ABS;CASQUES JET;Acme;45,00;9;1250;;S;Jet helmet;Noir\nCA-100-S;CASQUE JET ABS;CASQUES JET;Acme;46,00;9;1250;;S;Jet helmet;Noir\n";
        $id = $this->depositFiles(['acme_tarif_2026.csv' => $tariff, 'acme_caracteristiques_2026.csv' => self::FEATURES_WITHOUT_COLLISION], (string) $model->id);

        self::assertCount(0, $this->get('/admin/catalog-assistant/deposit/'.$id)->filter('[data-testid="catalog-assistant-deposit-repeated-references"]'), 'nothing is merged yet');

        $this->simulate($id);
        $page = $this->get('/admin/catalog-assistant/deposit/'.$id);

        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-deposit-repeated-references"]'));
        $lines = $page->filter('[data-testid="catalog-assistant-deposit-repeated-reference"]');
        self::assertCount(1, $lines);
        self::assertSame('acme_tarif_2026.csv', $lines->attr('data-file'));
        self::assertStringContainsString('2 line(s)', $lines->text());
        self::assertStringContainsString('CA-100-S', $lines->text());
        self::assertCount(0, $page->filter('[data-testid="catalog-assistant-deposit-collisions"]'));
    }

    public function testNoRepeatedReferenceWarningWhenEveryReferenceIsReadOnce(): void
    {
        $this->loginAs($this->factory->admin());
        $model = $this->savedModel();
        $id = $this->depositFiles(['acme_tarif_2026.csv' => self::TARIFF, 'acme_caracteristiques_2026.csv' => self::FEATURES_WITHOUT_COLLISION], (string) $model->id);
        $this->simulate($id);

        self::assertCount(0, $this->get('/admin/catalog-assistant/deposit/'.$id)->filter('[data-testid="catalog-assistant-deposit-repeated-references"]'));
    }

    public function testTheSimulationPageSaysWhichLineOfLabelsWasLeftOut(): void
    {
        $this->loginAs($this->factory->admin());
        $model = $this->savedModel();
        $labels = "(code article);(texte);(texte);(texte);(prix);(nombre);(g);(ean);(texte);(texte);(texte)\n";
        $tariff = preg_replace('/\n/', "\n".$labels, self::TARIFF, 1);
        $id = $this->depositFiles(['acme_tarif_2026.csv' => $tariff, 'acme_caracteristiques_2026.csv' => self::FEATURES_WITHOUT_COLLISION], (string) $model->id);

        self::assertCount(0, $this->get('/admin/catalog-assistant/deposit/'.$id)->filter('[data-testid="catalog-assistant-deposit-label-lines"]'), 'nothing is merged yet');

        $this->simulate($id);
        $lines = $this->get('/admin/catalog-assistant/deposit/'.$id)->filter('[data-testid="catalog-assistant-deposit-label-line"]');

        self::assertCount(1, $lines);
        self::assertSame('acme_tarif_2026.csv', $lines->attr('data-file'));
        self::assertStringContainsString('1 line of labels under the header was left out', $lines->text());
        self::assertStringContainsString('line 2', $lines->text());
        self::assertStringContainsString('(code article)', $lines->text());
    }

    public function testNoLineOfLabelsIsAnnouncedWhenNoneWasLeftOut(): void
    {
        $this->loginAs($this->factory->admin());
        $model = $this->savedModel();
        $id = $this->depositFiles(['acme_tarif_2026.csv' => self::TARIFF, 'acme_caracteristiques_2026.csv' => self::FEATURES_WITHOUT_COLLISION], (string) $model->id);
        $this->simulate($id);

        self::assertCount(0, $this->get('/admin/catalog-assistant/deposit/'.$id)->filter('[data-testid="catalog-assistant-deposit-label-lines"]'));
    }

    public function testTheSimulationPageNamesTheFilesTheModelDoesNotReadAndCountsThoseItDoesNotList(): void
    {
        $this->loginAs($this->factory->admin());
        $model = $this->savedModel();
        $files = ['acme_tarif_2026.csv' => self::TARIFF, 'acme_caracteristiques_2026.csv' => self::FEATURES_WITHOUT_COLLISION];

        foreach (range(1, 23) as $number) {
            $files[\sprintf('promo <%02d>.csv', $number)] = "Code;Remise\nA$number;5\n";
        }

        $id = $this->depositFiles($files, (string) $model->id);

        self::assertCount(0, $this->get('/admin/catalog-assistant/deposit/'.$id)->filter('[data-testid="catalog-assistant-deposit-unmatched-files"]'), 'nothing is merged yet');

        $this->simulate($id);
        $page = $this->get('/admin/catalog-assistant/deposit/'.$id);

        $block = $page->filter('[data-testid="catalog-assistant-deposit-unmatched-files"]');
        self::assertCount(1, $block);
        self::assertStringContainsString('23', $block->text());
        self::assertCount(20, $page->filter('[data-testid="catalog-assistant-deposit-unmatched-file"]'));
        self::assertStringContainsString('promo <01>.csv', $block->text());
        self::assertStringContainsString('3 more', $block->text());
        self::assertStringNotContainsString('promo <01>', (string) $this->client->getResponse()->getContent(), 'the name is escaped');
    }

    public function testNoWarningWhenEveryFileIsReadByTheModel(): void
    {
        $this->loginAs($this->factory->admin());
        $model = $this->savedModel();
        $id = $this->depositFiles(['acme_tarif_2026.csv' => self::TARIFF, 'acme_caracteristiques_2026.csv' => self::FEATURES_WITHOUT_COLLISION], (string) $model->id);
        $this->simulate($id);

        self::assertCount(0, $this->get('/admin/catalog-assistant/deposit/'.$id)->filter('[data-testid="catalog-assistant-deposit-unmatched-files"]'));
    }
}
