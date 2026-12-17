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

use CatalogAssistant\Admin\UploadLimitSource;
use CatalogAssistant\Deposit\DepositRepository;
use CatalogAssistant\FeatureReference\FeatureProposalRepository;
use CatalogAssistant\FeatureReference\Run\FeatureRunLauncher;
use CatalogAssistant\FeatureReference\Run\PrepareFeatures;
use CatalogAssistant\FeatureReference\Run\PrepareFeaturesHandler;
use CatalogAssistant\Model\FeatureRunQuery;
use CatalogAssistant\Model\Map\FeatureRunTableMap;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CatalogAssistant\Tests\Ai\ScriptedGateway;
use CatalogAssistant\Tests\Unit\FeatureReference\FeatureFixtures;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Core\Security\AccessManager;
use Thelia\Model\Lang;
use Thelia\Model\LangQuery;

/**
 * The table of correspondence a merchant sends with a preparation of the feature reference: kept next to the files of the
 * deposit, checked at the upload, handed to the preparation by the worker, removed once it is used.
 */
final class FeatureMappingTableScreenTest extends DepositScreenTestCase
{
    use FeatureFixtures;

    private const TARIFF = "Référence;Désignation;Famille;Prix achat HT\nCA-100;Casque zz;Casques zz;40,00\nCA-200;Gants zz;Casques zz;10,00\n";
    private const FEATURES = "Référence;Caractéristique;Valeur\nCA-100;Color;Black\nCA-100;Color;Matte\nCA-200;Color;White\nCA-100;Material;ABS\n";

    private string $default;
    private int $modelId;
    private int $depositId;
    private FixedUploadLimits $limits;

    protected function setUp(): void
    {
        parent::setUp();

        $this->default = Lang::getDefaultLanguage()->getLocale();
        $this->limits = new FixedUploadLimits();
        static::getContainer()->set(UploadLimitSource::class, $this->limits);
        $this->loginAs($this->factory->admin());

        $model = self::model();
        $profile = $model->profile;
        $profile['columns']['Prix achat HT'] = ['field' => 'price'];
        $saved = (new SupplierModelRepository())->save($model->withChanges(['name' => 'Table supplier', 'profile' => $profile]));
        \assert($saved instanceof SupplierModelDefinition);
        $this->modelId = $saved->id;
        $this->depositId = $this->depositFiles(['tarif_a.csv' => self::TARIFF, 'carac_a.csv' => self::FEATURES], (string) $saved->id);
    }

    private function prepare(?UploadedFile $table, array $extra = []): void
    {
        $this->post('/admin/catalog-assistant/model/'.$this->modelId.'/features/prepare', ['_token' => $this->token(), 'deposit' => (string) $this->depositId] + $extra, null === $table ? [] : ['mapping_table' => $table]);
    }

    /**
     * @return list<string> the tables kept in the folder of the deposit
     */
    private function keptTables(): array
    {
        $deposit = (new DepositRepository())->find($this->depositId);

        return glob(\dirname($deposit->files[0]->path).'/mapping-table-*') ?: [];
    }

    private function runQueuedPreparation(): void
    {
        $message = $this->bus->messages[array_key_last($this->bus->messages)] ?? null;
        self::assertInstanceOf(PrepareFeatures::class, $message);

        (static::getContainer()->get(PrepareFeaturesHandler::class))($message);
        FeatureRunTableMap::clearInstancePool();
    }

    /**
     * @return list<\Thelia\Domain\Ai\AiResponse> the translation of the two features, the decision being the table's
     */
    private function translationOnly(): array
    {
        return [ScriptedGateway::structured(self::translation([
            ['index' => 0, 'values' => [0 => [$this->default => 'Noir zz'], 1 => [$this->default => 'Mat zz'], 2 => [$this->default => 'Blanc zz']]],
            ['index' => 1, 'values' => [0 => [$this->default => 'ABS zz']]],
        ]))];
    }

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

