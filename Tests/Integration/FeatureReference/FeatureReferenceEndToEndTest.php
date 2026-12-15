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

namespace CatalogAssistant\Tests\Integration\FeatureReference;

use CatalogAssistant\Ai\AiCallFailed;
use CatalogAssistant\Ai\StructuredCaller;
use CatalogAssistant\FeatureReference\FeatureInventoryReader;
use CatalogAssistant\FeatureReference\FeatureProfileBinder;
use CatalogAssistant\FeatureReference\FeatureProposalRepository;
use CatalogAssistant\FeatureReference\FeatureReferenceApplier;
use CatalogAssistant\FeatureReference\FeatureReferenceProposer;
use CatalogAssistant\FeatureReference\FeatureReferenceService;
use CatalogAssistant\FeatureReference\MappingTableReader;
use CatalogAssistant\Import\ImportLauncher;
use CatalogAssistant\Merge\DepositMerger;
use CatalogAssistant\Merge\ReaderFactoryWorkSourceOpener;
use CatalogAssistant\Merge\WorkFileBuilder;
use CatalogAssistant\Merge\WorkFileStore;
use CatalogAssistant\Merge\WorkTable;
use CatalogAssistant\Profile\ProfileGenerator;
use CatalogAssistant\Referential\ShopReferential;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CatalogAssistant\Tests\Ai\ScriptedGateway;
use CatalogAssistant\Tests\Integration\RecordingJobStarter;
use CatalogAssistant\Tests\TemporaryDirectory;
use CatalogAssistant\Tests\Unit\FeatureReference\FeatureFixtures;
use CsvImporter\Admin\ImageArchiveExtractor;
use CsvImporter\Admin\UploadStore;
use CsvImporter\Import\CatalogImportRunner;
use CsvImporter\Job\ImportJobRepository;
use CsvImporter\Mapping\MappingValidator;
use CsvImporter\Model\CsvImporterJob;
use CsvImporter\Parsing\NumberParser;
use CsvImporter\Profile\ProfileRepository;
use CsvImporter\Reader\ReaderFactory;
use CsvImporter\Rule\RuleSetFactory;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Thelia\Domain\Ai\Exception\AiBudgetExceededException;
use Thelia\Model\Feature;
use Thelia\Model\FeatureAv;
use Thelia\Model\FeatureAvI18nQuery;
use Thelia\Model\FeatureAvQuery;
use Thelia\Model\FeatureI18nQuery;
use Thelia\Model\FeatureProductQuery;
use Thelia\Model\FeatureQuery;
use Thelia\Model\Lang;
use Thelia\Model\ProductQuery;
use Thelia\Test\IntegrationTestCase;

/**
 * The reference of features from the files of a deposit to the products of the shop: the proposal of the AI (a script here),
 * its validation, and the import that writes the translated values.
 */
final class FeatureReferenceEndToEndTest extends IntegrationTestCase
{
    use FeatureFixtures;
    use TemporaryDirectory;

    private string $default;
    private string $other;

    protected function setUp(): void
    {
        parent::setUp();

        $this->default = Lang::getDefaultLanguage()->getLocale();
        $this->other = 'de_DE' === $this->default ? 'en_US' : 'de_DE';
    }

    private function service(ScriptedGateway $gateway): FeatureReferenceService
    {
        $opener = new ReaderFactoryWorkSourceOpener(new ReaderFactory());
        $proposals = new FeatureProposalRepository();

        return new FeatureReferenceService(
            new FeatureInventoryReader($opener, new WorkTable()),
            new MappingTableReader($opener),
            new FeatureReferenceProposer(new StructuredCaller($gateway)),
            new ShopReferential(),
            $proposals,
            new FeatureReferenceApplier(static::getContainer()->get(EventDispatcherInterface::class), new FeatureProfileBinder(), new SupplierModelRepository(), $proposals),
        );
    }

    private function savedModel(): SupplierModelDefinition
    {
        $model = self::model();
        $profile = $model->profile;
        $profile['columns']['Prix achat HT'] = ['field' => 'price'];

        return (new SupplierModelRepository())->save($model->withChanges(['profile' => $profile]));
    }

