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

use CatalogAssistant\Absence\AfterImportHandler;
use CatalogAssistant\Absence\WithdrawnProducts;
use CatalogAssistant\Event\SheetsPublishedEvent;
use CatalogAssistant\Model\DepositQuery;
use CatalogAssistant\Model\ImportRunQuery;
use CatalogAssistant\Model\Map\DepositTableMap;
use CatalogAssistant\Model\Map\ImportRunTableMap;
use CatalogAssistant\Model\Map\SheetStateTableMap;
use CatalogAssistant\Security\CatalogAssistantResources;
use CatalogAssistant\Sheet\SheetStateRepository;
use CatalogAssistant\Sheet\SheetStatus;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Tests\Integration\Absence\SupplierDeliveries;
use CatalogAssistant\Tests\Integration\CreatesProducts;
use CsvImporter\Job\RunCatalogImportJob;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Propel;
use Symfony\Component\DomCrawler\Crawler;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Model\Lang;
use Thelia\Model\Map\ProductTableMap;
use Thelia\Model\ProductI18n;
use Thelia\Model\ProductQuery;

/**
 * Taking offline the products a new file of a supplier no longer holds, then the screen of those products.
 */
final class WithdrawnScreensTest extends DepositScreenTestCase
{
    use CreatesProducts;
    use SupplierDeliveries;

    private function tariffOf(string ...$lines): array
    {
        $features = "Référence;Caractéristique;Valeur\nAA-1-S;Couleur;NR\nAA-1-S;Matière;ABS\n";

        return [
            'acme_tarif_2026.csv' => "Référence;Désignation;Famille;Marque;Prix achat HT;Stock;Poids (g);EAN;Taille;Descriptif\n".implode("\n", $lines)."\n",
            'acme_caracteristiques_2026.csv' => $features,
        ];
    }

    private function simulatedDeposit(string ...$lines): int
    {
        $id = $this->depositFiles($this->tariffOf(...$lines), (string) $this->model->id);
        $this->simulate($id);
        $this->run_($this->jobOf($id, 'SimulationJobId'));

        return $id;
    }

    private function deliveredCatalog(): void
    {
        $this->model = $this->savedModel();
        $this->loginAs($this->factory->admin());
        // DD stays offline: it is neither counted nor listed
        $id = $this->simulatedDeposit($this->line('AA-1-S'), $this->line('BB-1-S'), $this->line('CC-1-S'), $this->line('DD-1-S'));
        $page = $this->get('/admin/catalog-assistant/deposit/'.$id);
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-deposit-import-form"]'));
        self::assertCount(0, $page->filter('[data-testid="catalog-assistant-deposit-withdraw-absent"]'), 'no product is absent: no box');
        $this->import($id);
        $this->run_($this->jobOf($id, 'ImportJobId'));
        $this->putOnline(['AA-1', 'BB-1', 'CC-1']);
    }

    private function withdrawChoiceOf(int $depositId): bool
    {
        ImportRunTableMap::clearInstancePool();

        return (bool) ImportRunQuery::create()->filterByDepositId($depositId)->filterByDryRun(false)->orderById(Criteria::DESC)->findOne()?->getWithdrawAbsent();
    }

    /**
     * @return array<string, string> the form of the page, the box ticked: it sends the number of absent products it shows
     */
    private function importAsked(Crawler $page): array
    {
        return ['_token' => $this->token(), 'confirm' => '1', 'withdraw_absent' => '1', 'absent_shown' => (string) $page->filter('input[name="absent_shown"]')->attr('value')];
    }

