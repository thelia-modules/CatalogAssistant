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

use CatalogAssistant\Ai\MonthlyCeiling;
use CatalogAssistant\CatalogAssistant;
use CatalogAssistant\Deposit\DepositRetention;
use CatalogAssistant\Sheet\SheetStatus;
use CatalogAssistant\Tests\Ai\SpendingGateway;
use CatalogAssistant\Tests\Integration\Sheet\Review\ReviewFixtures;
use Symfony\Component\DomCrawler\Crawler;
use Thelia\Core\Security\AccessManager;
use Thelia\Model\Admin;
use Thelia\Model\AdminLogQuery;
use Thelia\Model\Module;
use Thelia\Model\ModuleQuery;
use Thelia\Model\ProfileModule;
use Thelia\Test\WebIntegrationTestCase;

final class IndexScreenTest extends WebIntegrationTestCase
{
    use ModelScreenSupport;
    use ReviewFixtures;

    protected function setUp(): void
    {
        parent::setUp();

        $this->startScreens();
    }

    protected function tearDown(): void
    {
        $this->stopScreens();
        $this->forgetTheLanguages();

        parent::tearDown();
    }

    public function testAnAdminWithoutTheModuleAccessIsForbiddenAndTheDenialIsLogged(): void
    {
        $this->loginAs($this->factory->restrictedAdmin([]));
        $logged = AdminLogQuery::create()->count();

        $this->get('/admin/catalog-assistant');

        self::assertResponseStatusCodeSame(403);
        self::assertSame($logged + 1, AdminLogQuery::create()->count());
    }

    public function testAnAdminWhoOnlyHoldsTheToolsResourceIsForbidden(): void
    {
        $this->loginAs($this->factory->restrictedAdmin(['admin.tools' => [AccessManager::VIEW]]));

        $this->get('/admin/catalog-assistant');

        self::assertResponseStatusCodeSame(403);
    }

    public function testAnAdminWhoOnlyHoldsThePublishResourceIsForbiddenToo(): void
    {
        $this->loginAs($this->factory->restrictedAdmin(['admin.catalogassistant.publish' => [AccessManager::VIEW, AccessManager::UPDATE]]));

        $this->get('/admin/catalog-assistant');

        self::assertResponseStatusCodeSame(403);
    }

    public function testAVisitorWhoIsNotLoggedInIsSentToTheLogin(): void
    {
        $this->get('/admin/catalog-assistant');

        self::assertResponseRedirects();
        self::assertStringContainsString('/admin/login', (string) $this->client->getResponse()->headers->get('Location'));
    }

    public function testTheViewAccessOpensTheSkeletonPageAndNothingIsCachedAnywhere(): void
    {
        $this->loginAs($this->moduleAdmin([AccessManager::VIEW]));

        $page = $this->get('/admin/catalog-assistant');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-index"]'));
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-page"]'));
        self::assertSame('Catalog assistant', trim($page->filter('h1')->text()));
        self::assertCount(1, $page->filter('nav[aria-label="breadcrumb"] a[href$="/admin/tools"]'));
        $cacheControl = (string) $this->client->getResponse()->headers->get('Cache-Control');
        self::assertStringContainsString('no-store', $cacheControl);
        self::assertStringContainsString('private', $cacheControl);
    }

    public function testTheSuperAdministratorOpensThePage(): void
    {
        $this->loginAs($this->factory->admin());

        $this->get('/admin/catalog-assistant');

        self::assertResponseIsSuccessful();
    }

