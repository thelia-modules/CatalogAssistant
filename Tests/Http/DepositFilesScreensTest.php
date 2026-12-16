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

use CatalogAssistant\Deposit\DepositRepository;
use CatalogAssistant\Model\AnalysisRun;
use CatalogAssistant\Model\DepositQuery;
use CatalogAssistant\Model\Map\DepositTableMap;
use Symfony\Component\DomCrawler\Crawler;
use Thelia\Core\Security\AccessManager;

final class DepositFilesScreensTest extends DepositScreenTestCase
{
    private function filesOf(int $depositId): array
    {
        DepositTableMap::clearInstancePool();

        return array_map(static fn ($file): string => $file->name, (new DepositRepository())->find($depositId)->files);
    }

    private function rawFiles(int $depositId): string
    {
        DepositTableMap::clearInstancePool();

        return (string) DepositQuery::create()->findPk($depositId)->getFiles();
    }

    private function flashes(): string
    {
        $this->client->followRedirect();

        return implode(' | ', $this->client->getCrawler()->filter('[data-testid^="bo-flash-"]')->each(static fn (Crawler $node): string => substr((string) $node->attr('data-testid'), \strlen('bo-flash-')).': '.trim($node->text())));
    }

    private function twoFiles(): int
    {
        $id = $this->depositFiles(['a.csv' => "Ref;Name\nA1;x\n", 'b.csv' => "Ref;Name\nB1;y\n"]);
        $this->client->followRedirect();

        return $id;
    }

    public function testTheDepositPageListsTheFilesWithAnAddFormAndARemovalByFile(): void
    {
        $this->loginAs($this->factory->admin());
        $id = $this->twoFiles();
        $page = $this->get('/admin/catalog-assistant/deposit/'.$id);

        $router = static::getContainer()->get('router');
        self::assertSame('/admin/catalog-assistant/deposit/7/files', $router->generate('catalogassistant.deposit.files.add', ['id' => 7]));
        self::assertSame('/admin/catalog-assistant/deposit/7/files/3/delete', $router->generate('catalogassistant.deposit.files.remove', ['id' => 7, 'index' => 3]));
        self::assertSame('2', $page->filter('[data-testid="catalog-assistant-deposit-files-count"]')->attr('data-count'));
        self::assertCount(1, $page->filter('form[data-testid="catalog-assistant-deposit-add-form"][enctype="multipart/form-data"][action$="/deposit/'.$id.'/files"]'));
        self::assertCount(1, $page->filter('form[data-testid="catalog-assistant-deposit-add-form"] input[name="_token"]'));
        self::assertCount(1, $page->filter('input[type="file"][multiple][name="files[]"][data-testid="catalog-assistant-deposit-add-input"]'));
        self::assertSame((string) ((int) \ini_get('max_file_uploads') ?: 20), $page->filter('[data-testid="catalog-assistant-deposit-add-input"]')->attr('data-max-per-send'));
        self::assertStringContainsString('100 files', $page->filter('form[data-testid="catalog-assistant-deposit-add-form"]')->text());
        self::assertStringContainsString('2048 MB', $page->filter('form[data-testid="catalog-assistant-deposit-add-form"]')->text());
        self::assertStringContainsString('in one send', $page->filter('[data-testid="catalog-assistant-deposit-add-help"]')->text());
        self::assertCount(2, $page->filter('button[data-bs-toggle="modal"][data-testid^="catalog-assistant-deposit-file-remove-"]'));
        self::assertCount(2, $page->filter('form[data-testid$="-dialog-form"][action*="/deposit/'.$id.'/files/"][action$="/delete"]'));
        self::assertSame(2, $page->filter('form[data-testid$="-dialog-form"] input[name="sha256"]')->count());
        self::assertCount(0, $page->filter('[data-testid="catalog-assistant-deposit-files-fixed"]'));
    }

    public function testTheCeilingsOfADepositAreSaidOnceOnTheAddFormEvenWithoutScript(): void
    {
        $this->loginAs($this->factory->admin());
        $id = $this->twoFiles();
        $form = $this->get('/admin/catalog-assistant/deposit/'.$id)->filter('form[data-testid="catalog-assistant-deposit-add-form"]');

        self::assertSame(1, substr_count($form->text(), 'together at most'), 'with the legacy help shown (no script), the sentence is not said twice');
        self::assertStringNotContainsString('together at most', $form->filter('[data-testid="catalog-assistant-deposit-add-help"]')->text());
    }

    public function testASingleFileHasNoRemovalButton(): void
    {
        $this->loginAs($this->factory->admin());
        $id = $this->depositFiles(['a.csv' => "Ref;Name\nA1;x\n"]);
        $page = $this->get('/admin/catalog-assistant/deposit/'.$id);

        self::assertCount(0, $page->filter('button[data-bs-toggle="modal"][data-testid^="catalog-assistant-deposit-file-remove-"]'));
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-deposit-add-form"]'));
    }