    public function testTheImportIsRefusedWhenMoreProductsAreAbsentThanThePageShowed(): void
    {
        $this->deliveredCatalog();
        $id = $this->simulatedDeposit($this->line('AA-1-S', '41,00'));
        $asked = $this->importAsked($this->get('/admin/catalog-assistant/deposit/'.$id));
        self::assertSame('2', $asked['absent_shown']);
        // A third product of the supplier is absent since the page was shown
        $this->putOnline(['DD-1']);
        $refused = 'The number of absent products is no longer the one shown: simulate again';

        foreach ([$asked, ['absent_shown' => ''] + $asked, ['absent_shown' => '-1'] + $asked, ['absent_shown' => 'all'] + $asked, array_diff_key($asked, ['absent_shown' => true])] as $sent) {
            $this->post('/admin/catalog-assistant/deposit/'.$id.'/import', $sent);
            self::assertStringContainsString($refused, $this->get('/admin/catalog-assistant/deposit/'.$id)->text());
            self::assertFalse($this->withdrawChoiceOf($id));
        }

        $this->post('/admin/catalog-assistant/deposit/'.$id.'/import', ['absent_shown' => '3'] + $asked);
        self::assertTrue($this->withdrawChoiceOf($id), 'as many as shown');
    }

    public function testAnImportIsRefusedAfterAnotherImportOfTheSupplierSinceItsSimulation(): void
    {
        $this->deliveredCatalog();
        $first = $this->simulatedDeposit($this->line('AA-1-S', '41,00'));
        $second = $this->simulatedDeposit($this->line('AA-1-S', '43,00'), $this->line('BB-1-S'), $this->line('CC-1-S'));
        $this->import($second);
        $this->run_($this->jobOf($second, 'ImportJobId'));

        $this->post('/admin/catalog-assistant/deposit/'.$first.'/import', ['_token' => $this->token(), 'confirm' => '1']);

        self::assertStringContainsString('Another import of this supplier was made since the simulation: simulate again', $this->get('/admin/catalog-assistant/deposit/'.$first)->text());
        DepositTableMap::clearInstancePool();
        self::assertNull(DepositQuery::create()->findPk($first)->getImportJobId());
    }

    public function testAFailedFollowUpWithoutTheBoxIsToldAndItsRelaunchTakesNothingOffline(): void
    {
        $first = $this->importWhoseFollowUpFailed();
        static::getContainer()->get(AfterImportHandler::class)(new RunCatalogImportJob((int) $this->jobOf($first, 'ImportJobId')->getId()));
        // BB is back in the next file, DD, online, is not in it
        $this->putOnline(['DD-1']);
        $id = $this->simulatedDeposit($this->line('AA-1-S', '42,00'), $this->line('BB-1-S'));
        $this->import($id);
        $this->run_($this->jobOf($id, 'ImportJobId'));
        self::assertSame(SheetStatus::Withdrawn, $this->statusOfProduct('BB-1'));
        $uri = '/admin/catalog-assistant/deposit/'.$id.'/withdraw-absent';

        // No right to put sheets online is needed: nothing changes of what is online
        $this->loginAs($this->moduleAdmin([AccessManager::VIEW, AccessManager::UPDATE]));
        $page = $this->get('/admin/catalog-assistant/deposit/'.$id);
        self::assertStringContainsString('nothing is taken offline', $page->filter('[data-testid="catalog-assistant-deposit-withdrawal-pending"]')->text());
        self::assertSame(1, $page->filter('[data-testid="catalog-assistant-deposit-withdraw-retry"]')->count());
        $this->post($uri, ['_token' => $this->token()]);

        self::assertResponseRedirects();
        self::assertSame(SheetStatus::ToReview, $this->statusOfProduct('BB-1'));
        self::assertSame(SheetStatus::Withdrawn, $this->statusOfProduct('CC-1'));
        self::assertSame([true, false, false, true], array_map($this->isOnline(...), ['AA-1', 'BB-1', 'CC-1', 'DD-1']));
        self::assertSame(0, $this->retryButtons($id));
    }

    private function statusOfProduct(string $reference): ?SheetStatus
    {
        SheetStateTableMap::clearInstancePool();

        return (new SheetStateRepository())->statusOf($this->idOf($reference));
    }