    /**
     * @param list<array{0: string, 1: string, 2: string}> $features article, name, value
     *
     * @return list<string> the files of a deposit
     */
    private function deposit(string $tag, array $features): array
    {
        return [
            $this->writeFile("tarif_$tag.csv", "Référence;Désignation;Famille;Prix achat HT\nCA-100;Casque zz;Casques zz;40,00\nCA-200;Gants zz;Casques zz;10,00\n"),
            $this->writeFile("carac_$tag.csv", "Référence;Caractéristique;Valeur\n".implode("\n", array_map(static fn (array $row): string => implode(';', $row), $features))."\n"),
        ];
    }

    /**
     * @return list<array{0: string, 1: string, 2: string}>
     */
    private function colors(): array
    {
        return [['CA-100', 'Color', 'Black'], ['CA-100', 'Color', 'Matte'], ['CA-200', 'Color', 'White']];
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
     * Decision and translation for the three values of colors(): in the order of frequency then name, Black, Matte, White.
     *
     * @return list<\Thelia\Domain\Ai\AiResponse>
     */
    private function colorAnswers(int $featureId, bool $withOther): array
    {
        $names = [$this->default => 'Couleur zz'] + ($withOther ? [$this->other => 'Farbe zz'] : []);
        $texts = static fn (string $default, string $other, bool $withOther): array => [$default => $default] + ($withOther ? [$other => $other] : []);

        return [
            ScriptedGateway::structured(self::decision([['index' => 0, 'matched' => $featureId, 'names' => $names]])),
            ScriptedGateway::structured(self::translation([['index' => 0, 'values' => [
                0 => [$this->default => 'Noir zz'] + ($withOther ? [$this->other => 'Schwarz zz'] : []),
                1 => [$this->default => 'Mat zz'] + ($withOther ? [$this->other => 'Matt zz'] : []),
                2 => [$this->default => 'Blanc zz'] + ($withOther ? [$this->other => 'Weiss zz'] : []),
            ]]])),
        ];
    }

    private function import(SupplierModelDefinition $model, array $deposit): CsvImporterJob
    {
        $table = new WorkTable();
        $work = (new WorkFileBuilder(new DepositMerger($table, new ReaderFactoryWorkSourceOpener(new ReaderFactory())), $table, new WorkFileStore($this->directory())))->build($model, $deposit);
        $launcher = new ImportLauncher(
            new ProfileGenerator(new MappingValidator(), new RuleSetFactory(new NumberParser())),
            new ProfileRepository(),
            new ImportJobRepository(),
            new RecordingJobStarter(),
            new SupplierModelRepository(),
            new UploadStore($this->directory().'/project', new ImageArchiveExtractor()),
        );
        $job = $launcher->launch($model, $work->path, false, null, $work->report->columns)['job'];
        static::getContainer()->get(CatalogImportRunner::class)->run($job);
        $job->reload();

        return $job;
    }

    /**
     * @return list<string> the values of a feature a product carries, in the default language
     */
    private function valuesOfProduct(string $reference, string $featureTitle): array
    {
        $product = ProductQuery::create()->findOneByRef($reference);
        $feature = FeatureI18nQuery::create()->filterByLocale($this->default)->filterByTitle($featureTitle)->findOne();
        $titles = [];

        foreach (FeatureProductQuery::create()->filterByProductId($product->getId())->filterByFeatureId($feature->getId())->find() as $link) {
            $titles[] = (string) FeatureAvI18nQuery::create()->filterById($link->getFeatureAvId())->filterByLocale($this->default)->findOne()->getTitle();
        }

        sort($titles);

        return $titles;
    }

    protected function tearDown(): void
    {
        if (null !== $this->temporaryDirectory && is_dir($this->temporaryDirectory.'/project')) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->temporaryDirectory.'/project', \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
                $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }

            rmdir($this->temporaryDirectory.'/project');
        }