    public function testWhoCannotCreateSeesTheFilesButNeitherTheFormNorTheRemoval(): void
    {
        $this->loginAs($this->factory->admin());
        $id = $this->twoFiles();

        $this->loginAs($this->moduleAdmin([AccessManager::VIEW]));
        $page = $this->get('/admin/catalog-assistant/deposit/'.$id);

        self::assertCount(2, $page->filter('[data-testid="catalog-assistant-deposit-file"]'));
        self::assertCount(0, $page->filter('[data-testid="catalog-assistant-deposit-add-form"]'));
        self::assertCount(0, $page->filter('button[data-bs-toggle="modal"][data-testid^="catalog-assistant-deposit-file-remove-"]'));
        self::assertCount(0, $page->filter('[data-testid="catalog-assistant-deposit-files-fixed"]'));
    }

    public function testOnceTheDepositIsAnalysedTheFilesAreFixedAndSaidSo(): void
    {
        $this->loginAs($this->factory->admin());
        $id = $this->twoFiles();
        (new AnalysisRun())->setDepositId($id)->setStatus('done')->setLocale('en_US')->setRetryLater(false)->save();

        $page = $this->get('/admin/catalog-assistant/deposit/'.$id);

        self::assertCount(2, $page->filter('[data-testid="catalog-assistant-deposit-file"]'));
        self::assertCount(0, $page->filter('[data-testid="catalog-assistant-deposit-add-form"]'));
        self::assertCount(0, $page->filter('button[data-bs-toggle="modal"][data-testid^="catalog-assistant-deposit-file-remove-"]'));
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-deposit-files-fixed"]'));
    }

    public function testFilesAreAddedThroughTheScreenAndAPacketSentTwiceAddsNothing(): void
    {
        $this->loginAs($this->factory->admin());
        $id = $this->twoFiles();
        $packet = fn (): array => [$this->upload('c.csv', "Ref;Name\nC1;z\n"), $this->upload('d.csv', "Ref;Name\nD1;w\n")];

        $this->post('/admin/catalog-assistant/deposit/'.$id.'/files', ['_token' => $this->token()], ['files' => $packet()]);
        self::assertResponseRedirects('/admin/catalog-assistant/deposit/'.$id);
        self::assertSame('success: 2 file(s) added, 0 identical file(s) already in the deposit left out', $this->flashes());
        self::assertSame(['a.csv', 'b.csv', 'c.csv', 'd.csv'], $this->filesOf($id));

        $this->post('/admin/catalog-assistant/deposit/'.$id.'/files', ['_token' => $this->token()], ['files' => $packet()]);
        self::assertSame('warning: 0 file(s) added, 2 identical file(s) already in the deposit left out', $this->flashes());
        self::assertSame(['a.csv', 'b.csv', 'c.csv', 'd.csv'], $this->filesOf($id));

        $page = $this->get('/admin/catalog-assistant/deposit/'.$id);
        self::assertSame('4', $page->filter('[data-testid="catalog-assistant-deposit-files-count"]')->attr('data-count'));
    }

    public function testASendWithARefusedFileKeepsNoneAndSaysWhy(): void
    {
        $this->loginAs($this->factory->admin());
        $id = $this->twoFiles();
        $before = $this->rawFiles($id);

        $this->post('/admin/catalog-assistant/deposit/'.$id.'/files', ['_token' => $this->token()], ['files' => [$this->upload('ok.csv', "Ref;Name\nO1;o\n"), $this->upload('virus.exe', 'MZ')]]);
        self::assertSame('error: The file "virus.exe" must be a .csv, .tsv, .txt or .xlsx file', $this->flashes());
        self::assertSame($before, $this->rawFiles($id));

        $this->post('/admin/catalog-assistant/deposit/'.$id.'/files', ['_token' => $this->token()]);
        self::assertSame('error: Choose between 1 and 100 files', $this->flashes());
        self::assertSame($before, $this->rawFiles($id));
    }

    public function testFilesAreRefusedOnceTheDepositWasAnalysed(): void
    {
        $this->loginAs($this->factory->admin());
        $id = $this->twoFiles();
        (new AnalysisRun())->setDepositId($id)->setStatus('done')->setLocale('en_US')->setRetryLater(false)->save();
        $before = $this->rawFiles($id);

        $this->post('/admin/catalog-assistant/deposit/'.$id.'/files', ['_token' => $this->token()], ['files' => [$this->upload('late.csv', "Ref;Name\nL1;l\n")]]);
        self::assertSame('error: Files can no longer be added to this deposit.', $this->flashes());

        $this->post('/admin/catalog-assistant/deposit/'.$id.'/files/0/delete', ['_token' => $this->token()]);
        self::assertSame('error: Files can no longer be removed from this deposit.', $this->flashes());
        self::assertSame($before, $this->rawFiles($id));
    }

