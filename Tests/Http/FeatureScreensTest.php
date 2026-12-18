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

use CatalogAssistant\FeatureReference\FeatureProposal;
use CatalogAssistant\FeatureReference\FeatureProposalRepository;
use CatalogAssistant\FeatureReference\Run\PrepareFeatures;
use CatalogAssistant\FeatureReference\Run\PrepareFeaturesHandler;
use CatalogAssistant\Model\FeatureReferenceProposalQuery;
use CatalogAssistant\Model\FeatureRunQuery;
use CatalogAssistant\Model\Map\FeatureRunTableMap;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CatalogAssistant\Tests\Ai\ScriptedGateway;
use CatalogAssistant\Tests\Unit\FeatureReference\FeatureFixtures;
use Thelia\Core\Security\AccessManager;
use Thelia\Model\Feature;
use Thelia\Model\FeatureAv;
use Thelia\Model\FeatureQuery;
use Thelia\Model\Lang;

final class FeatureScreensTest extends DepositScreenTestCase
{
    use FeatureFixtures;

    private const TARIFF = "Référence;Désignation;Famille;Prix achat HT\nCA-100;Casque zz;Casques zz;40,00\nCA-200;Gants zz;Casques zz;10,00\n";
    private const FEATURES = "Référence;Caractéristique;Valeur\nCA-100;Color;Black\nCA-100;Color;Matte\nCA-200;Color;White\nCA-100;Material;ABS\n";

    private string $default;

    protected function setUp(): void
    {
        parent::setUp();

        $this->default = Lang::getDefaultLanguage()->getLocale();
        $this->loginAs($this->factory->admin());
    }

    public function testAnUnknownModelIsNotFoundOnEveryRoute(): void
    {
        $token = $this->token();

        $this->get('/admin/catalog-assistant/model/999999/features');
        self::assertResponseStatusCodeSame(404);

        foreach (['prepare', 'save', 'apply'] as $action) {
            $this->post('/admin/catalog-assistant/model/999999/features/'.$action, ['_token' => $token, 'proposal' => '1', 'deposit' => '1']);
            self::assertResponseStatusCodeSame(404, $action);
        }

        self::assertSame([], $this->gateway->script->requests);
    }