    private function flash(string $type): string
    {
        return $this->client->followRedirect()->filter('[data-testid="bo-flash-'.$type.'"]')->text();
    }

    public function testTheScreenOffersTheFieldWithItsLimit(): void
    {
        $page = $this->get('/admin/catalog-assistant/model/'.$this->modelId.'/features');

        $form = $page->filter('form[data-testid="catalog-assistant-features-prepare-form"]');
        self::assertSame('multipart/form-data', $form->attr('enctype'));
        self::assertCount(1, $form->filter('input[type="file"][name="mapping_table"]'));
        self::assertStringContainsString('at most 99.75 MB', $form->text(), 'the limit of the zone');
    }

    public function testTheTableIsKeptNextToTheDepositAndReachesThePreparationThenGoes(): void
    {
        $this->gateway->script = new ScriptedGateway($this->translationOnly());

        $this->prepare($this->upload('table.csv', "Supplier;Shop\nColor;Couleur zz\nMaterial;Matiere zz\n"));
        self::assertResponseRedirects('/admin/catalog-assistant/model/'.$this->modelId.'/features');

        $kept = $this->keptTables();
        self::assertCount(1, $kept, 'the table is kept in the folder of the deposit');
        self::assertSame('0600', substr(\sprintf('%o', fileperms($kept[0])), -4));
        FeatureRunTableMap::clearInstancePool();
        self::assertSame($kept[0], FeatureRunQuery::create()->findOne()->getMappingTable(), 'the run carries its path');
        self::assertSame([], $this->gateway->script->requests, 'the request calls no AI');

        $this->runQueuedPreparation();

        $entries = (new FeatureProposalRepository())->pendingFor($this->modelId)->proposal->entries;
        self::assertSame('mapping', $entries['Color']['origin'], 'the table decides, not the AI');
        self::assertSame('Couleur zz', $entries['Color']['names'][$this->default]);
        self::assertSame('Matiere zz', $entries['Material']['names'][$this->default]);
        self::assertCount(1, $this->gateway->script->requests, 'only the translation of the values is asked');
        self::assertSame([], $this->keptTables(), 'a table that was used is removed');
    }

    public function testATableDoesNotStayWhenTheLaunchFailsForAnyReason(): void
    {
        // A launcher whose collaborators are missing fails with an error that is no refusal of the run.
        $broken = (new \ReflectionClass(FeatureRunLauncher::class))->newInstanceWithoutConstructor();
        static::getContainer()->set(FeatureRunLauncher::class, $broken);

        try {
            $this->prepare($this->upload('table.csv', "Supplier;Shop\nColor;Couleur zz\n"));
            self::fail('the failure is not hidden behind a refusal');
        } catch (\Error $failure) {
            self::assertStringContainsString('before initialization', $failure->getMessage());
        }

        self::assertSame([], $this->keptTables(), 'the table of a launch that failed is removed');
        self::assertSame(0, FeatureRunQuery::create()->count());
    }

    public function testAWorkbookIsTakenToo(): void
    {
        $path = sys_get_temp_dir().'/catalog-assistant-table-'.bin2hex(random_bytes(4)).'.xlsx';
        $writer = new Writer();
        $writer->openToFile($path);
        $writer->addRow(Row::fromValues(['Supplier', 'Shop']));
        $writer->addRow(Row::fromValues(['Color', 'Teinte xlsx zz']));
        $writer->addRow(Row::fromValues(['Material', 'Matiere xlsx zz']));
        $writer->close();
        $this->gateway->script = new ScriptedGateway($this->translationOnly());

        $this->prepare(new UploadedFile($path, 'table.xlsx', null, null, true));
        $kept = $this->keptTables();
        self::assertCount(1, $kept);
        self::assertStringEndsWith('.xlsx', $kept[0]);

        $this->runQueuedPreparation();
        @unlink($path);

        self::assertSame('Teinte xlsx zz', (new FeatureProposalRepository())->pendingFor($this->modelId)->proposal->entries['Color']['names'][$this->default]);
    }

