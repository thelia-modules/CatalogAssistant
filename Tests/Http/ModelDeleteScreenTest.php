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

use CatalogAssistant\Model\WritingRun;
use CatalogAssistant\Model\WritingRunQuery;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CatalogAssistant\Tests\Integration\Sheet\Review\ReviewFixtures;
use CatalogAssistant\Writing\WritingStatus;
use Thelia\Core\Security\AccessManager;
use Thelia\Model\AdminLogQuery;
use Thelia\Test\WebIntegrationTestCase;

final class ModelDeleteScreenTest extends WebIntegrationTestCase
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

    public function testAnAdminWithoutTheModuleAccessIsForbiddenAndTheModelStays(): void
    {
        $model = $this->supplierModel('Forbidden to nobody');
        $this->loginAs($this->factory->restrictedAdmin([]));

        $this->post($this->deleteUrl($model), [], false);

        self::assertResponseStatusCodeSame(403);
        self::assertTrue($this->stays($model));
    }

    public function testViewingAndCreatingAreNotEnoughToDeleteAModel(): void
    {
        $model = $this->supplierModel('Forbidden to creators');
        $this->loginAs($this->adminWith([AccessManager::VIEW, AccessManager::CREATE]));

        $this->post($this->deleteUrl($model), ['_token' => 'forged']);
        self::assertResponseStatusCodeSame(403);

        $this->post($this->deleteUrl($model));
        self::assertResponseStatusCodeSame(403, 'a valid token does not make up for the missing access');
        self::assertTrue($this->stays($model));
    }

    public function testAVisitorWhoIsNotLoggedInIsSentToTheLoginAndTheModelStays(): void
    {
        $model = $this->supplierModel('Visitor');

        $this->post($this->deleteUrl($model), ['_token' => 'x'], false);

        self::assertResponseRedirects();
        self::assertStringContainsString('/admin/login', (string) $this->client->getResponse()->headers->get('Location'));
        self::assertTrue($this->stays($model));
    }

    public function testWithoutAValidTokenInTheBodyNothingIsDeleted(): void
    {
        $model = $this->supplierModel('Token needed');
        $this->loginAs($this->adminWith([AccessManager::VIEW, AccessManager::UPDATE]));
        $token = $this->token();

        $this->post($this->deleteUrl($model), [], false);
        self::assertResponseRedirects();
        self::assertTrue($this->stays($model), 'no token');
        self::assertSame(['error: The security token is not valid: reload the page and try again'], $this->flashes());

        $this->post($this->deleteUrl($model), ['_token' => 'forged']);
        self::assertResponseRedirects();
        self::assertTrue($this->stays($model), 'a forged token');
        self::assertSame(['error: The security token is not valid: reload the page and try again'], $this->flashes());

        $this->client->request('POST', $this->deleteUrl($model).'?_token='.$token);
        self::assertResponseRedirects();
        self::assertTrue($this->stays($model), 'a token in the query is ignored');
    }

    public function testAnUnknownModelIsNotFound(): void
    {
        $this->loginAs($this->adminWith([AccessManager::VIEW, AccessManager::UPDATE]));

        $this->post('/admin/catalog-assistant/model/987654/delete');

        self::assertResponseStatusCodeSame(404);
    }

    public function testAModelWithARunningWritingIsRefusedAndTheReasonIsShown(): void
    {
        $model = $this->supplierModel('Busy supplier');
        $run = (new WritingRun())->setSupplierModelId($model)->setLocales('[]')->setStatus(WritingStatus::Queued->value);
        $run->save();
        WritingRunQuery::create()->filterById($run->getId())->update(['Status' => WritingStatus::Running->value, 'HeartbeatAt' => date('Y-m-d H:i:s')]);
        $this->loginAs($this->adminWith([AccessManager::VIEW, AccessManager::UPDATE]));

        $this->post($this->deleteUrl($model));

        self::assertResponseRedirects();
        self::assertTrue($this->stays($model));
        $flashes = $this->flashes();
        self::assertCount(1, $flashes);
        self::assertStringStartsWith('error: ', $flashes[0]);
        self::assertStringContainsString('cannot be deleted while a writing, an analysis or an import is running', $flashes[0]);
    }

    public function testAnIdleModelIsDeletedWithItsMessageAndAJournalLine(): void
    {
        $model = $this->supplierModel('Idle supplier');
        $this->sheet($model, 'DEL-1');
        $this->loginAs($this->adminWith([AccessManager::VIEW, AccessManager::UPDATE]));
        $logged = AdminLogQuery::create()->count();

        $this->post($this->deleteUrl($model));

        self::assertResponseRedirects('/admin/catalog-assistant');
        self::assertFalse($this->stays($model));
        $flashes = $this->flashes();
        self::assertSame(['success: The supplier model "Idle supplier" was deleted'], $flashes);
        self::assertSame($logged + 1, AdminLogQuery::create()->count());
    }

    private function deleteUrl(int $modelId): string
    {
        return \sprintf('/admin/catalog-assistant/model/%d/delete', $modelId);
    }

    private function stays(int $modelId): bool
    {
        return null !== (new SupplierModelRepository())->find($modelId);
    }
}
