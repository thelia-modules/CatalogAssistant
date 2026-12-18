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

use CatalogAssistant\Admin\SubmissionLedger;
use CatalogAssistant\Admin\UploadLimitSource;
use CatalogAssistant\Model\DepositQuery;
use CatalogAssistant\Model\Map\DepositTableMap;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Core\Security\AccessManager;
use Thelia\Model\LangQuery;

/**
 * The drop zone sends the files in packets with an Accept header for JSON: the answers it reads, the refusals it shows,
 * and the form without script that keeps working.
 */
final class DepositDropZoneTest extends DepositScreenTestCase
{
    private const DEPOSIT = '/admin/catalog-assistant/deposit';

    /**
     * @return list<string>
     */
    private function flashTexts(): array
    {
        return $this->client->getCrawler()->filter('[data-testid^="bo-flash-"]')->each(static fn (Crawler $node): string => substr((string) $node->attr('data-testid'), \strlen('bo-flash-')).': '.trim($node->text()));
    }

    /**
     * @param array<string, mixed>                                      $parameters
     * @param list<\Symfony\Component\HttpFoundation\File\UploadedFile> $files
     *
     * @return array<string, mixed>
     */
    private function sendJson(string $uri, array $parameters, array $files = [], ?int $status = null): array
    {
        $requestStack = $this->getService(RequestStack::class);

        while (($request = $requestStack->getCurrentRequest()) instanceof Request && !$request->hasSession()) {
            $requestStack->pop();
        }

        $this->client->request('POST', $uri, $parameters, [] === $files ? [] : ['files' => $files], ['HTTP_ACCEPT' => 'application/json']);

        if (null !== $status) {
            self::assertResponseStatusCodeSame($status);
        }

        self::assertStringContainsString('application/json', (string) $this->client->getResponse()->headers->get('Content-Type'));

        return json_decode((string) $this->client->getResponse()->getContent(), true, 8, \JSON_THROW_ON_ERROR);
    }

    private function filesOf(int $depositId): int
    {
        DepositTableMap::clearInstancePool();

        return \count(json_decode((string) DepositQuery::create()->findPk($depositId)->getFiles(), true, 8, \JSON_THROW_ON_ERROR));
    }

    public function testTheFirstDepositOfANewSupplierSaysTheFilesAreDepositedOnce(): void
    {
        $this->loginAs($this->factory->admin());
        $this->depositFiles(['a.csv' => "Ref;Name\nA1;x\n"], 'new', 'Brand new supplier');
        $this->client->followRedirect();

        self::assertSame(['success: The files are deposited'], $this->flashTexts());
    }

    public function testAFormSentTwiceBeforeTheFirstAnswerIsReadSaysItOnce(): void
    {
        $this->loginAs($this->factory->admin());

        // A double click: both writes are made, both redirects are followed by the browser once the first one is
        $this->depositFiles(['a.csv' => "Ref;Name\nA1;x\n"], 'new', 'Slow supplier');
        $this->depositFiles(['a.csv' => "Ref;Name\nA1;x\n"], 'new', 'Slow supplier');
        $this->client->followRedirect();

        self::assertSame(['success: The files are deposited'], $this->flashTexts());
    }

    public function testTwoDifferentMessagesAreBothKept(): void
    {
        $this->loginAs($this->factory->admin());
        $id = $this->depositFiles(['a.csv' => "Ref;Name\nA1;x\n"], 'new', 'Supplier');
        $this->post(self::DEPOSIT.'/'.$id.'/files', ['_token' => $this->token()], ['files' => [$this->upload('virus.exe', 'MZ')]]);
        $this->post(self::DEPOSIT.'/'.$id.'/files', ['_token' => $this->token()]);
        $this->client->followRedirect();

        self::assertCount(3, $this->flashTexts());
    }