    public function testTheScreenOffersThePreparationOnlyToWhoMayCreateAndCallsNoAi(): void
    {
        ['model' => $model] = $this->supplier();
        $uri = '/admin/catalog-assistant/model/'.$model->id.'/features';

        $page = $this->get($uri);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-features-prepare-form"]'));
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-features-none"]'));
        $languages = $page->filter('[data-testid="catalog-assistant-features-locales"] label');
        self::assertGreaterThan(0, $languages->count(), 'the languages the proposal can be translated into are offered');

        foreach ($languages as $label) {
            self::assertDoesNotMatchRegularExpression('/^[a-z]{2}_[A-Z]{2}$/', trim($label->textContent), 'a language is named, not coded');
        }

        self::assertSame([], $this->gateway->script->requests);
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));

        $this->loginAs($this->moduleAdmin([AccessManager::VIEW]));
        $page = $this->get($uri);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $page->filter('[data-testid="catalog-assistant-features-prepare"]'));
    }

    public function testAnEmptyProposalSaysWhyWhenNoColumnOfTheFilesIsAFeature(): void
    {
        $model = self::model();
        $profile = $model->profile;
        $profile['columns']['Prix achat HT'] = ['field' => 'price'];
        $wideOnly = \array_slice($model->toArray()['files'], 0, 1);
        $model = (new SupplierModelRepository())->save($model->withChanges(['name' => 'No feature supplier', 'profile' => $profile, 'files' => $wideOnly]));
        (new FeatureProposalRepository())->save($model->id, new FeatureProposal([$this->default], []));
        $uri = '/admin/catalog-assistant/model/'.$model->id.'/features';

        $page = $this->get($uri);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-features-no-source"]'));
        self::assertCount(0, $page->filter('[data-testid="catalog-assistant-features-empty"]'));

        $profile['columns']['Couleur'] = ['field' => 'feature'];
        (new SupplierModelRepository())->save($model->withChanges(['profile' => $profile]));

        $page = $this->get($uri);
        self::assertCount(0, $page->filter('[data-testid="catalog-assistant-features-no-source"]'));
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-features-empty"]'));
    }

    public function testEveryWriteOfTheFeatureReferenceIsGuarded(): void
    {
        ['model' => $model, 'deposit' => $deposit] = $this->supplier();
        $base = '/admin/catalog-assistant/model/'.$model->id.'/features';
        $color = $this->shopColor();
        $this->gateway->script = new ScriptedGateway($this->answers($color->getId()));
        $state = fn (): array => [
            FeatureReferenceProposalQuery::create()->select(['Id', 'Status', 'Payload'])->orderById()->find()->toArray(),
            (new SupplierModelRepository())->find($model->id)->dictionaries,
            \count($this->gateway->script->requests),
            FeatureQuery::create()->count(),
            FeatureRunQuery::create()->count(),
        ];

        $this->assertWriteIsGuarded($base.'/prepare', AccessManager::CREATE, ['deposit' => (string) $deposit], $state);

        $this->post($base.'/prepare', ['_token' => $this->token(), 'deposit' => (string) $deposit]);
        $this->runQueuedPreparation();
        $proposal = (int) FeatureReferenceProposalQuery::create()->findOne()->getId();

        $this->assertWriteIsGuarded($base.'/save', AccessManager::CREATE, ['proposal' => (string) $proposal, 'entries' => [0 => ['feature' => '', 'names' => [$this->default => 'Changed']]]], $state);
        $this->assertWriteIsGuarded($base.'/apply', AccessManager::CREATE, ['proposal' => (string) $proposal], $state);
    }

    public function testTheProposalIsPreparedCorrectedWithOneFeatureDroppedAndApplied(): void
    {
        ['model' => $model, 'deposit' => $deposit] = $this->supplier();
        $base = '/admin/catalog-assistant/model/'.$model->id.'/features';
        $color = $this->shopColor();
        $features = FeatureQuery::create()->count();
        $this->gateway->script = new ScriptedGateway($this->answers($color->getId()));

        $this->post($base.'/prepare', ['_token' => $this->token(), 'deposit' => (string) $deposit]);
        self::assertResponseRedirects($base);
        self::assertSame([], $this->gateway->script->requests, 'the request calls no AI: the preparation is handed to the queue');
        self::assertInstanceOf(PrepareFeatures::class, $this->bus->messages[array_key_last($this->bus->messages)]);
        self::assertNull(FeatureReferenceProposalQuery::create()->findOne(), 'no proposal before a worker has run');

        $page = $this->client->followRedirect();
        self::assertStringContainsString('this page follows it', implode(' ', $page->filter('[data-testid="bo-flash-success"]')->each(static fn ($node): string => $node->text())));
        self::assertSame('queued', $page->filter('[data-testid="catalog-assistant-features-preparation-status"]')->attr('data-status'));
        self::assertCount(0, $page->filter('[data-testid="catalog-assistant-features-prepare-form"]'), 'no second preparation while one is waiting');
        self::assertStringContainsString('http-equiv="refresh"', $this->client->getResponse()->getContent(), 'the page follows the preparation');

        $this->post($base.'/prepare', ['_token' => $this->token(), 'deposit' => (string) $deposit]);
        $this->client->followRedirect();
        self::assertStringContainsString('already being prepared', implode(' ', $this->client->getCrawler()->filter('[data-testid="bo-flash-error"]')->each(static fn ($node): string => $node->text())));
        self::assertCount(1, FeatureRunQuery::create()->find(), 'a second preparation is refused while the first lives');

        $this->runQueuedPreparation();
        self::assertCount(2, $this->gateway->script->requests, 'one call decides, one translates');
        self::assertSame($features, FeatureQuery::create()->count(), 'nothing is written in the shop before the apply');
        self::assertSame([], (new SupplierModelRepository())->find($model->id)->dictionaries['features'], 'nor in the model');

        $page = $this->get($base);
        self::assertCount(2, $page->filter('[data-testid="catalog-assistant-features-entry"]'));
        self::assertSame(['Color', 'Material'], $page->filter('[data-testid="catalog-assistant-features-supplier-name"]')->each(static fn ($node): string => trim($node->text())));
        self::assertSame((string) $color->getId(), $page->filter('[data-testid="catalog-assistant-features-feature"] option[selected]')->first()->attr('value'));
        self::assertCount(3, $page->filter('[data-testid="catalog-assistant-features-entry"]')->first()->filter('[data-testid="catalog-assistant-features-value"]'));
        $proposal = (string) $page->filter('input[name="proposal"]')->first()->attr('value');

        $this->post($base.'/save', ['_token' => $this->token(), 'proposal' => $proposal, 'entries' => [0 => ['keep' => '1', 'feature' => (string) $color->getId(), 'names' => [$this->default => 'Couleur zz']], 1 => ['feature' => '', 'names' => [$this->default => 'Matière zz']]]]);
        $page = $this->client->followRedirect();
        self::assertStringContainsString('corrections are saved', $page->filter('[data-testid="bo-flash-success"]')->text());
        self::assertSame(['1', '0'], $page->filter('[data-testid="catalog-assistant-features-entry"]')->each(static fn ($node): string => (string) $node->attr('data-keep')), 'the second feature is dropped');
        self::assertCount(0, $page->filter('[data-testid="catalog-assistant-features-kept"]'), 'nothing is kept before the apply, so no count is shown');

        $this->post($base.'/apply', ['_token' => $this->token(), 'proposal' => $proposal]);
        $page = $this->client->followRedirect();
        self::assertStringContainsString('applied to the supplier model', $page->filter('[data-testid="bo-flash-success"]')->text());
        self::assertStringContainsString('1 feature(s) kept', $page->filter('[data-testid="catalog-assistant-features-kept"]')->text());
        self::assertStringContainsString('1 feature(s) left out', $page->filter('[data-testid="catalog-assistant-features-dropped"]')->text());

        $dictionary = (new SupplierModelRepository())->find($model->id)->dictionaries['features'];
        self::assertTrue($dictionary['Color']['keep']);
        self::assertSame($color->getId(), $dictionary['Color']['featureId']);
        self::assertSame('Couleur zz', $dictionary['Color']['names'][$this->default]);
        self::assertSame('Noir zz', $dictionary['Color']['values']['Black'][$this->default]);
        self::assertFalse($dictionary['Material']['keep'], 'the dropped feature is remembered as dropped');
        self::assertSame($features, FeatureQuery::create()->count(), 'the feature of the shop is reused, none is created');
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-features-none"]'), 'the proposal is spent');

        $this->post($base.'/apply', ['_token' => $this->token(), 'proposal' => $proposal]);
        $this->client->followRedirect();
        self::assertStringContainsString('does not exist or is not waiting', $this->client->getCrawler()->filter('[data-testid="bo-flash-error"]')->text());
    }

    public function testADepositOfAnotherModelAndAProposalOfAnotherModelAreRefused(): void
    {
        ['model' => $model, 'deposit' => $deposit] = $this->supplier();
        $other = $this->supplier('Other feature supplier');
        $base = '/admin/catalog-assistant/model/'.$model->id.'/features';
        $color = $this->shopColor();
        $this->gateway->script = new ScriptedGateway($this->answers($color->getId()));

        $this->post($base.'/prepare', ['_token' => $this->token(), 'deposit' => (string) $other['deposit']]);
        $this->client->followRedirect();
        self::assertStringContainsString('Choose a deposit of this supplier', $this->client->getCrawler()->filter('[data-testid="bo-flash-error"]')->text());
        self::assertSame([], $this->gateway->script->requests);

        $this->post($base.'/prepare', ['_token' => $this->token(), 'deposit' => (string) $deposit]);
        $this->runQueuedPreparation();
        $proposal = (string) FeatureReferenceProposalQuery::create()->findOne()->getId();
        $before = (new SupplierModelRepository())->find($other['model']->id)->dictionaries;

        $this->post('/admin/catalog-assistant/model/'.$other['model']->id.'/features/apply', ['_token' => $this->token(), 'proposal' => $proposal]);
        $this->client->followRedirect();
        self::assertStringContainsString('does not exist or is not waiting', $this->client->getCrawler()->filter('[data-testid="bo-flash-error"]')->text());
        self::assertSame($before, (new SupplierModelRepository())->find($other['model']->id)->dictionaries);
        self::assertNotNull((new FeatureProposalRepository())->pendingFor($model->id), 'the proposal of the right model is still waiting');
    }

    private function runQueuedPreparation(): void
    {
        $message = $this->bus->messages[array_key_last($this->bus->messages)] ?? null;
        self::assertInstanceOf(PrepareFeatures::class, $message, 'the preparation was handed to the queue');

        (static::getContainer()->get(PrepareFeaturesHandler::class))($message);
        FeatureRunTableMap::clearInstancePool();
    }

    /**
     * @return array{model: SupplierModelDefinition, deposit: int}
     */
    private function supplier(string $name = 'Feature supplier'): array
    {
        $model = self::model();
        $profile = $model->profile;
        $profile['columns']['Prix achat HT'] = ['field' => 'price'];
        $model = (new SupplierModelRepository())->save($model->withChanges(['name' => $name, 'profile' => $profile]));
        $deposit = $this->depositFiles(['tarif_a.csv' => self::TARIFF, 'carac_a.csv' => self::FEATURES], (string) $model->id);

        return ['model' => $model, 'deposit' => $deposit];
    }

    private function shopColor(): Feature
    {
        $feature = new Feature();
        $feature->setPosition(1)->setLocale($this->default)->setTitle('Couleur zz')->save();

        foreach (['Noir zz', 'Blanc zz'] as $position => $title) {
            (new FeatureAv())->setFeatureId($feature->getId())->setPosition($position + 1)->setLocale($this->default)->setTitle($title)->save();
        }

        return $feature;
    }

    /**
     * @return list<\Thelia\Domain\Ai\AiResponse>
     */
    private function answers(int $colorId): array
    {
        return [
            ScriptedGateway::structured(self::decision([
                ['index' => 0, 'matched' => $colorId, 'names' => [$this->default => 'Couleur zz']],
                ['index' => 1, 'names' => [$this->default => 'Matiere zz']],
            ])),
            ScriptedGateway::structured(self::translation([
                ['index' => 0, 'values' => [0 => [$this->default => 'Noir zz'], 1 => [$this->default => 'Mat zz'], 2 => [$this->default => 'Blanc zz']]],
                ['index' => 1, 'values' => [0 => [$this->default => 'ABS zz']]],
            ])),
        ];
    }
}
