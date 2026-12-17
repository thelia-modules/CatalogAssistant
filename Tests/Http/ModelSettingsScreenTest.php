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

use CatalogAssistant\Admin\Presenter\CategoryChoices;
use CatalogAssistant\Model\WritingRun;
use CatalogAssistant\Model\WritingRunQuery;
use CatalogAssistant\Supplier\ModelInUse;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CatalogAssistant\Supplier\WritingMode;
use CatalogAssistant\Writing\WritingStatus;
use Symfony\Component\DomCrawler\Crawler;
use Thelia\Core\Security\AccessManager;
use Thelia\Model\AdminLogQuery;
use Thelia\Model\Category;
use Thelia\Model\Lang;

/**
 * The settings of a supplier model, by hand: the categories kept out of the analysis, the way the texts are written, the
 * writing guide and its examples.
 */
final class ModelSettingsScreenTest extends DepositScreenTestCase
{
    private SupplierModelDefinition $model;

    protected function setUp(): void
    {
        parent::setUp();

        $this->loginAs($this->factory->admin());
        $this->createTheShop();
        $this->model = (new SupplierModelRepository())->save($this->savedModel()->withChanges([
            'categoryExclusions' => ['Promotions zz', 'Removed category zz'],
            'instruction' => 'Short and direct.',
            'writing' => ['mode' => 'translate', 'examples' => ['First example text.']],
        ]));
    }

    private function uri(?int $id = null): string
    {
        return '/admin/catalog-assistant/model/'.($id ?? $this->model->id).'/settings';
    }

    /**
     * @param array<string, mixed> $form
     */
    private function submit(string $uri, array $form): void
    {
        $this->post($uri, $form + ['_token' => $this->token()]);
    }

    /**
     * The messages the page after a write shows, each prefixed with its type.
     *
     * @return list<string>
     */
    private function flashes(): array
    {
        $page = $this->client->followRedirect();

        return array_values($page->filter('[data-testid^="bo-flash-"]')->each(static fn (Crawler $node): string => substr((string) $node->attr('data-testid'), \strlen('bo-flash-')).': '.trim(preg_replace('/\s+/', ' ', $node->text()) ?? '')));
    }

    private function current(): SupplierModelDefinition
    {
        return (new SupplierModelRepository())->find($this->model->id);
    }

    public function testTheListLinksToTheSettingsAndThePageShowsWhatTheModelHolds(): void
    {
        $list = $this->get('/admin/catalog-assistant');
        self::assertSame($this->uri(), $list->filter('[data-model-id="'.$this->model->id.'"] [data-testid="catalog-assistant-models-settings"]')->attr('href'));

        $page = $this->get($this->uri());

        self::assertResponseIsSuccessful();
        self::assertSame([], $this->gateway->script->requests, 'opening the page calls no AI');
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        self::assertSame('translate', $page->filter('[data-testid="catalog-assistant-model-mode"] option[selected]')->attr('value'));
        self::assertSame(['rewrite', 'translate', 'verbatim'], $page->filter('[data-testid="catalog-assistant-model-mode"] option')->each(static fn (Crawler $node): string => (string) $node->attr('value')));
        self::assertSame('Short and direct.', trim($page->filter('[data-testid="catalog-assistant-model-instruction"]')->text()));
        self::assertSame(['First example text.', '', ''], $page->filter('[data-testid="catalog-assistant-model-example"]')->each(static fn (Crawler $node): string => trim($node->text())), 'one box per example the model can hold');
        $checked = array_keys(array_filter($this->choices($page)));
        sort($checked);
        self::assertSame(['Promotions zz', 'Removed category zz'], $checked, 'a name no category carries any more stays offered, and checked');
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-model-settings-save"]'));
    }

    public function testEverySettingIsSavedAndReadBack(): void
    {
        $this->submit($this->uri(), [
            'exclusions_sent' => '1',
            'exclusions' => ['Gants zz', 'Jet zz', 'Removed category zz'],
            'mode' => 'verbatim',
            'instruction' => "  Write for riders.\r\nNo superlatives.  ",
            'examples' => ['One.', '', 'Three.'],
        ]);
        self::assertResponseRedirects($this->uri());

        $flashes = $this->flashes();
        self::assertSame(['success: The settings of the supplier model are saved'], $flashes);

        $model = $this->current();
        self::assertSame(['Gants zz', 'Jet zz', 'Removed category zz'], $model->categoryExclusions);
        self::assertSame(WritingMode::Verbatim, $model->writing->mode);
        self::assertSame("Write for riders.\nNo superlatives.", $model->instruction);
        self::assertSame(['One.', 'Three.'], $model->writing->examples, 'an emptied box removes its example');
        self::assertSame($this->model->dictionaries, $model->dictionaries, 'what the form does not hold is untouched');
        self::assertSame($this->model->profile, $model->profile);

        $page = $this->get($this->uri());
        self::assertSame('verbatim', $page->filter('[data-testid="catalog-assistant-model-mode"] option[selected]')->attr('value'));
        self::assertSame(['One.', 'Three.', ''], $page->filter('[data-testid="catalog-assistant-model-example"]')->each(static fn (Crawler $node): string => trim($node->text())));
        $checked = array_keys(array_filter($this->choices($page)));
        sort($checked);
        self::assertSame(['Gants zz', 'Jet zz', 'Removed category zz'], $checked);
    }