    public function testTheFirstPacketMakesTheDepositAndTheNextOnesJoinIt(): void
    {
        $this->loginAs($this->factory->admin());
        $token = $this->token();

        $first = $this->sendJson(self::DEPOSIT, ['_token' => $token, 'supplier' => 'new', 'model_name' => 'Packets supplier'], [$this->upload('a.csv', "Ref;Name\nA1;x\n"), $this->upload('b.csv', "Ref;Name\nB1;y\n")], 200);

        self::assertTrue($first['ok']);
        self::assertSame(['ok', 'deposit', 'files', 'added', 'ignored', 'addUrl', 'showUrl'], array_keys($first));
        self::assertSame(2, $first['files']);
        self::assertSame(2, $first['added']);
        self::assertSame(0, $first['ignored']);
        self::assertSame(self::DEPOSIT.'/'.$first['deposit'].'/files', $first['addUrl']);
        self::assertSame(self::DEPOSIT.'/'.$first['deposit'], $first['showUrl']);
        self::assertSame(2, $this->filesOf($first['deposit']));

        $second = $this->sendJson($first['addUrl'], ['_token' => $token], [$this->upload('c.csv', "Ref;Name\nC1;z\n"), $this->upload('a-again.csv', "Ref;Name\nA1;x\n")], 200);

        self::assertTrue($second['ok']);
        self::assertSame($first['deposit'], $second['deposit']);
        self::assertSame(3, $second['files']);
        self::assertSame(1, $second['added']);
        self::assertSame(1, $second['ignored']);
        self::assertSame(3, $this->filesOf($first['deposit']));
        self::assertSame(1, DepositQuery::create()->count());
    }

    public function testRefusalsAreSaidInTheAnswerWithTheSentenceOfTheServer(): void
    {
        $this->loginAs($this->factory->admin());
        $token = $this->token();

        $refused = $this->sendJson(self::DEPOSIT, ['_token' => $token, 'supplier' => 'new', 'model_name' => 'Refused supplier'], [$this->upload('virus.exe', 'MZ')], 422);
        self::assertSame(['ok' => false, 'message' => 'The file "virus.exe" must be a .csv, .tsv, .txt or .xlsx file'], $refused);

        $noSupplier = $this->sendJson(self::DEPOSIT, ['_token' => $token], [$this->upload('a.csv', "Ref;Name\nA1;x\n")], 422);
        self::assertSame(['ok' => false, 'message' => 'Choose a known supplier or give the name of a new one'], $noSupplier);
        self::assertSame(0, DepositQuery::create()->count(), 'a refused packet makes no deposit');

        $id = $this->depositFiles(['a.csv' => "Ref;Name\nA1;x\n"]);
        $addRefused = $this->sendJson(self::DEPOSIT.'/'.$id.'/files', ['_token' => $token], [$this->upload('ok.csv', "Ref;Name\nO1;o\n"), $this->upload('virus.exe', 'MZ')], 422);
        self::assertFalse($addRefused['ok']);
        self::assertSame(1, $this->filesOf($id), 'one file refused refuses the packet');

        $empty = $this->sendJson(self::DEPOSIT.'/'.$id.'/files', ['_token' => $token], [], 422);
        self::assertSame('Choose between 1 and 100 files', $empty['message']);
    }

    public function testAForgedTokenIsRefusedInJsonAndKeepsNothing(): void
    {
        $this->loginAs($this->factory->admin());
        $this->token();
        $id = $this->depositFiles(['a.csv' => "Ref;Name\nA1;x\n"]);

        $create = $this->sendJson(self::DEPOSIT, ['_token' => 'forged', 'supplier' => 'new', 'model_name' => 'Forged'], [$this->upload('b.csv', "Ref;Name\nB1;y\n")], 403);
        self::assertSame(['ok' => false, 'message' => 'The security token is not valid: reload the page and try again'], $create);
        self::assertSame(1, DepositQuery::create()->count());

        $add = $this->sendJson(self::DEPOSIT.'/'.$id.'/files', ['_token' => 'forged'], [$this->upload('c.csv', "Ref;Name\nC1;z\n")], 403);
        self::assertFalse($add['ok']);
        self::assertSame(1, $this->filesOf($id));

        $missing = $this->sendJson(self::DEPOSIT.'/'.$id.'/files', [], [$this->upload('c.csv', "Ref;Name\nC1;z\n")], 403);
        self::assertFalse($missing['ok']);
        self::assertSame(1, $this->filesOf($id));
    }