        $this->removeTemporaryFiles();
    }

    private function removeTemporaryFiles(): void
    {
        if (null !== $this->temporaryDirectory) {
            foreach (glob($this->temporaryDirectory.'/{,var/catalog-assistant/work/}*', \GLOB_BRACE) ?: [] as $file) {
                is_file($file) && unlink($file);
            }

            foreach ([$this->temporaryDirectory.'/var/catalog-assistant/work', $this->temporaryDirectory.'/var/catalog-assistant', $this->temporaryDirectory.'/var', $this->temporaryDirectory] as $directory) {
                is_dir($directory) && @rmdir($directory);
            }

            $this->temporaryDirectory = null;
        }

        parent::tearDown();
    }

    public function testTheBlackAndWhiteOfTheSupplierBecomeTheValuesOfTheShopAndTheImportWritesThem(): void
    {
        $color = $this->shopColor();
        $features = FeatureQuery::create()->count();
        $values = FeatureAvQuery::create()->count();
        $gateway = new ScriptedGateway($this->colorAnswers($color->getId(), true));
        $service = $this->service($gateway);

        $stored = $service->prepare($this->savedModel(), $this->deposit('a', $this->colors()), [$this->other]);

        self::assertCount(2, $gateway->requests, 'one call decides, one translates');
        self::assertSame($color->getId(), $stored->proposal->entries['Color']['featureId']);
        self::assertSame($features, FeatureQuery::create()->count(), 'nothing is written before the validation');

        $model = $service->apply($stored->id);

        self::assertSame($features, FeatureQuery::create()->count(), 'no feature more');
        self::assertSame($values + 1, FeatureAvQuery::create()->count(), 'the only value created is Mat zz');
        self::assertSame('Couleur zz', FeatureI18nQuery::create()->filterById($color->getId())->filterByLocale($this->default)->findOne()->getTitle());
        self::assertSame('Farbe zz', FeatureI18nQuery::create()->filterById($color->getId())->filterByLocale($this->other)->findOne()->getTitle());

        $job = $this->import((new SupplierModelRepository())->find($model->id), $this->deposit('a', $this->colors()));

        self::assertSame('done', $job->getStatus(), (string) $job->getError());
        self::assertSame(['Mat zz', 'Noir zz'], $this->valuesOfProduct('CA-100', 'Couleur zz'), 'the values of the supplier are written as values of the shop, in the default language');
        self::assertSame(['Blanc zz'], $this->valuesOfProduct('CA-200', 'Couleur zz'));
        self::assertSame($features, FeatureQuery::create()->count(), 'the import creates no feature');
        self::assertSame($values + 1, FeatureAvQuery::create()->count(), 'the import creates no value: it reuses the ones of the reference');
    }

    public function testTheFilesOfADepositStoredUnderRandomNamesAreFoundByTheNamesTheMerchantDropped(): void
    {
        $color = $this->shopColor();
        $service = $this->service(new ScriptedGateway($this->colorAnswers($color->getId(), true)));
        $price = $this->writeFile('3b1e5f.csv', "Référence;Désignation;Famille;Prix achat HT\nCA-100;Casque zz;Casques zz;40,00\n");
        $features = $this->writeFile('a07d92.csv', "Référence;Caractéristique;Valeur\nCA-100;Color;Black\nCA-100;Color;Matte\nCA-200;Color;White\n");

        $stored = $service->prepare($this->savedModel(), [$price, $features], [$this->other], null, [$price => 'tarif_may.csv', $features => 'carac_may.csv']);

        self::assertSame($color->getId(), $stored->proposal->entries['Color']['featureId']);
    }

    public function testASecondDepositWithTheSameFeaturesAndValuesCostsNoCallAndImportsTheSame(): void
    {
        $color = $this->shopColor();
        $first = $this->service(new ScriptedGateway($this->colorAnswers($color->getId(), true)));
        $stored = $first->prepare($this->savedModel(), $this->deposit('a', $this->colors()), [$this->other]);
        $applied = $first->apply($stored->id);

        $gateway = new ScriptedGateway([]);
        $second = $this->service($gateway);
        $again = $second->prepare((new SupplierModelRepository())->find($applied->id), $this->deposit('b', array_reverse($this->colors())), [$this->other]);

        self::assertSame([], $gateway->requests);
        self::assertSame([], $again->proposal->entries);
        self::assertSame(0, $again->proposal->calls);

        $model = $second->apply($again->id);

        self::assertSame($applied->dictionaries, $model->dictionaries, 'the dictionary does not change');
        $rules = $model->profile['rules'];
        self::assertSame('Mat zz|Noir zz', end($rules)['values']['Matte|Black'], 'the only addition is the cell the new deposit joins in another order, translated by the dictionary');
        self::assertSame('done', $this->import($model, $this->deposit('b', $this->colors()))->getStatus());
        self::assertSame(['Mat zz', 'Noir zz'], $this->valuesOfProduct('CA-100', 'Couleur zz'));
    }

    public function testAnewCombinationOfKnownValuesIsTranslatedWithoutCallByTheNextProposal(): void
    {
        $color = $this->shopColor();
        $service = $this->service(new ScriptedGateway($this->colorAnswers($color->getId(), false)));
        $applied = $service->apply($service->prepare($this->savedModel(), $this->deposit('a', $this->colors()))->id);

        $gateway = new ScriptedGateway([]);
        $next = $this->service($gateway);
        $deposit = $this->deposit('b', [['CA-100', 'Color', 'White'], ['CA-100', 'Color', 'Matte'], ['CA-200', 'Color', 'Black']]);
        $model = $next->apply($next->prepare($applied, $deposit)->id);

        self::assertSame([], $gateway->requests);
        $rules = $model->profile['rules'];
        self::assertSame('Blanc zz|Mat zz', end($rules)['values']['White|Matte'], 'the cell that joins White and Matte is known, though no deposit had it before');

        self::assertSame('done', $this->import($model, $deposit)->getStatus());
        self::assertSame(['Blanc zz', 'Mat zz'], $this->valuesOfProduct('CA-100', 'Couleur zz'));
    }

    public function testALanguageTickedLaterCompletesOnlyTheMissingTranslationsWithOneCall(): void
    {
        $color = $this->shopColor();
        $first = $this->service(new ScriptedGateway($this->colorAnswers($color->getId(), false)));
        $applied = $first->apply($first->prepare($this->savedModel(), $this->deposit('a', $this->colors()))->id);
        self::assertNull(FeatureI18nQuery::create()->filterById($color->getId())->filterByLocale($this->other)->findOne());

        $gateway = new ScriptedGateway([ScriptedGateway::structured(self::translation([['index' => 0, 'names' => [$this->other => 'Farbe zz'], 'values' => [
            0 => [$this->other => 'Schwarz zz'], 1 => [$this->other => 'Matt zz'], 2 => [$this->other => 'Weiss zz'],
        ]]]))]);
        $second = $this->service($gateway);
        $stored = $second->prepare($applied, $this->deposit('b', $this->colors()), [$this->other]);

        self::assertCount(1, $gateway->requests);
        $asked = json_decode($gateway->requests[0]->untrustedContents[0]->content, true)['features'][0];
        self::assertSame([$this->other], $asked['names']);
        self::assertSame([[$this->other], [$this->other], [$this->other]], array_column($asked['values'], 'locales'));

        $model = $second->apply($stored->id);

        self::assertSame('Farbe zz', FeatureI18nQuery::create()->filterById($color->getId())->filterByLocale($this->other)->findOne()->getTitle());
        self::assertSame('Couleur zz', FeatureI18nQuery::create()->filterById($color->getId())->filterByLocale($this->default)->findOne()->getTitle());
        self::assertSame('Matt zz', FeatureAvI18nQuery::create()->filterByLocale($this->other)->filterByTitle('Matt zz')->findOne()->getTitle());
        self::assertSame('Weiss zz', $model->dictionaries['features']['Color']['values']['White'][$this->other]);

        $third = new ScriptedGateway([]);
        $this->service($third)->prepare($model, $this->deposit('c', $this->colors()), [$this->other]);
        self::assertSame([], $third->requests, 'the language is complete now');
    }

    public function testTheMappingTableFixesTheNameAndTheAiTranslatesTheValues(): void
    {
        $features = FeatureQuery::create()->count();
        $gateway = new ScriptedGateway([
            ScriptedGateway::structured(self::decision([['index' => 0, 'names' => [$this->default => 'Matière zz']]])),
            ScriptedGateway::structured(self::translation([
                ['index' => 0, 'values' => [0 => [$this->default => 'Noir zz'], 1 => [$this->default => 'Mat zz'], 2 => [$this->default => 'Blanc zz']]],
                ['index' => 1, 'values' => [0 => [$this->default => 'Cuir zz']]],
            ])),
        ]);
        $service = $this->service($gateway);
        $table = $this->writeFile('mapping.csv', "Supplier;Shop\nColor;Teinte zz\n");

        $stored = $service->prepare($this->savedModel(), $this->deposit('a', [...$this->colors(), ['CA-100', 'Material', 'Leather']]), [], $table);

        self::assertSame('mapping', $stored->proposal->entries['Color']['origin']);
        self::assertSame([$this->default => 'Teinte zz'], $stored->proposal->entries['Color']['names']);

        self::assertCount(2, $gateway->requests);

        foreach ($gateway->requests as $request) {
            self::assertStringNotContainsString('Color', $request->system.json_encode($request->untrustedContents).json_encode($request->messages));
        }

        self::assertStringNotContainsString('Teinte', json_encode($gateway->requests[0]->untrustedContents));

        $model = $service->apply($stored->id);

        self::assertSame($features + 2, FeatureQuery::create()->count(), 'Teinte zz and Matière zz');

        $job = $this->import($model, $this->deposit('a', [...$this->colors(), ['CA-100', 'Material', 'Leather']]));
        self::assertSame('done', $job->getStatus(), (string) $job->getError());
        self::assertSame(['Mat zz', 'Noir zz'], $this->valuesOfProduct('CA-100', 'Teinte zz'), 'the values of a mapped feature are written as the AI translated them');
        self::assertSame(['Cuir zz'], $this->valuesOfProduct('CA-100', 'Matière zz'));

        $again = new ScriptedGateway([]);
        $this->service($again)->prepare($model, $this->deposit('b', [...$this->colors(), ['CA-100', 'Material', 'Leather']]), [], $table);
        self::assertSame([], $again->requests, 'a second pass asks nothing');
    }

    public function testAFailureOfTheAiCreatesNothingAndLeavesTheModelAndTheProposalsAsTheyWere(): void
    {
        $features = FeatureQuery::create()->count();
        $model = $this->savedModel();
        $gateway = new ScriptedGateway([new AiBudgetExceededException('catalogassistant.feature_reference')]);

        try {
            $this->service($gateway)->prepare($model, $this->deposit('a', $this->colors()), [$this->other]);
            self::fail('The preparation must fail');
        } catch (AiCallFailed $failure) {
            self::assertTrue($failure->retryLater);
        }

        self::assertSame($features, FeatureQuery::create()->count());
        self::assertSame($model->toArray(), (new SupplierModelRepository())->find($model->id)->toArray());
        self::assertNull((new FeatureProposalRepository())->pendingFor($model->id));
    }

    public function testAFeatureTheAiDroppedIsNotImportedAndItsColumnLeavesTheProfile(): void
    {
        $gateway = new ScriptedGateway([ScriptedGateway::structured(self::decision([['index' => 0, 'keep' => false, 'reason' => 'Internal code.']]))]);
        $service = $this->service($gateway);
        $features = FeatureQuery::create()->count();
        $deposit = $this->deposit('a', [['CA-100', 'Pallet', 'P12'], ['CA-200', 'Pallet', 'P13']]);

        $model = $service->apply($service->prepare($this->savedModel(), $deposit)->id);

        self::assertSame(['REF', 'Désignation', 'Famille', 'Prix achat HT'], array_keys($model->profile['columns']));
        self::assertSame([], $model->files[1]->keep === null ? ['all'] : array_diff($model->files[1]->keep, ['REF', 'Désignation', 'Famille', 'Prix achat HT']), 'the pivot keeps no Pallet');
        self::assertSame('done', $this->import($model, $deposit)->getStatus());
        self::assertSame($features, FeatureQuery::create()->count(), 'the dropped feature is not created by the import');
    }
}