    public function testAnExampleIsAddedAndAllOfThemCanBeRemoved(): void
    {
        $this->submit($this->uri(), ['exclusions_sent' => '1', 'mode' => 'rewrite', 'instruction' => '', 'examples' => ['First example text.', 'Second.', 'Third.']]);
        self::assertSame(['First example text.', 'Second.', 'Third.'], $this->current()->writing->examples);

        $this->submit($this->uri(), ['exclusions_sent' => '1', 'mode' => 'rewrite', 'instruction' => '', 'examples' => ['', '', '']]);
        self::assertSame([], $this->current()->writing->examples);
        self::assertSame('', $this->current()->instruction);
        self::assertSame([], $this->current()->categoryExclusions, 'a form that carries the choice with nothing checked clears it');
    }

    public function testAFormWithoutTheCategoriesLeavesThemAlone(): void
    {
        $this->submit($this->uri(), ['mode' => 'rewrite', 'instruction' => 'x', 'examples' => []]);

        self::assertSame(['Promotions zz', 'Removed category zz'], $this->current()->categoryExclusions);
        self::assertSame('x', $this->current()->instruction);
    }

    public function testOnlyACategoryOfTheShopOrAKeptNameIsTaken(): void
    {
        $this->submit($this->uri(), ['exclusions_sent' => '1', 'exclusions' => ['promotions ZZ', 'Invented zz', ['nested'], 'Gants zz', 'GANTS zz'], 'mode' => 'rewrite', 'instruction' => '', 'examples' => []]);

        self::assertSame(['Promotions zz', 'Gants zz'], $this->current()->categoryExclusions, 'the spelling of the shop, once each, nothing invented');
    }

    public function testAnInvalidFormIsRefusedWithTheReasonAndChangesNothing(): void
    {
        $before = $this->current()->toArray();
        $valid = ['exclusions_sent' => '1', 'exclusions' => ['Gants zz'], 'mode' => 'rewrite', 'instruction' => 'Changed', 'examples' => ['A']];
        $cases = [
            ['The writing mode is "rewrite"', ['mode' => 'invented'] + $valid],
            ['at most 3 examples', ['examples' => ['A', 'B', 'C', 'D']] + $valid],
            ['at most 4000 characters', ['instruction' => str_repeat('x', 4001)] + $valid],
            ['at most 4000 characters', ['examples' => [str_repeat('x', 4001)]] + $valid],
        ];

        foreach ($cases as $position => [$reason, $form]) {
            $this->submit($this->uri(), $form);
            self::assertResponseRedirects($this->uri());
            $flashes = $this->flashes();
            self::assertCount(1, $flashes);
            self::assertStringStartsWith('error: The settings cannot be saved: ', $flashes[0]);
            self::assertStringContainsString($reason, $flashes[0]);
            self::assertSame($before, $this->current()->toArray(), 'nothing is saved: case '.$position);
        }
    }

    public function testMoreCategoriesThanAListHoldsAreRefusedNotCut(): void
    {
        $names = [];

        for ($number = 1; $number <= CategoryChoices::MAXIMUM_EXCLUSIONS + 1; ++$number) {
            $names[] = 'Many zz '.$number;
            (new Category())->setParent(0)->setVisible(1)->setPosition(1)->setLocale(Lang::getDefaultLanguage()->getLocale())->setTitle('Many zz '.$number)->save();
        }

        $before = $this->current()->toArray();
        $this->submit($this->uri(), ['exclusions_sent' => '1', 'exclusions' => $names, 'mode' => 'rewrite', 'instruction' => 'Changed', 'examples' => []]);
        self::assertResponseRedirects($this->uri());

        $flashes = $this->flashes();
        self::assertCount(1, $flashes);
        self::assertStringStartsWith('error: At most 100 categories can be kept out of the analysis', $flashes[0]);
        self::assertSame($before, $this->current()->toArray(), 'nothing is saved, the list is not cut');

        $kept = \array_slice($names, 0, CategoryChoices::MAXIMUM_EXCLUSIONS);
        $this->submit($this->uri(), ['exclusions_sent' => '1', 'exclusions' => $kept, 'mode' => 'rewrite', 'instruction' => '', 'examples' => []]);
        self::assertSame($kept, $this->current()->categoryExclusions, 'the maximum itself is saved');
    }