    public function testABodyAboveThePostLimitIsSaidSoInJson(): void
    {
        $this->loginAs($this->factory->admin());
        $this->token();
        $id = $this->depositFiles(['a.csv' => "Ref;Name\nA1;x\n"]);

        foreach ([self::DEPOSIT, self::DEPOSIT.'/'.$id.'/files'] as $uri) {
            $this->client->request('POST', $uri, [], [], ['CONTENT_LENGTH' => 50 * 1024 ** 3, 'HTTP_ACCEPT' => 'application/json']);
            self::assertResponseStatusCodeSame(413, $uri);
            $answer = json_decode((string) $this->client->getResponse()->getContent(), true, 8, \JSON_THROW_ON_ERROR);

            self::assertFalse($answer['ok']);
            self::assertMatchesRegularExpression('/larger than the server accepts \(\d+(\.\d+)? [KMG]?B\)/', $answer['message']);
        }
    }

    public function testWhoCannotCreateGetsNoJsonAnswerAndNoWrite(): void
    {
        $this->loginAs($this->moduleAdmin([AccessManager::VIEW]));
        $token = $this->token();

        $this->client->request('POST', self::DEPOSIT, ['_token' => $token, 'supplier' => 'new', 'model_name' => 'Nobody'], ['files' => [$this->upload('a.csv', "Ref;Name\nA1;x\n")]], ['HTTP_ACCEPT' => 'application/json']);

        self::assertResponseStatusCodeSame(403);
        self::assertSame(0, DepositQuery::create()->count());
    }

    public function testTheLastPacketSaysTheWholeSendOnTheNextPage(): void
    {
        $this->loginAs($this->factory->admin());
        $token = $this->token();

        $first = $this->sendJson(self::DEPOSIT, ['_token' => $token, 'supplier' => 'new', 'model_name' => 'Last packet'], [$this->upload('a.csv', "Ref;Name\nA1;x\n")], 200);
        $this->client->request('GET', self::DEPOSIT.'/'.$first['deposit']);
        self::assertSame([], $this->flashTexts(), 'a packet that is not the last says nothing');

        $this->sendJson($first['addUrl'], ['_token' => $token], [$this->upload('mid.csv', "Ref;Name\nM1;m\n")], 200);
        $this->client->request('GET', self::DEPOSIT.'/'.$first['deposit']);
        self::assertSame([], $this->flashTexts(), 'an add that is not the last packet says nothing');

        $this->sendJson($first['addUrl'], ['_token' => $token, 'last' => '1', 'created' => '1', 'added' => '1', 'ignored' => '0'], [$this->upload('b.csv', "Ref;Name\nB1;y\n")], 200);
        $this->client->request('GET', self::DEPOSIT.'/'.$first['deposit']);
        self::assertSame(['success: The files are deposited'], $this->flashTexts());

        $this->sendJson($first['addUrl'], ['_token' => $token, 'last' => '1', 'added' => '3', 'ignored' => '2'], [$this->upload('c.csv', "Ref;Name\nC1;z\n")], 200);
        $this->client->request('GET', self::DEPOSIT.'/'.$first['deposit']);
        self::assertSame(['success: 4 file(s) added, 2 identical file(s) already in the deposit left out'], $this->flashTexts());
    }

    public function testTheFormWithoutScriptStillRedirectsWithAMessage(): void
    {
        $this->loginAs($this->factory->admin());
        $id = $this->depositFiles(['a.csv' => "Ref;Name\nA1;x\n"]);
        $this->client->followRedirect();

        $this->post(self::DEPOSIT.'/'.$id.'/files', ['_token' => $this->token()], ['files' => [$this->upload('b.csv', "Ref;Name\nB1;y\n")]]);
        self::assertResponseRedirects(self::DEPOSIT.'/'.$id);
        self::assertStringNotContainsString('application/json', (string) $this->client->getResponse()->headers->get('Content-Type'));
        $this->client->followRedirect();
        self::assertSame(['success: 1 file(s) added, 0 identical file(s) already in the deposit left out'], $this->flashTexts());

        $this->post(self::DEPOSIT.'/'.$id.'/files', ['_token' => 'forged'], ['files' => [$this->upload('c.csv', "Ref;Name\nC1;z\n")]]);
        self::assertResponseRedirects(self::DEPOSIT.'/'.$id);
    }

