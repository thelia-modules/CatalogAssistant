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

namespace CatalogAssistant\Tests\Integration\Writing;

use CatalogAssistant\Ai\MonthlyCeiling;
use CatalogAssistant\Ai\StructuredCaller;
use CatalogAssistant\Fingerprint\FingerprintRepository;
use CatalogAssistant\Sheet\SheetStateRepository;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CatalogAssistant\Supplier\WritingMode;
use CatalogAssistant\Tests\Ai\ScriptedGateway;
use CatalogAssistant\Tests\Unit\Supplier\SupplierModelDefinitionTest;
use CatalogAssistant\Writing\ProductTextWriter;
use CatalogAssistant\Writing\SheetAuthor;
use CatalogAssistant\Writing\SheetOutput;
use CatalogAssistant\Writing\SheetTranslator;
use CatalogAssistant\Writing\ShopLanguages;
use CatalogAssistant\Writing\UsagePriceReader;
use CatalogAssistant\Writing\WritingCostRepository;
use CatalogAssistant\Writing\WritingEstimator;
use CatalogAssistant\Writing\WritingLauncher;
use CatalogAssistant\Writing\WritingRunner;
use CatalogAssistant\Writing\WritingRunRepository;
use CatalogAssistant\Writing\WritingSheetRepository;
use CsvImporter\Event\RowWrittenEvent;
use CsvImporter\Import\HtmlCleaner;
use CsvImporter\Mapping\ImportMapping;
use CsvImporter\Profile\ImportProfile;
use CsvImporter\Profile\ProfileRepository;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Domain\Ai\AiGatewayInterface;
use Thelia\Domain\Catalog\Product\ProductFacade;
use Thelia\Model\Lang;
use Thelia\Model\LangQuery;
use Thelia\Model\ProductI18nQuery;

/**
 * The shop of the tests writes in French, can translate into German, and imports a supplier model through the same
 * events a real import dispatches.
 */
trait WritingFixtures
{
    use CreatesCategorisedProducts;

    private ?int $profileId = null;
    private ?SupplierModelDefinition $model = null;

    private function useFrenchAndGerman(): void
    {
        LangQuery::create()->update(['ByDefault' => 0]);
        LangQuery::create()->filterByLocale('fr_FR')->update(['ByDefault' => 1, 'Active' => 1]);
        LangQuery::create()->filterByLocale('de_DE')->update(['Active' => 1]);
        Lang::resetDefaultLanguageCache();
        Lang::resetActiveLangsCache();
    }

    private function forgetTheLanguages(): void
    {
        Lang::resetDefaultLanguageCache();
        Lang::resetActiveLangsCache();
    }

    /**
     * @param list<string> $examples
     */
    private function supplierModel(WritingMode $mode = WritingMode::Rewrite, string $instruction = '', array $examples = []): SupplierModelDefinition
    {
        $profile = [
            'version' => 2,
            'sheet' => null,
            'columns' => [
                'REF' => ['field' => 'reference'],
                'Titel' => ['field' => 'title', 'locale' => 'de_DE'],
                'Désignation' => ['field' => 'title', 'locale' => 'fr_FR'],
                'Description' => ['field' => 'description', 'locale' => 'fr_FR'],
                'Prix' => ['field' => 'price'],
                'Poids (g)' => ['field' => 'weight'],
                'Taille' => ['field' => 'attribute', 'name' => 'Taille'],
            ],
            'rules' => [],
            'grouping' => null,
            'defaultCombination' => null,
        ];
        $this->profileId = (new ProfileRepository())->save(new ImportProfile(null, 'Catalog assistant: writing '.uniqid(), ';', 'UTF-8', null, ImportMapping::fromJson(json_encode($profile, \JSON_THROW_ON_ERROR))))->id;

        $data = array_replace(SupplierModelDefinitionTest::example(), [
            'name' => 'Writing '.uniqid(),
            'instruction' => $instruction,
            'writing' => ['mode' => $mode->value, 'examples' => $examples],
            'profile' => $profile,
        ]);

        return $this->model = (new SupplierModelRepository())->save(SupplierModelDefinition::fromArray($data)->withProfileId($this->profileId));
    }