    public function testTheSettingsAreRefusedWhileWorkRunsForTheModel(): void
    {
        $run = (new WritingRun())->setSupplierModelId($this->model->id)->setLocales('[]')->setStatus(WritingStatus::Queued->value);
        $run->save();
        WritingRunQuery::create()->filterById($run->getId())->update(['Status' => WritingStatus::Running->value, 'HeartbeatAt' => date('Y-m-d H:i:s')]);
        $before = $this->current()->toArray();

        $this->submit($this->uri(), ['exclusions_sent' => '1', 'mode' => 'verbatim', 'instruction' => 'Changed', 'examples' => []]);

        self::assertResponseRedirects($this->uri());
        self::assertSame(['error: '.ModelInUse::CHANGE_MESSAGE], $this->flashes());
        self::assertSame($before, $this->current()->toArray());

        WritingRunQuery::create()->filterById($run->getId())->update(['Status' => WritingStatus::Done->value]);
        $this->submit($this->uri(), ['exclusions_sent' => '1', 'mode' => 'verbatim', 'instruction' => 'Changed', 'examples' => []]);
        self::assertSame('Changed', $this->current()->instruction, 'once the work is over the settings can change');
    }

    public function testASaveStartsFromWhatAWorkerSavedAfterTheLastRead(): void
    {
        $repository = new SupplierModelRepository();
        self::assertSame('Short and direct.', $this->current()->instruction, 'the row is now in the pool');
        $dictionaries = $this->model->dictionaries;
        $dictionaries['families'] = ['Casques' => 'Casques zz > Jet zz'];
        $this->getPropelConnection()->prepare('UPDATE `catalog_assistant_supplier_model` SET `instruction` = ? WHERE `id` = ?')->execute(['Written by a worker.', $this->model->id]);

        $seen = null;
        $kept = $repository->changeWhenIdle($this->model->id, static function (SupplierModelDefinition $current) use (&$seen, $dictionaries): SupplierModelDefinition {
            $seen = $current->instruction;

            return $current->withChanges(['dictionaries' => $dictionaries]);
        });

        self::assertSame('Written by a worker.', $seen, 'the model is read again under the lock');
        self::assertSame('Written by a worker.', $kept->instruction, 'what the worker wrote is kept');
        self::assertSame(['Casques' => 'Casques zz > Jet zz'], $this->current()->dictionaries['families']);
        self::assertNull($repository->changeWhenIdle(987654, static fn (SupplierModelDefinition $model): SupplierModelDefinition => $model));
    }

    public function testTheRefusalWhileWorkRunsIsTranslated(): void
    {
        foreach (['en_US', 'fr_FR'] as $locale) {
            $catalog = require \dirname(__DIR__, 2).'/I18n/backOffice/default-twig/'.$locale.'.php';

            self::assertNotSame('', $catalog[ModelInUse::CHANGE_MESSAGE] ?? '', $locale);
        }

        $french = require \dirname(__DIR__, 2).'/I18n/backOffice/default-twig/fr_FR.php';
        self::assertNotSame(ModelInUse::CHANGE_MESSAGE, $french[ModelInUse::CHANGE_MESSAGE]);
    }

    public function testAnUnknownModelIsNotFound(): void
    {
        $this->get($this->uri(987654));
        self::assertResponseStatusCodeSame(404);

        $this->submit($this->uri(987654), ['mode' => 'rewrite']);
        self::assertResponseStatusCodeSame(404);
    }

    public function testViewingIsEnoughToReadAndUpdatingIsNeededToChange(): void
    {
        $this->loginAs($this->moduleAdmin([AccessManager::VIEW]));
        $page = $this->get($this->uri());

        self::assertResponseIsSuccessful();
        self::assertCount(0, $page->filter('[data-testid="catalog-assistant-model-settings-save"]'));
        self::assertCount(1, $page->filter('[data-testid="catalog-assistant-model-settings-readonly"]'));
        self::assertGreaterThan(0, $page->filter('fieldset[disabled]')->count(), 'the fields are not editable');

        $this->loginAs($this->factory->restrictedAdmin([]));
        $this->get($this->uri());
        self::assertResponseStatusCodeSame(403);
    }

    public function testEverySaveIsGuardedAndLogged(): void
    {
        $state = fn (): array => [$this->current()->toArray()];
        $form = ['exclusions_sent' => '1', 'exclusions' => ['Gants zz'], 'mode' => 'verbatim', 'instruction' => 'Changed', 'examples' => ['A']];

        $this->assertWriteIsGuarded($this->uri(), AccessManager::UPDATE, $form, $state, [AccessManager::VIEW, AccessManager::CREATE]);

        $logged = AdminLogQuery::create()->count();
        $this->loginAs($this->factory->admin());
        $this->submit($this->uri(), $form);
        self::assertSame($logged + 1, AdminLogQuery::create()->count(), 'the change is written in the journal');
        self::assertSame('Changed', $this->current()->instruction);
    }

    /**
     * @return array<string, bool> category name => checked
     */
    private function choices(Crawler $page): array
    {
        $choices = [];

        foreach ($page->filter('[data-testid="catalog-assistant-model-exclusions-choice"]') as $input) {
            $choices[(string) $input->getAttribute('value')] = $input->hasAttribute('checked');
        }

        return $choices;
    }
}