    public function testTheZoneCarriesTheLimitsOfTheServerAndKeepsTheFormWithoutScript(): void
    {
        $this->loginAs($this->factory->admin());
        $page = $this->get(self::DEPOSIT);
        $form = $page->filter('form[data-testid="catalog-assistant-deposit-form"]');

        self::assertSame('catalog-assistant-drop-zone', $form->attr('data-controller'));
        $limits = json_decode((string) $form->attr('data-catalog-assistant-drop-zone-limits-value'), true, 8, \JSON_THROW_ON_ERROR);
        self::assertSame(100, $limits['maxFiles']);
        self::assertSame((int) \ini_get('max_file_uploads') ?: 20, $limits['maxFilesPerSend']);
        self::assertSame(2048 * 1024 ** 2, $limits['maxDepositBytes']);
        self::assertLessThanOrEqual(128 * 1024 ** 2, $limits['maxFileBytes']);
        self::assertLessThanOrEqual($limits['maxBytesPerSend'], $limits['maxFileBytes']);
        self::assertLessThan(ini_parse_quantity((string) \ini_get('post_max_size')), $limits['maxBytesPerSend'], 'a send keeps room for its envelope below post_max_size');
        self::assertSame('0', $form->attr('data-catalog-assistant-drop-zone-existing-count-value'));
        self::assertCount(1, $form->filter('input[type="file"][multiple][required][name="files[]"][data-testid="catalog-assistant-deposit-files"]'));
        self::assertCount(1, $form->filter('button[type="submit"][data-testid="catalog-assistant-deposit-submit"]'));
        self::assertCount(1, $form->filter('button[hidden][data-testid="catalog-assistant-deposit-drop-zone"]'), 'the zone is shown by the script only');
        self::assertCount(1, $page->filter('script[type="module"]:contains("catalog-assistant-drop-zone")'));
        $messages = json_decode((string) $form->attr('data-catalog-assistant-drop-zone-messages-value'), true, 8, \JSON_THROW_ON_ERROR);
        self::assertSame('Already in the selection (same name and same size)', $messages['reasonDuplicate']);

        $id = $this->depositFiles(['a.csv' => "Ref;Name\nA1;x\n", 'b.csv' => "Ref;Name\nB1;yy\n"]);
        $show = $this->get(self::DEPOSIT.'/'.$id)->filter('form[data-testid="catalog-assistant-deposit-add-form"]');

        self::assertSame('2', $show->attr('data-catalog-assistant-drop-zone-existing-count-value'));
        self::assertSame((string) (\strlen("Ref;Name\nA1;x\n") + \strlen("Ref;Name\nB1;yy\n")), $show->attr('data-catalog-assistant-drop-zone-existing-bytes-value'));
        self::assertSame(self::DEPOSIT.'/'.$id, $show->attr('data-catalog-assistant-drop-zone-show-url-value'));
        self::assertCount(1, $show->filter('input[type="file"][required][data-testid="catalog-assistant-deposit-add-input"]'));
    }

    /**
     * The language of the admin is read from the session before the test can set the admin: set it once the session is up.
     */
    private function useInterfaceLanguage(string $locale): void
    {
        $this->getService('event_dispatcher')->addListener(KernelEvents::REQUEST, static function (RequestEvent $event) use ($locale): void {
            $session = $event->getRequest()->hasSession(true) ? $event->getRequest()->getSession() : null;
            $lang = LangQuery::create()->findOneByLocale($locale);

            if ($session instanceof Session && null !== $lang) {
                $session->setAdminLang($lang);
            }
        }, 199);
    }

    private function simulateServerLimits(FixedUploadLimits $limits): void
    {
        static::getContainer()->set(UploadLimitSource::class, $limits);
    }