    public function testAFileIsRemovedThroughTheScreenAndTheLastOneStays(): void
    {
        $this->loginAs($this->factory->admin());
        $id = $this->twoFiles();
        $page = $this->get('/admin/catalog-assistant/deposit/'.$id);
        $hashes = $page->filter('form[data-testid$="-dialog-form"] input[name="sha256"]')->each(static fn (Crawler $node): string => (string) $node->attr('value'));
        $paths = array_map(static fn ($file): string => $file->path, (new DepositRepository())->find($id)->files);

        $this->post('/admin/catalog-assistant/deposit/'.$id.'/files/0/delete', ['_token' => $this->token(), 'sha256' => $hashes[1]]);
        self::assertSame('error: The files of the deposit changed: reload the page', $this->flashes());
        self::assertSame(['a.csv', 'b.csv'], $this->filesOf($id));

        $this->post('/admin/catalog-assistant/deposit/'.$id.'/files/0/delete', ['_token' => $this->token(), 'sha256' => $hashes[0]]);
        self::assertSame('success: The file is removed', $this->flashes());
        self::assertSame(['b.csv'], $this->filesOf($id));
        self::assertFileDoesNotExist($paths[0]);
        self::assertFileExists($paths[1]);

        $this->post('/admin/catalog-assistant/deposit/'.$id.'/files/0/delete', ['_token' => $this->token()]);
        self::assertSame('error: The last file of a deposit cannot be removed', $this->flashes());
        $this->post('/admin/catalog-assistant/deposit/'.$id.'/files/7/delete', ['_token' => $this->token()]);
        self::assertSame('error: The deposit has no such file', $this->flashes());
        self::assertSame(['b.csv'], $this->filesOf($id));
    }

    public function testBothWritesAreGuardedByTheRightAndByTheToken(): void
    {
        $this->loginAs($this->factory->admin());
        $id = $this->twoFiles();
        $state = fn (): array => [$this->rawFiles($id), DepositQuery::create()->count()];

        $this->assertWriteIsGuarded('/admin/catalog-assistant/deposit/'.$id.'/files', AccessManager::CREATE, [], $state);
        $this->assertWriteIsGuarded('/admin/catalog-assistant/deposit/'.$id.'/files/0/delete', AccessManager::CREATE, [], $state);

        $before = $state();
        $uri = '/admin/catalog-assistant/deposit/'.$id.'/files';

        foreach ([[], ['_token' => 'forged']] as $parameters) {
            $this->loginAs($this->factory->admin());
            $this->post($uri, $parameters, ['files' => [$this->upload('c.csv', "Ref;Name\nC1;z\n")]]);
            self::assertResponseRedirects('/admin/catalog-assistant/deposit/'.$id);
            self::assertSame($before, $state(), 'files sent with a bad token are not kept');
        }

        $this->loginAs($this->moduleAdmin([AccessManager::VIEW]));
        $this->post($uri, ['_token' => $this->token()], ['files' => [$this->upload('c.csv', "Ref;Name\nC1;z\n")]]);
        self::assertResponseStatusCodeSame(403);
        self::assertSame($before, $state(), 'files sent without the right are not kept');
    }

    public function testAnUnknownDepositIsNotFoundOnBothRoutes(): void
    {
        $this->loginAs($this->factory->admin());
        $token = $this->token();

        $this->post('/admin/catalog-assistant/deposit/999999/files', ['_token' => $token], ['files' => [$this->upload('c.csv', "Ref;Name\nC1;z\n")]]);
        self::assertResponseStatusCodeSame(404);
        $this->post('/admin/catalog-assistant/deposit/999999/files/0/delete', ['_token' => $token]);
        self::assertResponseStatusCodeSame(404);
    }

    public function testABodyLargerThanThePostLimitIsSaidSoAndNotTakenForABadToken(): void
    {
        $this->loginAs($this->factory->admin());
        $id = $this->twoFiles();
        $this->token();

        foreach (['/admin/catalog-assistant/deposit/'.$id.'/files', '/admin/catalog-assistant/deposit'] as $uri) {
            // PHP gives an application nothing of a body above post_max_size: neither the token nor the files
            $this->client->request('POST', $uri, [], [], ['CONTENT_LENGTH' => 50 * 1024 ** 3]);
            self::assertResponseRedirects();
            $flash = $this->flashes();

            self::assertMatchesRegularExpression('/error: The files sent together are larger than the server accepts \(\d+(\.\d+)? [KMG]?B\): send fewer files at a time/', $flash, $uri);
            self::assertStringNotContainsString('security token', $flash, $uri);
        }
    }

    public function testTheFormOfTheFirstDepositTellsWhatTheServerTakesInOneSend(): void
    {
        $this->loginAs($this->factory->admin());
        $page = $this->get('/admin/catalog-assistant/deposit');

        self::assertStringContainsString('From 1 to 100 files', $page->filter('[data-testid="catalog-assistant-deposit-form"]')->text());
        self::assertSame((string) ((int) \ini_get('max_file_uploads') ?: 20), $page->filter('[data-testid="catalog-assistant-deposit-send-help"]')->attr('data-max-per-send'));
        self::assertMatchesRegularExpression('/\d+(\.\d+)? MB in one send/', $page->filter('[data-testid="catalog-assistant-deposit-send-help"]')->text());
    }
}