    public function testTheLinesWithoutAReferenceAreCountedBesideTheBox(): void
    {
        $this->deliveredCatalog();
        $id = $this->simulatedDeposit($this->line('AA-1-S', '41,00'), $this->line(''), $this->line(''));

        $note = $this->get('/admin/catalog-assistant/deposit/'.$id)->filter('[data-testid="catalog-assistant-deposit-empty-references"]');

        self::assertStringContainsString('2 lines of these files have no reference', $note->text());
    }

    public function testTheBoxComesUncheckedWithItsFiguresAndTheImportTakesTheAbsentProductsOffline(): void
    {
        $this->deliveredCatalog();
        $id = $this->simulatedDeposit($this->line('AA-1-S', '41,00'));

        $page = $this->get('/admin/catalog-assistant/deposit/'.$id);
        $box = $page->filter('[data-testid="catalog-assistant-deposit-withdraw-absent"]');
        self::assertCount(1, $box);
        self::assertNull($box->attr('checked'), 'unticked by default');
        $figures = trim($page->filter('[data-testid="catalog-assistant-deposit-withdraw-count"]')->text());
        self::assertStringContainsString('2 of the 3 products', $figures);
        self::assertStringContainsString('BB-1, CC-1', $figures);

        $this->post('/admin/catalog-assistant/deposit/'.$id.'/import', $this->importAsked($page));
        self::assertTrue($this->withdrawChoiceOf($id), 'the choice is recorded when the import is asked');
        $this->runQueuedDepositPreparation();
        $job = $this->run_($this->jobOf($id, 'ImportJobId'));
        self::assertTrue($this->isOnline('BB-1'), 'not before the import is over');

        $pending = $this->get('/admin/catalog-assistant/deposit/'.$id);
        self::assertCount(1, $pending->filter('[data-testid="catalog-assistant-deposit-withdrawal-pending"]'));

        static::getContainer()->get(AfterImportHandler::class)(new RunCatalogImportJob((int) $job->getId()));

        self::assertSame([true, false, false], array_map($this->isOnline(...), ['AA-1', 'BB-1', 'CC-1']));
        $done = $this->get('/admin/catalog-assistant/deposit/'.$id);
        self::assertStringContainsString('2', $done->filter('[data-testid="catalog-assistant-deposit-withdrawal-outcome"]')->text());
        self::assertCount(1, $done->filter('[data-testid="catalog-assistant-deposit-withdrawn-link"]'));
        self::assertCount(1, $this->get('/admin/catalog-assistant')->filter('[data-testid="catalog-assistant-models-withdrawn"]'));
    }

    public function testTickingTheBoxTakesTheRightToPutSheetsOnline(): void
    {
        $this->deliveredCatalog();
        $id = $this->simulatedDeposit($this->line('AA-1-S', '41,00'));
        $this->loginAs($this->moduleAdmin([AccessManager::VIEW, AccessManager::CREATE, AccessManager::UPDATE]));

        self::assertCount(0, $this->get('/admin/catalog-assistant/deposit/'.$id)->filter('[data-testid="catalog-assistant-deposit-withdraw-absent"]'));
        $this->post('/admin/catalog-assistant/deposit/'.$id.'/import', ['_token' => $this->token(), 'confirm' => '1', 'withdraw_absent' => '1']);

        self::assertResponseStatusCodeSame(403);
        DepositTableMap::clearInstancePool();
        self::assertNull(DepositQuery::create()->findPk($id)->getImportJobId());
    }

    /**
     * An import asked with the box ticked, run by CsvImporter, whose follow-up never ran.
     */
    private function importWhoseFollowUpFailed(): int
    {
        $this->deliveredCatalog();
        $id = $this->simulatedDeposit($this->line('AA-1-S', '41,00'));
        $this->post('/admin/catalog-assistant/deposit/'.$id.'/import', $this->importAsked($this->get('/admin/catalog-assistant/deposit/'.$id)));
        $this->runQueuedDepositPreparation();
        $this->run_($this->jobOf($id, 'ImportJobId'));

        return $id;
    }