    public function testThePagesAnnounceWhatTheServerTakesInFrenchWithFrenchUnits(): void
    {
        $limits = new FixedUploadLimits();
        $this->simulateServerLimits($limits);
        $this->useInterfaceLanguage('fr_FR');
        $this->loginAs($this->factory->admin(['locale' => 'fr_FR']));

        $page = $this->get(self::DEPOSIT);
        $form = $page->filter('form[data-testid="catalog-assistant-deposit-form"]');
        $sentences = $form->text();
        $zoneLimits = json_decode((string) $form->attr('data-catalog-assistant-drop-zone-limits-value'), true, 8, \JSON_THROW_ON_ERROR);
        $messages = json_decode((string) $form->attr('data-catalog-assistant-drop-zone-messages-value'), true, 8, \JSON_THROW_ON_ERROR);

        self::assertSame(100 * 1024 ** 2 - 256 * 1024, $zoneLimits['maxFileBytes'], 'the zone announces the ceiling of the server, not the one of the module');
        self::assertSame(['o', 'Ko', 'Mo', 'Go'], $messages['units']);
        self::assertStringContainsString('de 99,75 Mo au plus chacun', $sentences);
        self::assertStringNotContainsString('128', $sentences);
        self::assertStringContainsString('20 fichiers et 99,75 Mo par envoi', $page->filter('[data-testid="catalog-assistant-deposit-send-help"]')->text());

        // A server that takes more than the module keeps the ceiling of the module
        $limits->postMaxSize = $limits->uploadMaxFilesize = 4 * 1024 ** 3;
        $roomy = $this->get(self::DEPOSIT)->filter('form[data-testid="catalog-assistant-deposit-form"]');
        self::assertStringContainsString('de 128 Mo au plus chacun', $roomy->text());

        // A server that takes less per file than per send announces the smaller one
        $limits->postMaxSize = 100 * 1024 ** 2;
        $limits->uploadMaxFilesize = 8 * 1024 ** 2;
        self::assertStringContainsString('de 8 Mo au plus chacun', $this->get(self::DEPOSIT)->filter('form[data-testid="catalog-assistant-deposit-form"]')->text());
    }

    public function testTheSameLimitsAreAnnouncedInEnglishAndTheDepositPageToo(): void
    {
        $this->simulateServerLimits(new FixedUploadLimits());
        $this->loginAs($this->factory->admin());
        $id = $this->depositFiles(['a.csv' => "Ref;Name\nA1;x\n"]);

        $show = $this->get(self::DEPOSIT.'/'.$id);
        $add = $show->filter('form[data-testid="catalog-assistant-deposit-add-form"]');
        $messages = json_decode((string) $add->attr('data-catalog-assistant-drop-zone-messages-value'), true, 8, \JSON_THROW_ON_ERROR);

        self::assertSame(['B', 'KB', 'MB', 'GB'], $messages['units']);
        self::assertStringContainsString('99.75 MB each', $add->text());
        self::assertStringContainsString('20 files and 99.75 MB in one send', $show->filter('[data-testid="catalog-assistant-deposit-add-help"]')->text());
    }

    public function testTheListOfTheDepositedFilesWritesTheSizesInTheLanguageOfTheInterface(): void
    {
        $this->useInterfaceLanguage('fr_FR');
        $this->loginAs($this->factory->admin(['locale' => 'fr_FR']));
        $id = $this->depositFiles(['a.csv' => "Ref;Name\nA1;x\n", 'big.csv' => "Ref;Name\n".str_repeat("A1;xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx\n", 1200)]);
        $sizes = $this->get(self::DEPOSIT.'/'.$id)->filter('[data-testid="catalog-assistant-deposit-file"]')->each(static fn (Crawler $row): string => trim((string) preg_replace('/\s+/u', ' ', $row->text())));

        self::assertStringContainsString('14 o', $sizes[0]);
        self::assertMatchesRegularExpression('/\d+,\d Ko/', $sizes[1]);
        self::assertStringNotContainsString(' KB', implode(' ', $sizes));
        self::assertStringNotContainsString(' B', implode(' ', $sizes));
    }

    public function testAFirstPacketSentAgainBecauseItsAnswerWasLostLeadsToTheDepositItMade(): void
    {
        $this->loginAs($this->factory->admin());
        $submission = (string) $this->get(self::DEPOSIT)->filter('input[name="submission"]')->attr('value');
        $parameters = ['_token' => $this->token(), 'supplier' => 'new', 'model_name' => 'Lost answer', 'submission' => $submission];
        $before = DepositQuery::create()->count();

        $first = $this->sendJson(self::DEPOSIT, $parameters, [$this->upload('a.csv', "Ref;Name\nA1;x\n")], 200);
        $again = $this->sendJson(self::DEPOSIT, $parameters, [$this->upload('a.csv', "Ref;Name\nA1;x\n")], 200);

        self::assertTrue($again['ok']);
        self::assertSame($first['deposit'], $again['deposit'], 'the same deposit, not a second one');
        self::assertSame($first['addUrl'], $again['addUrl']);
        DepositTableMap::clearInstancePool();
        self::assertSame($before + 1, DepositQuery::create()->count());
        self::assertSame(1, $this->filesOf($first['deposit']));
    }