    public function testTheToolsMenuAndTheToolsPageOfferTheScreenOnlyToAnAdminWhoMayView(): void
    {
        $this->loginAs($this->moduleAdmin([AccessManager::VIEW], true));
        $page = $this->get('/admin/tools');
        self::assertCount(1, $page->filter('[data-testid="bo-main-nav"] a[href$="/admin/catalog-assistant"]'));
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-tools-entry"] a[href$="/admin/catalog-assistant"]'));
        self::assertCount(0, $page->filter('[id="catalog-assistant-menu-entry"]'), 'the Tools page repeats the menu entries, an id would be on the page twice');

        $this->loginAs($this->moduleAdmin([AccessManager::CREATE, AccessManager::UPDATE], true));
        $page = $this->get('/admin/tools');
        self::assertCount(0, $page->filter('a[href$="/admin/catalog-assistant"]'), 'no entry without the view access');
        self::assertCount(0, $page->filter('[data-testid="catalog-assistant-tools-entry"]'));

        $this->loginAs($this->factory->restrictedAdmin(['admin.tools' => [AccessManager::VIEW]]));
        $page = $this->get('/admin/tools');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $page->filter('a[href$="/admin/catalog-assistant"]'));
    }

    public function testTheListShowsEachModelWithItsCountsAndTheLinksToItsScreens(): void
    {
        $first = $this->supplierModel('Alpha supplier');
        $second = $this->supplierModel('Beta supplier');
        $this->sheet($first, 'A-1', SheetStatus::Imported);
        $this->sheet($first, 'A-2', SheetStatus::ToReview);
        $this->sheet($first, 'A-3', SheetStatus::ToReview);
        $this->sheet($second, 'B-1', SheetStatus::Online);
        $this->loginAs($this->moduleAdmin([AccessManager::VIEW, AccessManager::CREATE, AccessManager::UPDATE]));

        $page = $this->get('/admin/catalog-assistant');

        self::assertResponseIsSuccessful();
        $rows = $page->filter('[data-testid="catalog-assistant-models-row"]');
        self::assertCount(2, $rows);
        $alpha = $rows->reduce(static fn (Crawler $row): bool => (string) $first === $row->attr('data-model-id'))->first();
        self::assertSame('Alpha supplier', trim($alpha->filter('[data-testid="catalog-assistant-models-name"]')->text()));
        self::assertSame('3', trim($alpha->filter('[data-testid="catalog-assistant-models-sheets"]')->text()));
        self::assertSame('2', trim($alpha->filter('[data-testid="catalog-assistant-models-to-review"]')->text()));
        self::assertSame('None', trim($alpha->filter('[data-testid="catalog-assistant-models-last-deposit"]')->text()));
        self::assertCount(1, $alpha->filter(\sprintf('a[data-testid="catalog-assistant-models-review"][href$="/admin/catalog-assistant/model/%d/review"]', $first)));
        self::assertCount(1, $alpha->filter(\sprintf('a[data-testid="catalog-assistant-models-writing"][href$="/admin/catalog-assistant/model/%d/writing"]', $first)));
        self::assertCount(1, $alpha->filter(\sprintf('a[data-testid="catalog-assistant-models-features"][href$="/admin/catalog-assistant/model/%d/features"]', $first)));
        self::assertCount(1, $page->filter('a[data-testid="catalog-assistant-models-new-deposit"][href$="/admin/catalog-assistant/deposit"]'));
        self::assertCount(0, $page->filter('[data-testid="catalog-assistant-models-empty"]'));
    }

    public function testAnEmptyListSaysSoAndLinksToTheDeposit(): void
    {
        $this->loginAs($this->moduleAdmin([AccessManager::VIEW, AccessManager::CREATE]));

        $page = $this->get('/admin/catalog-assistant');

        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-models-empty"]'));
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-models-empty"] a[href$="/admin/catalog-assistant/deposit"]'));
        self::assertCount(0, $page->filter('[data-testid="catalog-assistant-models-table"]'));
    }

    public function testAnEmptyListOffersNoDepositToWhoMayNotCreate(): void
    {
        $this->loginAs($this->moduleAdmin([AccessManager::VIEW, AccessManager::UPDATE]));

        $page = $this->get('/admin/catalog-assistant');

        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-models-empty"]'));
        self::assertCount(0, $page->filter('[data-testid="catalog-assistant-models-empty-deposit"]'));
        self::assertCount(0, $page->filter('a[href$="/admin/catalog-assistant/deposit"]'));
    }

    public function testTheViewAccessAloneOffersNeitherADepositNorADeletion(): void
    {
        $model = $this->supplierModel('Read only supplier');
        $this->sheet($model, 'R-1', SheetStatus::Imported);
        $this->loginAs($this->moduleAdmin([AccessManager::VIEW]));

        $page = $this->get('/admin/catalog-assistant');

        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-models-row"]'));
        self::assertCount(0, $page->filter('[data-testid="catalog-assistant-models-new-deposit"]'));
        self::assertCount(0, $page->filter('[data-testid^="catalog-assistant-models-remove"]'));
        self::assertCount(0, $page->filter('form[action*="/delete"]'));
    }

    public function testADeletionIsOfferedWithTheUpdateAccessAndTheDialogSaysWhatGoesAndWhatStays(): void
    {
        $model = $this->supplierModel('Deletable supplier');
        $this->loginAs($this->moduleAdmin([AccessManager::VIEW, AccessManager::UPDATE]));

        $page = $this->get('/admin/catalog-assistant');

        self::assertCount(1, $page->filter(\sprintf('[data-testid="catalog-assistant-models-remove-%d"]', $model)));
        $dialog = $page->filter(\sprintf('#catalog-assistant-model-remove-%d', $model));
        self::assertCount(1, $dialog);
        self::assertStringEndsWith(\sprintf('/admin/catalog-assistant/model/%d/delete', $model), (string) $dialog->filter('form')->attr('action'));
        self::assertCount(1, $dialog->filter('input[name="_token"]'));
        $message = $dialog->filter('.modal-body')->text();
        self::assertStringContainsString('series of columns', $message);
        self::assertStringContainsString('writing and analysis runs', $message);
        self::assertStringContainsString('its proposals and the import profile it created will be deleted', $message);
        self::assertStringContainsString('products already imported stay', $message);
    }

    public function testTheNameOfAModelIsShownAsTextNeverAsMarkup(): void
    {
        $this->supplierModel('<script>alert(1)</script> Supplier');
        $this->loginAs($this->moduleAdmin([AccessManager::VIEW, AccessManager::UPDATE]));

        $this->get('/admin/catalog-assistant');

        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('<script>alert(1)</script>', $html);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt; Supplier', $html);
    }

    public function testTheRetentionFormIsOfferedWithTheUpdateAccessAndTheOthersReadTheValue(): void
    {
        $this->loginAs($this->moduleAdmin([AccessManager::VIEW, AccessManager::UPDATE]));
        $page = $this->get('/admin/catalog-assistant');

        $form = $page->filter('form[data-testid="catalog-assistant-retention-form"]');
        self::assertCount(1, $form);
        self::assertStringEndsWith('/admin/catalog-assistant/settings/retention', (string) $form->attr('action'));
        self::assertCount(1, $form->filter('input[name="_token"]'));
        self::assertSame('7', $form->filter('input[name="days"]')->attr('value'), 'the default retention is shown when nothing is set');

        $this->loginAs($this->moduleAdmin([AccessManager::VIEW, AccessManager::CREATE]));
        $page = $this->get('/admin/catalog-assistant');

        self::assertCount(0, $page->filter('[data-testid="catalog-assistant-retention-form"]'));
        self::assertStringContainsString('7', $page->filter('[data-testid="catalog-assistant-retention-value"]')->text());
    }

    public function testTheRetentionNeedsTheUpdateAccessAndAValidTokenAndWritesNothingWithoutThem(): void
    {
        CatalogAssistant::setConfigValue('deposit_retention_days', '12');
        $url = '/admin/catalog-assistant/settings/retention';

        foreach ([
            'view only' => $this->moduleAdmin([AccessManager::VIEW]),
            'view and create' => $this->moduleAdmin([AccessManager::VIEW, AccessManager::CREATE]),
        ] as $case => $admin) {
            $this->loginAs($admin);

            $this->post($url, ['days' => '30']);
            self::assertResponseStatusCodeSame(403, $case);
            self::assertSame('12', CatalogAssistant::getConfigValue('deposit_retention_days'), $case);
        }

        $this->loginAs($this->moduleAdmin([AccessManager::VIEW, AccessManager::UPDATE]));

        $this->post($url, ['days' => '30', '_token' => 'forged']);
        self::assertResponseRedirects('/admin/catalog-assistant');
        self::assertSame('12', CatalogAssistant::getConfigValue('deposit_retention_days'), 'a forged token');

        $this->post($url, ['days' => '30'], false);
        self::assertSame('12', CatalogAssistant::getConfigValue('deposit_retention_days'), 'no token');
    }

    public function testTheRetentionRefusesWhatIsNotAWholeNumberOfDaysFromZeroTo3650(): void
    {
        CatalogAssistant::setConfigValue('deposit_retention_days', '12');
        $this->loginAs($this->moduleAdmin([AccessManager::VIEW, AccessManager::UPDATE]));

        foreach (['3651', '-1', 'abc', '', '1.5', '10000', '1e2', '0x10'] as $value) {
            $this->post('/admin/catalog-assistant/settings/retention', ['days' => $value]);
            self::assertResponseRedirects('/admin/catalog-assistant', null, $value);
            self::assertSame(['error: Give a whole number of days between 0 and 3650'], $this->flashes(), $value);
            self::assertSame('12', CatalogAssistant::getConfigValue('deposit_retention_days'), $value);
        }
    }

    public function testAValidRetentionIsWrittenAndReadBackAndZeroKeepsTheFilesAlways(): void
    {
        $this->loginAs($this->moduleAdmin([AccessManager::VIEW, AccessManager::UPDATE]));

        foreach (['30' => 30, '3650' => 3650, '0' => 0, ' 45 ' => 45] as $value => $days) {
            $this->post('/admin/catalog-assistant/settings/retention', ['days' => (string) $value]);
            self::assertResponseRedirects('/admin/catalog-assistant');
            self::assertSame(['success: The deposited files are kept '.$days.' days (0 keeps them until somebody removes them)'], $this->flashes());
            self::assertSame((string) $days, CatalogAssistant::getConfigValue('deposit_retention_days'));
            self::assertSame($days, (new DepositRetention())->days(), 'the purge reads what the screen wrote, 0 included');
        }

        $page = $this->get('/admin/catalog-assistant');
        self::assertSame('45', $page->filter('input[name="days"]')->attr('value'));

        $this->post('/admin/catalog-assistant/settings/retention', ['days' => '0']);
        $page = $this->get('/admin/catalog-assistant');
        self::assertSame('0', $page->filter('input[name="days"]')->attr('value'), 'zero is shown as zero, not as the default');
    }

    public function testThePageShowsWhatWasSpentThisMonthInFrontOfTheCeiling(): void
    {
        SpendingGateway::spend('0.42');
        $this->loginAs($this->moduleAdmin([AccessManager::VIEW, AccessManager::UPDATE]));
        $page = $this->get('/admin/catalog-assistant');

        $form = $page->filter('form[data-testid="catalog-assistant-ceiling-form"]');
        self::assertStringEndsWith('/admin/catalog-assistant/settings/ceiling', (string) $form->attr('action'));
        self::assertCount(1, $form->filter('input[name="_token"]'));
        self::assertSame('2', $form->filter('input[name="amount"]')->attr('value'));
        self::assertSame('Spent on AI this month: $0.42 of $2.00', trim($page->filter('[data-testid="catalog-assistant-ceiling-spent"]')->text()));

        $this->loginAs($this->moduleAdmin([AccessManager::VIEW]));
        $page = $this->get('/admin/catalog-assistant');

        self::assertCount(0, $page->filter('[data-testid="catalog-assistant-ceiling-form"]'));
        self::assertStringContainsString('$0.42 of $2.00', $page->filter('[data-testid="catalog-assistant-ceiling-spent"]')->text());
    }

    public function testTheCeilingNeedsTheUpdateAccessAndAValidToken(): void
    {
        CatalogAssistant::setConfigValue('ai_monthly_ceiling', '4');
        $url = '/admin/catalog-assistant/settings/ceiling';

        $this->loginAs($this->moduleAdmin([AccessManager::VIEW, AccessManager::CREATE]));
        $this->post($url, ['amount' => '30']);
        self::assertResponseStatusCodeSame(403);

        $this->loginAs($this->moduleAdmin([AccessManager::VIEW, AccessManager::UPDATE]));
        $this->post($url, ['amount' => '30', '_token' => 'forged']);
        self::assertResponseRedirects('/admin/catalog-assistant');
        $this->post($url, ['amount' => '30'], false);

        self::assertSame('4', CatalogAssistant::getConfigValue('ai_monthly_ceiling'));
    }

    public function testTheSavedCeilingIsAnnouncedAsAnAmountOfMoney(): void
    {
        $this->loginAs($this->moduleAdmin([AccessManager::VIEW, AccessManager::UPDATE]));
        $this->post('/admin/catalog-assistant/settings/ceiling', ['amount' => '3,5']);

        self::assertSame(['success: The assistant spends at most $3.50 on AI each month'], $this->flashes());
    }

    public function testTheCeilingTakesDecimalsEmptyAndZeroAndRefusesTheRest(): void
    {
        $this->loginAs($this->moduleAdmin([AccessManager::VIEW, AccessManager::UPDATE]));
        $url = '/admin/catalog-assistant/settings/ceiling';

        foreach (['2,50' => '2.5', '3.25' => '3.25', '' => '0', '0' => '0'] as $typed => $stored) {
            $this->post($url, ['amount' => (string) $typed]);
            self::assertResponseRedirects('/admin/catalog-assistant');
            self::assertStringStartsWith('success: ', $this->flashes()[0]);
            self::assertSame($stored, (new MonthlyCeiling())->amount(), (string) $typed);
        }

        $page = $this->get('/admin/catalog-assistant');
        self::assertSame('0', $page->filter('input[name="amount"]')->attr('value'));
        self::assertStringContainsString('(no ceiling)', $page->filter('[data-testid="catalog-assistant-ceiling-spent"]')->text());

        CatalogAssistant::setConfigValue('ai_monthly_ceiling', '4');

        foreach (['-1', 'abc'] as $typed) {
            $this->post($url, ['amount' => $typed]);
            self::assertSame(['error: Give an amount of zero or more, for example 2 or 2.50'], $this->flashes(), $typed);
            self::assertSame('4', CatalogAssistant::getConfigValue('ai_monthly_ceiling'), $typed);
        }
    }

    private function moduleAdmin(array $accesses, bool $withTools = false): Admin
    {
        $profile = $this->factory->profile();

        if ($withTools) {
            $this->factory->profileResource($profile, 'admin.tools', [AccessManager::VIEW]);
        }

        $module = ModuleQuery::create()->findOneByCode(CatalogAssistant::getModuleCode());
        \assert($module instanceof Module);
        $manager = new AccessManager(0);
        $manager->build($accesses);

        (new ProfileModule())->setProfileId($profile->getId())->setModuleId($module->getId())->setAccess($manager->getAccessValue())->save($this->getPropelConnection());

        return $this->factory->admin(['profile' => $profile]);
    }
}