    public function testATableTheReaderRefusesIsSaidToTheMerchantAndNothingStarts(): void
    {
        $cases = [
            ["Supplier\nColor\n", 'needs two columns at least'],
            ["Supplier;Shop;klingon\nColor;Teinte;x\n", 'The column "klingon" of the mapping table is not a language'],
            ["Supplier;Shop\n", 'has no row below its headers'],
            ["Supplier;Shop\nColor;Teinte\nColor;Autre\n", 'is already in a previous line'],
        ];

        foreach ($cases as [$content, $message]) {
            $this->prepare($this->upload('table.csv', $content));

            self::assertResponseRedirects('/admin/catalog-assistant/model/'.$this->modelId.'/features');
            self::assertStringContainsString($message, $this->flash('error'));
            self::assertSame(0, FeatureRunQuery::create()->count(), 'no preparation is created');
            self::assertSame([], $this->keptTables(), 'a refused table is not kept');
        }

        self::assertSame([], $this->gateway->script->requests);
    }

    public function testTheMessageIsInTheLanguageOfTheInterface(): void
    {
        $this->useInterfaceLanguage('fr_FR');
        $this->loginAs($this->factory->admin(['locale' => 'fr_FR']));

        $this->prepare($this->upload('table.csv', "Supplier;Shop;klingon\nColor;Teinte;x\n"));

        self::assertStringContainsString('La colonne "klingon" de la table de correspondance n\'est pas une langue', $this->flash('error'));
    }

    public function testAFileThatIsNotATableIsRefused(): void
    {
        $this->prepare($this->upload('table.pdf', "Supplier;Shop\nColor;Teinte\n"));

        self::assertStringContainsString('must be a .csv, .tsv, .txt or .xlsx file', $this->flash('error'));
        self::assertSame(0, FeatureRunQuery::create()->count());
        self::assertSame([], $this->keptTables());
    }

    public function testATableLargerThanTheZoneTakesIsRefused(): void
    {
        $this->limits->uploadMaxFilesize = 200;
        $this->prepare($this->upload('table.csv', "Supplier;Shop\n".str_repeat("Color;Teinte\n", 40)));

        self::assertStringContainsString('larger than the server accepts', $this->flash('error'));
        self::assertSame(0, FeatureRunQuery::create()->count());
        self::assertSame([], $this->keptTables());
    }

    public function testWithoutATableThePreparationIsAsBefore(): void
    {
        $this->prepare(null);

        self::assertResponseRedirects();
        FeatureRunTableMap::clearInstancePool();
        self::assertNull(FeatureRunQuery::create()->findOne()->getMappingTable());
        self::assertSame([], $this->keptTables());
    }

    public function testAPreparationThatIsRefusedDoesNotKeepTheTable(): void
    {
        $this->prepare(null);
        $this->prepare($this->upload('table.csv', "Supplier;Shop\nColor;Teinte\n"));

        self::assertStringContainsString('already being prepared', $this->flash('error'));
        self::assertSame(1, FeatureRunQuery::create()->count());
        self::assertSame([], $this->keptTables(), 'the table of a refused launch is removed');
    }

    public function testTheTableGoesWithTheDeposit(): void
    {
        $this->prepare($this->upload('table.csv', "Supplier;Shop\nColor;Teinte\n"));
        self::assertCount(1, $this->keptTables());
        $directory = \dirname((new DepositRepository())->find($this->depositId)->files[0]->path);

        static::getContainer()->get(\CatalogAssistant\Deposit\DepositStore::class)->discard($this->depositId);

        self::assertDirectoryDoesNotExist($directory, 'the folder is removed with the table in it');
    }

    public function testTheTableIsGuardedLikeThePreparation(): void
    {
        $state = fn (): array => [FeatureRunQuery::create()->count(), $this->keptTables()];

        $this->assertWriteIsGuarded('/admin/catalog-assistant/model/'.$this->modelId.'/features/prepare', AccessManager::CREATE, ['deposit' => (string) $this->depositId], $state);
    }
}