    public function testAFirstPacketSentAgainWithAnotherFileIsRefusedInsteadOfLosingTheFile(): void
    {
        $this->loginAs($this->factory->admin());
        $submission = (string) $this->get(self::DEPOSIT)->filter('input[name="submission"]')->attr('value');
        $parameters = ['_token' => $this->token(), 'supplier' => 'new', 'model_name' => 'Lost answer', 'submission' => $submission];
        $before = DepositQuery::create()->count();

        $first = $this->sendJson(self::DEPOSIT, $parameters, [$this->upload('a.csv', "Ref;Name\nA1;x\n")], 200);
        $again = $this->sendJson(self::DEPOSIT, $parameters, [$this->upload('a.csv', "Ref;Name\nA1;x\n"), $this->upload('b.csv', "Ref;Name\nB1;y\n")], 409);

        self::assertFalse($again['ok']);
        self::assertStringContainsString('add these files from the page of that deposit', $again['message']);
        DepositTableMap::clearInstancePool();
        self::assertSame($before + 1, DepositQuery::create()->count());
        self::assertSame(1, $this->filesOf($first['deposit']), 'the deposit is not said to hold the file it never stored');
    }

    public function testASendOfTheDropZoneWhoseNumberIsHeldByASendNotFinishedStoresNothing(): void
    {
        $this->loginAs($this->factory->admin());
        $submission = bin2hex(random_bytes(16));
        $before = DepositQuery::create()->count();
        $parameters = ['_token' => $this->token(), 'supplier' => 'new', 'model_name' => 'Held', 'submission' => $submission];

        $this->getService('event_dispatcher')->addListener(KernelEvents::REQUEST, static function (RequestEvent $event) use ($submission): void {
            if ($event->getRequest()->hasSession(true)) {
                (new SubmissionLedger())->reserve($event->getRequest(), $submission);
            }
        }, 199);

        $answer = $this->sendJson(self::DEPOSIT, $parameters, [$this->upload('a.csv', "Ref;Name\nA1;x\n")], 409);

        self::assertFalse($answer['ok']);
        DepositTableMap::clearInstancePool();
        self::assertSame($before, DepositQuery::create()->count(), 'two packets sent together make one deposit at most');
    }

    public function testTheFormOfCreationSentTwiceMakesOneDepositAndTheSecondSendLeadsToIt(): void
    {
        $this->loginAs($this->factory->admin());
        $page = $this->get(self::DEPOSIT);
        $submission = (string) $page->filter('form[data-testid="catalog-assistant-deposit-form"] input[name="submission"]')->attr('value');
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $submission);
        self::assertNotSame($submission, (string) $this->get(self::DEPOSIT)->filter('input[name="submission"]')->attr('value'), 'a new number at each display');

        $before = DepositQuery::create()->count();
        $parameters = ['_token' => $this->token(), 'supplier' => 'new', 'model_name' => 'Double click', 'submission' => $submission];

        $this->post(self::DEPOSIT, $parameters, ['files' => [$this->upload('a.csv', "Ref;Name\nA1;x\n")]]);
        self::assertResponseRedirects();
        $first = (string) $this->client->getResponse()->headers->get('Location');

        $this->post(self::DEPOSIT, $parameters, ['files' => [$this->upload('a.csv', "Ref;Name\nA1;x\n")]]);
        self::assertResponseRedirects($first);
        DepositTableMap::clearInstancePool();
        self::assertSame($before + 1, DepositQuery::create()->count(), 'one deposit for two identical sends');

        $this->client->followRedirect();
        self::assertSame(['success: The files are deposited'], $this->flashTexts(), 'said once');

