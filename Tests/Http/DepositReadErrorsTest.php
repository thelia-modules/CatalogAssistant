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

use CatalogAssistant\Analysis\Run\AnalysisRunner;
use CatalogAssistant\Model\AnalysisRunQuery;
use CatalogAssistant\Model\DepositQuery;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CatalogAssistant\Tests\Unit\Supplier\SupplierModelDefinitionTest;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\DomCrawler\Crawler;
use Thelia\Model\Lang;

/**
 * A file that cannot be read when the merchant asks for the simulation, the import or the analysis gives a message, never
 * a page of error.
 */
final class DepositReadErrorsTest extends DepositScreenTestCase
{
    private const HEADERS = ['Référence', 'Désignation', 'Famille', 'Marque', 'Prix achat HT', 'Stock', 'Poids (g)', 'EAN', 'Taille', 'Descriptif'];
    private const FEATURES = "Référence;Caractéristique;Valeur\nCA-100-S;Couleur;NR\nCA-100-S;Matière;ABS\n";

    /**
     * @param array<string, list<list<mixed>>> $sheets
     */
    private function workbook(array $sheets): string
    {
        $path = tempnam(sys_get_temp_dir(), 'ca-wb-');
        $writer = new Writer();
        $writer->openToFile($path);
        $first = true;

        foreach ($sheets as $name => $lines) {
            $sheet = $first ? $writer->getCurrentSheet() : $writer->addNewSheetAndMakeItCurrent();
            $sheet->setName((string) $name);
            $first = false;

            foreach ($lines as $line) {
                $writer->addRow(new Row(array_map(static fn (mixed $value): Cell => Cell::fromValue($value), $line)));
            }
        }

        $writer->close();
        $content = (string) file_get_contents($path);
        unlink($path);

        return $content;
    }

    /**
     * The example model, which reads the sheet "Tarif" of a workbook.
     */
    private function workbookModel(): SupplierModelDefinition
    {
        $model = SupplierModelDefinitionTest::example();
        $locale = Lang::getDefaultLanguage()->getLocale();
        $model['profile'] = json_decode(str_replace('fr_FR', $locale, (string) json_encode($model['profile'])), true, 32, \JSON_THROW_ON_ERROR);

        return (new SupplierModelRepository())->save(SupplierModelDefinition::fromArray($model));
    }

    private function depositOfWorkbook(): int
    {
        $model = $this->workbookModel();

        return $this->depositFiles([
            'acme_tarif_2026.xlsx' => $this->workbook(['Tarif' => [self::HEADERS, ['CA-100-S', 'CASQUE JET ABS', 'CASQUES JET', 'Acme', 40, 5, 1250, '', 'S', 'Jet helmet']]]),
            'acme_caracteristiques_2026.csv' => self::FEATURES,
        ], (string) $model->id);
    }

