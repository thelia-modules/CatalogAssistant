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

use CatalogAssistant\Admin\Presenter\SeriesPresenter;
use CatalogAssistant\Model\DepositQuery;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CatalogAssistant\Tests\Ai\ScriptedGateway;
use CatalogAssistant\Tests\Unit\Supplier\SupplierModelDefinitionTest;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The pages that refresh read no file: what they say of the files comes from what was read when they were deposited.
 */
final class StoredHeadersScreensTest extends DepositScreenTestCase
{
    private const TARIFF = "Référence;Désignation;Famille;Marque;Prix achat HT;Stock;Poids (g);EAN;Taille;Descriptif\nCA-100-S;CASQUE JET ABS;CASQUES JET;Acme;40,00;5;1250;;S;Jet helmet\n";
    private const FEATURES = "Référence;Caractéristique;Valeur\nCA-100-S;Couleur;NR\n";

    private function pathOfFile(int $depositId, int $position): string
    {
        return json_decode(DepositQuery::create()->findPk($depositId)->getFiles(), true, 16, \JSON_THROW_ON_ERROR)[$position]['path'];
    }

    public function testTheRecognitionComesFromTheHeadersKeptAtTheDepositNotFromTheFiles(): void
    {
        $this->loginAs($this->factory->admin());
        $this->savedModel();
        $id = $this->depositFiles(['acme_tarif_2026.csv' => self::TARIFF, 'acme_caracteristiques_2026.csv' => self::FEATURES]);

        $stored = json_decode(DepositQuery::create()->findPk($id)->getFiles(), true, 16, \JSON_THROW_ON_ERROR);
        self::assertSame('Référence', $stored[0]['headers'][0], 'the headers were read once, at the deposit');

        foreach ([0, 1] as $position) {
            file_put_contents($this->pathOfFile($id, $position), "Nothing;Like;The;Supplier\n1;2;3;4\n");
        }

        $page = $this->get('/admin/catalog-assistant/deposit/'.$id);

        self::assertResponseIsSuccessful();
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-deposit-recognized"]'), 'the page did not open the files: it still says what it said at the deposit');
        self::assertStringContainsString('Acme Distribution', $page->filter('[data-testid="catalog-assistant-deposit-recognized"]')->text());
    }

    private function twoLineModel(): void
    {
        $data = SupplierModelDefinitionTest::example();
        $data['name'] = 'Double header zz';
        $data['recognition'] = ['headers' => ['REF', 'Dimensions Longueur', 'Dimensions Largeur', 'Dimensions Poids', 'Prix HT']];
        $data['files'] = [['role' => 'price', 'pattern' => 'acme_tarif_*', 'sheet' => null, 'layout' => 'wide', 'key' => 'REF', 'headerLines' => 2]];
        $data['profile']['columns'] = ['REF' => ['field' => 'reference'], 'Prix HT' => ['field' => 'price']];
        $data['profile']['rules'] = [];

        (new SupplierModelRepository())->save(SupplierModelDefinition::fromArray($data));
    }

    public function testAKnownModelOnTwoHeaderLinesIsRecognisedOnTheDepositPageOfATextFile(): void
    {
        $this->loginAs($this->factory->admin());
        $this->twoLineModel();

        $id = $this->depositFiles(['acme_tarif_2026.csv' => "REF;Dimensions;;;Prix\n;Longueur;Largeur;Poids;HT\nA1;10;5;2,5;12,00\n"]);
        $page = $this->get('/admin/catalog-assistant/deposit/'.$id);

        self::assertResponseIsSuccessful();
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-deposit-recognized"]'));
        self::assertStringContainsString('Double header zz', $page->filter('[data-testid="catalog-assistant-deposit-recognized"]')->text());
    }

    public function testAPlainFileStoresNoSecondReadingAndIsStillRecognisedOnItsFirstLine(): void
    {
        $this->loginAs($this->factory->admin());
        $this->savedModel();
        $id = $this->depositFiles(['acme_tarif_2026.csv' => self::TARIFF, 'acme_caracteristiques_2026.csv' => self::FEATURES]);
        $row = DepositQuery::create()->findPk($id);
        $stored = json_decode($row->getFiles(), true, 16, \JSON_THROW_ON_ERROR);
        self::assertArrayNotHasKey('twoLineHeaders', $stored[0], 'a plain file stores no second reading');

        $page = $this->get('/admin/catalog-assistant/deposit/'.$id);

        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-deposit-recognized"]'));
    }

    public function testADepositMadeBeforeTheHeadersWereKeptSaysItsFilesCannotBeReadAnyMore(): void
    {
        $this->loginAs($this->factory->admin());
        $this->savedModel();
        $id = $this->depositFiles(['acme_tarif_2026.csv' => self::TARIFF]);
        $row = DepositQuery::create()->findPk($id);
        $row->setFiles(json_encode(array_map(static fn (array $file): array => array_diff_key($file, ['headers' => 1, 'sheets' => 1]), json_decode($row->getFiles(), true, 16, \JSON_THROW_ON_ERROR)), \JSON_THROW_ON_ERROR))->save();

        $page = $this->get('/admin/catalog-assistant/deposit/'.$id);

        self::assertResponseIsSuccessful();
        self::assertCount(0, $page->filter('[data-testid="catalog-assistant-deposit-recognized"]'));
    }

    public function testThePageOfASeriesShowsTheExamplesOfTheFirstLinesOnly(): void
    {
        $this->loginAs($this->factory->admin());
        $this->createTheShop();
        $this->gateway->script = new ScriptedGateway($this->seriesAnswers());
        $lines = [];

        foreach (range(1, SeriesPresenter::SAMPLE_ROWS + 100) as $number) {
            $lines[] = \sprintf('HJ-%d-S;Casque jet ABS %d;CASQUES JET;S;40,50;%s', $number, $number, $number <= SeriesPresenter::SAMPLE_ROWS ? 'ACME' : 'LATE');
        }

        $analysed = $this->analysedSeries();
        $series = $analysed['series'];
        file_put_contents($this->pathOfFile($analysed['deposit'], 0), "Référence;Désignation;Famille;Taille;Prix achat;Marque\n".implode("\n", $lines)."\n");
        $page = $this->get('/admin/catalog-assistant/series/'.$series);

        self::assertResponseIsSuccessful();
        $columns = $page->filter('[data-testid="catalog-assistant-series-column"]');
        $examples = [];

        foreach ($columns as $column) {
            $node = new Crawler($column);
            $examples[trim($node->filter('td, th')->first()->text())] = $node->filter('[data-testid="catalog-assistant-series-column-examples"] .badge')->each(static fn (Crawler $badge): string => trim($badge->text()));
        }

        self::assertSame(['ACME'], $examples['Marque'] ?? null, 'a value that only appears after the first lines is not an example');
    }
}