        // Another form, another number: another deposit
        $parameters['submission'] = bin2hex(random_bytes(16));
        $this->post(self::DEPOSIT, $parameters, ['files' => [$this->upload('b.csv', "Ref;Name\nB1;y\n")]]);
        self::assertResponseRedirects();
        self::assertNotSame($first, (string) $this->client->getResponse()->headers->get('Location'));
        DepositTableMap::clearInstancePool();
        self::assertSame($before + 2, DepositQuery::create()->count());
    }

    public function testASendThatFailedKeepsItsNumberForTheNextTry(): void
    {
        $this->loginAs($this->factory->admin());
        $submission = bin2hex(random_bytes(16));
        $before = DepositQuery::create()->count();

        $this->post(self::DEPOSIT, ['_token' => $this->token(), 'supplier' => 'new', 'model_name' => 'Retry', 'submission' => $submission], ['files' => [$this->upload('a.pdf', 'not a catalog')]]);
        self::assertResponseRedirects(self::DEPOSIT);
        self::assertSame($before, DepositQuery::create()->count());

        $this->post(self::DEPOSIT, ['_token' => $this->token(), 'supplier' => 'new', 'model_name' => 'Retry', 'submission' => $submission], ['files' => [$this->upload('a.csv', "Ref;Name\nA1;x\n")]]);
        self::assertResponseRedirects();
        self::assertMatchesRegularExpression('#/deposit/\d+$#', (string) $this->client->getResponse()->headers->get('Location'));
        DepositTableMap::clearInstancePool();
        self::assertSame($before + 1, DepositQuery::create()->count());
    }

    public function testASendWhoseNumberIsHeldByASendNotFinishedStoresNothingWhateverTheSessionHandler(): void
    {
        $this->loginAs($this->factory->admin());
        $submission = bin2hex(random_bytes(16));
        $before = DepositQuery::create()->count();
        $parameters = ['_token' => $this->token(), 'supplier' => 'new', 'model_name' => 'Held', 'submission' => $submission];

        $this->getService('event_dispatcher')->addListener(KernelEvents::REQUEST, static function (RequestEvent $event) use ($submission): void {
            if ($event->getRequest()->hasSession(true)) {
                (new SubmissionLedger())->reserve($event->getRequest(), $submission);
            }
        }, 199);

        $this->post(self::DEPOSIT, $parameters, ['files' => [$this->upload('a.csv', "Ref;Name\nA1;x\n")]]);

        self::assertResponseRedirects(self::DEPOSIT);
        $this->client->followRedirect();
        self::assertSame(['error: These files are already being deposited: wait a moment, or reload the page to send them again'], $this->flashTexts());
        DepositTableMap::clearInstancePool();
        self::assertSame($before, DepositQuery::create()->count(), 'the first send is still making its deposit: this one makes none');
    }

    public function testTheNumberOfASendThatFailedIsFreeAgainAndTheOneOfASendThatSucceededLeadsToItsDeposit(): void
    {
        $this->loginAs($this->factory->admin());
        $submission = bin2hex(random_bytes(16));
        $parameters = ['_token' => $this->token(), 'supplier' => 'new', 'model_name' => 'Held', 'submission' => $submission];

        $this->post(self::DEPOSIT, $parameters, ['files' => [$this->upload('a.pdf', 'not a catalog')]]);
        $this->post(self::DEPOSIT, $parameters, ['files' => [$this->upload('a.csv', "Ref;Name\nA1;x\n")]]);
        $deposit = (string) $this->client->getResponse()->headers->get('Location');
        self::assertMatchesRegularExpression('#/deposit/\d+$#', $deposit, 'a refused send did not keep the number held');

        $this->post(self::DEPOSIT, $parameters, ['files' => [$this->upload('a.csv', "Ref;Name\nA1;x\n")]]);
        self::assertResponseRedirects($deposit);
    }

    public function testAKnownNumberDoesNotOpenTheDepositToASendWithoutAValidToken(): void
    {
        $this->loginAs($this->factory->admin());
        $submission = bin2hex(random_bytes(16));
        $parameters = ['_token' => $this->token(), 'supplier' => 'new', 'model_name' => 'Guarded', 'submission' => $submission];

        $this->post(self::DEPOSIT, $parameters, ['files' => [$this->upload('a.csv', "Ref;Name\nA1;x\n")]]);
        $deposit = (string) $this->client->getResponse()->headers->get('Location');

        $this->post(self::DEPOSIT, ['_token' => 'forged'] + $parameters, ['files' => [$this->upload('a.csv', "Ref;Name\nA1;x\n")]]);
        self::assertResponseRedirects(self::DEPOSIT);
        self::assertNotSame($deposit, (string) $this->client->getResponse()->headers->get('Location'));
    }
}