    /**
     * What an import of the model does for a row: the product and its title are written, the module keeps the
     * fingerprint of what the import wrote, and the sheet is announced.
     *
     * @param array<string, string> $cells
     */
    private function importRow(string $reference, array $cells, ?int $productId = null, bool $visible = false): int
    {
        $created = null === $productId;
        $title = $cells['Désignation'] ?? 'Title '.$reference;

        if ($created) {
            $productId = $this->createCategorisedProduct($reference, $visible, $title);
        } else {
            $stored = ProductI18nQuery::create()->filterById($productId)->filterByLocale('fr_FR')->findOne();
            $stored->setTitle($title)->save();
        }

        $this->dispatcher()->dispatch(new RowWrittenEvent(1, (int) $this->profileId, 2, $productId, $productId + 1000, $created, $cells + ['REF' => $reference], [
            ['field' => 'title', 'name' => null, 'locale' => 'fr_FR', 'value' => $title],
        ]));

        return $productId;
    }

    private function dispatcher(): EventDispatcherInterface
    {
        return static::getContainer()->get('event_dispatcher');
    }

    /**
     * @param list<int> $productIds
     *
     * @return \Thelia\Domain\Ai\AiResponse
     */
    private function answer(array $productIds, ?string $metaTitle = null)
    {
        return ScriptedGateway::structured(['sheets' => array_map(static fn (int $id): array => [
            'id' => $id,
            'title' => 'Written title '.$id,
            'chapo' => 'Written short description '.$id,
            'description' => '<p>Written description '.$id.'</p>',
            'meta_title' => $metaTitle ?? 'Written meta title '.$id,
            'meta_description' => 'Written meta description '.$id,
        ], $productIds)]);
    }

    /**
     * @param list<int> $productIds
     */
    private function translation(array $productIds, string $prefix = 'Titel'): \Thelia\Domain\Ai\AiResponse
    {
        return ScriptedGateway::structured(['sheets' => array_map(static fn (int $id): array => [
            'id' => $id,
            'title' => $prefix.' '.$id,
            'chapo' => 'Kurzbeschreibung '.$id,
            'description' => '<p>Beschreibung '.$id.'</p>',
            'meta_title' => 'Meta Titel '.$id,
            'meta_description' => 'Meta Beschreibung '.$id,
        ], $productIds)]);
    }

    private function runner(AiGatewayInterface $gateway, int $batch = 2, ?MonthlyCeiling $ceiling = null): WritingRunner
    {
        $output = new SheetOutput(new HtmlCleaner());
        $caller = new StructuredCaller($gateway, ceiling: $ceiling);
        $fingerprints = new FingerprintRepository();

        return new WritingRunner(
            new SupplierModelRepository(),
            new WritingRunRepository(),
            new WritingSheetRepository(),
            new SheetAuthor($caller, $output),
            new SheetTranslator($caller, $output),
            new ProductTextWriter(static::getContainer()->get(ProductFacade::class), $fingerprints),
            $output,
            new WritingCostRepository(),
            new SheetStateRepository(),
            new ShopLanguages(),
            $batch,
            $batch,
        );
    }

    private function launcher(RecordingBus $bus): WritingLauncher
    {
        $models = new SupplierModelRepository();
        $sheets = new WritingSheetRepository();

        return new WritingLauncher($models, $sheets, new WritingRunRepository(), new WritingEstimator($models, $sheets, new WritingCostRepository(), new UsagePriceReader()), new ShopLanguages(), $bus);
    }

    private function titleOf(int $productId, string $locale = 'fr_FR'): ?string
    {
        return ProductI18nQuery::create()->filterById($productId)->filterByLocale($locale)->findOne()?->getTitle();
    }
}