    private function retryButtons(int $depositId): int
    {
        return $this->get('/admin/catalog-assistant/deposit/'.$depositId)->filter('[data-testid="catalog-assistant-deposit-withdraw-retry"]')->count();
    }

    public function testAFailedFollowUpIsRelaunchedByTheButtonOnceWithTheRightAndTheToken(): void
    {
        $id = $this->importWhoseFollowUpFailed();
        $uri = '/admin/catalog-assistant/deposit/'.$id.'/withdraw-absent';
        self::assertSame(1, $this->retryButtons($id));

        $this->assertWriteIsGuarded($uri, 'publish', [], fn (): bool => $this->isOnline('BB-1'), [AccessManager::VIEW, AccessManager::CREATE, AccessManager::UPDATE]);
        $this->loginAs($this->factory->admin());
        self::assertSame(1, $this->retryButtons($id));

        $this->loginAs($this->moduleAdmin([AccessManager::VIEW, AccessManager::UPDATE]));
        self::assertSame(0, $this->retryButtons($id), 'no button without the right');

        $this->loginAs($this->factory->admin());
        $this->post($uri, ['_token' => $this->token()]);
        self::assertResponseRedirects();
        self::assertSame([true, false, false], array_map($this->isOnline(...), ['AA-1', 'BB-1', 'CC-1']));
        self::assertSame(0, $this->retryButtons($id), 'no button once it succeeded');

        $this->putOnline(['BB-1']);
        $this->post($uri, ['_token' => $this->token()]);
        self::assertTrue($this->isOnline('BB-1'), 'no effect once it succeeded');
    }

    public function testTheRelaunchSaysWhenMoreProductsAreAbsentThanAnnounced(): void
    {
        $id = $this->importWhoseFollowUpFailed();
        // DD, absent from the file, is put online after the number was announced
        $this->putOnline(['DD-1']);

        $this->post('/admin/catalog-assistant/deposit/'.$id.'/withdraw-absent', ['_token' => $this->token()]);
        $page = $this->get('/admin/catalog-assistant/deposit/'.$id);

        self::assertSame([true, true, true], array_map($this->isOnline(...), ['BB-1', 'CC-1', 'DD-1']));
        self::assertStringContainsString('simulate it again, then import with the box ticked', $page->filter('[data-testid="catalog-assistant-deposit-withdrawal-refused"]')->text());
        self::assertStringNotContainsString('The products absent from the files are taken offline', $page->text());
        self::assertSame(0, $this->retryButtons($id));
    }

    public function testNoRelaunchLongAfterTheEndOfTheImport(): void
    {
        $id = $this->importWhoseFollowUpFailed();
        $this->jobOf($id, 'ImportJobId')->setFinishedAt(new \DateTime('-25 hours'))->save();

        $page = $this->get('/admin/catalog-assistant/deposit/'.$id);
        self::assertStringContainsString('more than 24 hours ago', $page->filter('[data-testid="catalog-assistant-deposit-withdrawal-pending"]')->text());
        self::assertSame(0, $this->retryButtons($id));
        $this->post('/admin/catalog-assistant/deposit/'.$id.'/withdraw-absent', ['_token' => $this->token()]);

        self::assertStringContainsString('more than 24 hours ago', $this->get('/admin/catalog-assistant/deposit/'.$id)->text());
        self::assertSame([true, true], array_map($this->isOnline(...), ['BB-1', 'CC-1']));
    }