    private function pathOfFile(int $depositId, int $position): string
    {
        return json_decode(DepositQuery::create()->findPk($depositId)->getFiles(), true, 16, \JSON_THROW_ON_ERROR)[$position]['path'];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function brokenFiles(): iterable
    {
        yield 'a sheet the model reads is gone' => ['sheet'];
        yield 'a formula without a result' => ['formula'];
        yield 'a file that is not a workbook' => ['garbage'];
        yield 'a file that vanished' => ['gone'];
    }

    private function breakTheFile(string $path, string $how): void
    {
        match ($how) {
            'sheet' => file_put_contents($path, $this->workbook(['Prix' => [['Référence'], ['CA-100-S']]])),
            'formula' => file_put_contents($path, $this->workbook(['Tarif' => [[...self::HEADERS, 'Net'], ['CA-100-S', 'CASQUE', 'C', 'Acme', 40, 5, 1250, '', 'S', 'x', '=E2*2']]])),
            'garbage' => file_put_contents($path, 'this is not a workbook'),
            'gone' => unlink($path),
        };
    }

    private function preparationError(int $depositId): string
    {
        $error = $this->get('/admin/catalog-assistant/deposit/'.$depositId)->filter('[data-testid="catalog-assistant-deposit-preparation-error"]');
        self::assertResponseIsSuccessful();

        return 0 === $error->count() ? '' : $error->text();
    }

    private function flash(): string
    {
        return implode(' ', $this->client->getCrawler()->filter('[data-testid="bo-flash-error"]')->each(static fn (Crawler $node): string => $node->text()));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('brokenFiles')]
    public function testASimulationOfAFileThatCannotBeReadGivesAMessage(string $how): void
    {
        $this->loginAs($this->factory->admin());
        $id = $this->depositOfWorkbook();
        $token = $this->token();
        $this->breakTheFile($this->pathOfFile($id, 0), $how);

        $this->post('/admin/catalog-assistant/deposit/'.$id.'/simulate', ['_token' => $token]);
        self::assertResponseRedirects('/admin/catalog-assistant/deposit/'.$id);
        $this->runQueuedDepositPreparation();

        self::assertNotSame('', $this->preparationError($id), 'the merchant is told, on the page');
        self::assertSame([], $this->starter->started, 'no job was started');
        self::assertNull(DepositQuery::create()->findPk($id)->getSimulationJobId());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('brokenFiles')]
    public function testAnImportOfAFileThatChangedOrWentAfterTheSimulationGivesAMessage(string $how): void
    {
        $this->loginAs($this->factory->admin());
        $id = $this->depositOfWorkbook();
        $token = $this->token();

        $this->simulate($id);
        self::assertCount(1, $this->starter->started);
        $this->finish($this->jobOf($id, 'SimulationJobId'));
        $this->breakTheFile($this->pathOfFile($id, 0), $how);

        $this->post('/admin/catalog-assistant/deposit/'.$id.'/import', ['_token' => $token, 'confirm' => '1']);

        self::assertResponseRedirects('/admin/catalog-assistant/deposit/'.$id);
        $this->runQueuedDepositPreparation();

        self::assertNotSame('', $this->preparationError($id));
        self::assertCount(1, $this->starter->started, 'no import was started');
        self::assertNull(DepositQuery::create()->findPk($id)->getImportJobId());
    }

    public function testThePreparationKeepsWorkingWhenTheMerchantLeavesAndWhateverTheTimeLimit(): void
    {
        $this->loginAs($this->factory->admin());
        $id = $this->depositOfWorkbook();
        $token = $this->token();
        $limit = (string) \ini_get('max_execution_time');
        $abort = ignore_user_abort();

        try {
            foreach ([['simulate', []], ['import', ['confirm' => '1']]] as [$action, $extra]) {
                $this->post('/admin/catalog-assistant/deposit/'.$id.'/'.$action, ['_token' => $token] + $extra);

                // Without a queue the worker is the request itself: it starts from the limits of the server
                ignore_user_abort(false);
                set_time_limit(30);
                $this->runQueuedDepositPreparation();

                self::assertSame(1, ignore_user_abort(), $action.' goes on when the merchant closes the page');
                self::assertSame('0', \ini_get('max_execution_time'), $action.' has no time limit');

                if ('simulate' === $action) {
                    $this->finish($this->jobOf($id, 'SimulationJobId'));
                }
            }
        } finally {
            set_time_limit((int) $limit);
            ignore_user_abort((bool) $abort);
        }
    }

    public function testAnAnalysisOfAFileThatVanishedEndsWithAMessageAndNoCall(): void
    {
        $this->loginAs($this->factory->admin());
        $id = $this->depositFiles(['tarif.csv' => "Référence;Désignation\nA-1;Casque\n"]);
        $this->post('/admin/catalog-assistant/deposit/'.$id.'/analyse', ['_token' => $this->token()]);
        unlink($this->pathOfFile($id, 0));

        $this->runQueuedAnalysis();

        $run = AnalysisRunQuery::create()->findOne();
        self::assertSame('failed', $run->getStatus());
        self::assertNotNull($run->getError());
        self::assertSame([], $this->gateway->script->requests);

        $page = $this->get('/admin/catalog-assistant/deposit/'.$id);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString($run->getError(), $page->filter('body')->html() ?: '', AnalysisRunner::UNREADABLE_FILE);
    }
}