    public function testNoRelaunchAfterALaterImportOfTheSupplier(): void
    {
        $first = $this->importWhoseFollowUpFailed();
        $second = $this->simulatedDeposit($this->line('AA-1-S', '43,00'), $this->line('BB-1-S'), $this->line('CC-1-S'));
        $this->import($second);
        $this->run_($this->jobOf($second, 'ImportJobId'));

        self::assertSame(0, $this->retryButtons($first));
        $this->post('/admin/catalog-assistant/deposit/'.$first.'/withdraw-absent', ['_token' => $this->token()]);

        self::assertResponseRedirects();
        self::assertSame([true, true, true], array_map($this->isOnline(...), ['AA-1', 'BB-1', 'CC-1']));
    }

    public function testTheDepositPageSaysHowManyAbsentProductsHaveNoKnownOrigin(): void
    {
        $this->deliveredCatalog();
        Propel::getConnection()->prepare('UPDATE `catalog_assistant_sheet_state` s INNER JOIN `product` p ON p.`id` = s.`product_id` SET s.`created_by_model_id` = NULL WHERE p.`ref` = ?')->execute(['BB-1']);
        $id = $this->simulatedDeposit($this->line('AA-1-S', '41,00'));

        $page = $this->get('/admin/catalog-assistant/deposit/'.$id);

        self::assertStringContainsString('1 other products', $page->filter('[data-testid="catalog-assistant-deposit-unknown-origin"]')->text());
        self::assertStringContainsString('1 of the 2 products', $page->filter('[data-testid="catalog-assistant-deposit-withdraw-count"]')->text());
    }

    private function withdrawnProduct(string $reference, SupplierModelDefinition $model, bool $visible = false): int
    {
        $id = $this->createProduct($reference, $visible);
        (new ProductI18n())->setId($id)->setLocale(Lang::getDefaultLanguage()->getLocale())->setTitle('Title of '.$reference)->save();
        (new SheetStateRepository())->set($id, SheetStatus::Withdrawn, null, $model->id);
        (new SheetStateRepository())->noteOrigin($id, $model->id);
        Propel::getConnection()->prepare('UPDATE `catalog_assistant_sheet_state` SET `withdrawn_at` = NOW(), `state_before_withdrawal` = ? WHERE `product_id` = ?')->execute([SheetStatus::Validated->value, $id]);
        SheetStateTableMap::clearInstancePool();

        return $id;
    }

    private function exists(int $productId): bool
    {
        ProductTableMap::clearInstancePool();

        return null !== ProductQuery::create()->findPk($productId);
    }

    /**
     * @return list<string>
     */
    private function referencesShown(Crawler $page): array
    {
        return $page->filter('[data-testid="catalog-assistant-withdrawn-reference"]')->each(static fn (Crawler $cell): string => trim($cell->text()));
    }

    public function testTheScreenListsTheWithdrawnProductsOfTheModelByPage(): void
    {
        $model = $this->savedModel();
        $other = $this->savedModel('Another supplier');
        $this->withdrawnProduct('OTHER-1', $other);
        $this->withdrawnProduct('PUT-BACK', $model, true);

        for ($index = 0; $index <= WithdrawnProducts::PAGE_SIZE; ++$index) {
            $this->withdrawnProduct(\sprintf('GONE-%03d', $index), $model);
        }

        $this->loginAs($this->moduleAdmin([AccessManager::VIEW]));
        $first = $this->get('/admin/catalog-assistant/model/'.$model->id.'/withdrawn');
        self::assertResponseIsSuccessful();
        self::assertCount(WithdrawnProducts::PAGE_SIZE, $this->referencesShown($first));
        self::assertStringContainsString('Title of GONE-000', $first->filter('[data-testid="catalog-assistant-withdrawn-table"]')->text());
        self::assertCount(0, $first->filter('[data-testid="catalog-assistant-withdrawn-actions"]'), 'seeing gives no action');
        self::assertCount(0, $first->filter('[data-testid="catalog-assistant-withdrawn-select"]'));

        $second = $this->get('/admin/catalog-assistant/model/'.$model->id.'/withdrawn?page=2');
        self::assertCount(1, $this->referencesShown($second));
        $all = [...$this->referencesShown($first), ...$this->referencesShown($second)];
        self::assertNotContains('OTHER-1', $all);
        self::assertNotContains('PUT-BACK', $all);

        $this->loginAs($this->factory->restrictedAdmin([]));
        $this->get('/admin/catalog-assistant/model/'.$model->id.'/withdrawn');
        self::assertResponseStatusCodeSame(403);
    }

    public function testPuttingOnlineAgainTakesTheRightAndTheTokenAndGivesBackTheState(): void
    {
        $model = $this->savedModel();
        $id = $this->withdrawnProduct('GONE-1', $model);
        $uri = '/admin/catalog-assistant/model/'.$model->id.'/withdrawn/restore';
        $published = [];
        static::getContainer()->get('event_dispatcher')->addListener(SheetsPublishedEvent::class, static function (SheetsPublishedEvent $event) use (&$published): void {
            $published[] = $event;
        });

        $this->assertWriteIsGuarded($uri, 'publish', ['product_ids' => [(string) $id]], fn (): bool => $this->isOnline('GONE-1'), [AccessManager::VIEW, AccessManager::CREATE, AccessManager::UPDATE]);

        $this->loginAs($this->factory->admin());
        $this->post($uri, ['_token' => $this->token(), 'product_ids' => [(string) $id]]);

        self::assertResponseRedirects();
        self::assertTrue($this->isOnline('GONE-1'));
        SheetStateTableMap::clearInstancePool();
        self::assertSame(SheetStatus::Validated, (new SheetStateRepository())->statusOf($id));
        self::assertCount(1, $published);
    }

    public function testDeletingTakesTheRightOfTheCatalogAndTheToken(): void
    {
        $model = $this->savedModel();
        $id = $this->withdrawnProduct('GONE-1', $model);
        $uri = '/admin/catalog-assistant/model/'.$model->id.'/withdrawn/delete';

        $this->assertWriteIsGuarded($uri, 'product delete', ['product_ids' => [(string) $id], 'confirm' => '1'], fn (): bool => $this->exists($id), [AccessManager::VIEW, AccessManager::CREATE, AccessManager::UPDATE]);

        $this->loginAs($this->factory->restrictedAdmin([AdminResources::PRODUCT => [AccessManager::DELETE], CatalogAssistantResources::PUBLISH => [AccessManager::UPDATE]]));
        $this->post($uri, ['_token' => 'x', 'product_ids' => [(string) $id], 'confirm' => '1']);
        self::assertResponseStatusCodeSame(403, 'the right on products without the one to see the assistant');
    }

    public function testADeletionIsConfirmedThenEachProductIsCheckedAgain(): void
    {
        $model = $this->savedModel();
        $gone = $this->withdrawnProduct('GONE-1', $model);
        $back = $this->withdrawnProduct('GONE-2', $model);
        $foreign = $this->withdrawnProduct('OTHER-1', $this->savedModel('Another supplier'));
        $uri = '/admin/catalog-assistant/model/'.$model->id.'/withdrawn/delete';
        $ids = [(string) $gone, (string) $back, (string) $foreign];
        $this->loginAs($this->factory->admin());

        $confirmation = $this->post($uri, ['_token' => $this->token(), 'product_ids' => $ids]);
        self::assertResponseIsSuccessful();
        $count = $confirmation->filter('[data-testid="catalog-assistant-withdrawn-confirm-count"]');
        self::assertSame('2', $count->attr('data-count'));
        self::assertStringContainsString('cannot be undone', $count->text());
        self::assertSame([true, true, true], array_map($this->exists(...), [$gone, $back, $foreign]), 'nothing is deleted before the confirmation');

        // Put online by someone else between the two pages
        $this->putOnline(['GONE-2']);
        $this->post($uri, ['_token' => $this->token(), 'product_ids' => $ids, 'confirm' => '1']);

        self::assertResponseRedirects();
        self::assertSame([false, true, true], array_map($this->exists(...), [$gone, $back, $foreign]));
    }
}
