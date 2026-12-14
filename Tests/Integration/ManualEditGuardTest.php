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

namespace CatalogAssistant\Tests\Integration;

use CatalogAssistant\Event\ProductSheetWrittenEvent;
use CatalogAssistant\Fingerprint\FingerprintOrigin;
use CatalogAssistant\Fingerprint\FingerprintRepository;
use CatalogAssistant\Listener\ManualEditGuard;
use CatalogAssistant\Model\FingerprintQuery;
use CatalogAssistant\Sheet\SheetStateRepository;
use CatalogAssistant\Sheet\SheetStatus;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CatalogAssistant\Tests\Unit\Supplier\SupplierModelDefinitionTest;
use CatalogAssistant\Writing\SheetSource;
use CatalogAssistant\Writing\WritingSheetRepository;
use CsvImporter\Event\FieldWriteEvent;
use CsvImporter\Event\RowWrittenEvent;
use CsvImporter\Import\ImportMode;
use CsvImporter\Job\ImportJobRepository;
use CsvImporter\Mapping\ImportMapping;
use CsvImporter\Profile\ImportProfile;
use CsvImporter\Profile\ProfileRepository;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Model\Lang;
use Thelia\Model\LangQuery;
use Thelia\Model\Map\ProductTableMap;
use Thelia\Model\ProductQuery;
use Thelia\Test\IntegrationTestCase;

final class ManualEditGuardTest extends IntegrationTestCase
{
    use CreatesProducts;

    private ?int $linkedProfileId = null;
    private ?int $linkedJobId = null;

    protected function setUp(): void
    {
        parent::setUp();
        LangQuery::create()->update(['ByDefault' => 0]);
        LangQuery::create()->filterByLocale('fr_FR')->update(['ByDefault' => 1, 'Active' => 1]);
        Lang::resetDefaultLanguageCache();
        Lang::resetActiveLangsCache();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        Lang::resetDefaultLanguageCache();
        Lang::resetActiveLangsCache();
    }

    /**
     * A profile that belongs to a supplier model, and a job that runs it.
     */
    private function linkedProfile(): int
    {
        if (null === $this->linkedProfileId) {
            $this->linkedProfileId = $this->profile('Catalog assistant: guard');
            (new SupplierModelRepository())->save(SupplierModelDefinition::fromArray(SupplierModelDefinitionTest::example())->withProfileId($this->linkedProfileId));
        }

        return $this->linkedProfileId;
    }

    private function profile(string $name): int
    {
        return (new ProfileRepository())->save(new ImportProfile(null, $name, ';', 'UTF-8', null, ImportMapping::fromJson('{"REF":{"field":"reference"}}')))->id;
    }

    private function job(int $profileId): int
    {
        return (new ImportJobRepository())->create($profileId, 'a.csv', 'a.csv', ImportMode::CreateOrUpdate, false, null)->getId();
    }

    private function linkedJob(): int
    {
        return $this->linkedJobId ??= $this->job($this->linkedProfile());
    }

    private function dispatcher(): EventDispatcherInterface
    {
        return static::getContainer()->get('event_dispatcher');
    }

    /**
     * @param list<array{field: string, name: ?string, locale: ?string, value: ?string}> $fields
     */
    private function rowWritten(int $productId, array $fields, bool $created = true, ?int $profileId = null, array $cells = []): void
    {
        $this->dispatcher()->dispatch(new RowWrittenEvent(1, $profileId ?? $this->linkedProfile(), 2, $productId, $productId + 1000, $created, $cells, $fields));
    }

    private function fieldWrite(int $productId, string $field, ?string $name, ?string $locale, ?string $stored, ?string $new, bool $dryRun = false, ?int $jobId = null): FieldWriteEvent
    {
        $event = new FieldWriteEvent($jobId ?? $this->linkedJob(), 2, $dryRun, $productId, null, $field, $name, $locale, $stored, $new);
        $this->dispatcher()->dispatch($event);

        return $event;
    }

    private function title(string $value, string $locale = 'fr_FR'): array
    {
        return ['field' => 'title', 'name' => null, 'locale' => $locale, 'value' => $value];
    }

    public function testAFingerprintIsKeptForEachGuardedFieldTheRowWrote(): void
    {
        $product = $this->createProduct('GUARD-1');

        $this->rowWritten($product, [
            $this->title('Casque jet'),
            ['field' => 'feature', 'name' => 'Couleur', 'locale' => 'fr_FR', 'value' => 'Noir'],
            ['field' => 'category', 'name' => null, 'locale' => null, 'value' => 'Casques > Jet'],
            ['field' => 'price', 'name' => null, 'locale' => null, 'value' => '72.90'],
        ]);

        self::assertSame(3, FingerprintQuery::create()->filterByProductId($product)->count(), 'the price is not guarded');
        self::assertSame(hash('sha256', 'Noir'), FingerprintQuery::create()->filterByProductId($product)->filterByField('feature')->filterByName('Couleur')->findOne()->getFingerprint());
    }

    public function testAValueRetouchedByHandSinceTheImportIsRefusedAndTheReasonIsGiven(): void
    {
        $product = $this->createProduct('GUARD-2');
        $this->rowWritten($product, [$this->title('Casque jet')]);

        $event = $this->fieldWrite($product, 'title', null, 'fr_FR', 'Casque jet retouché', 'Casque jet 2');

        self::assertTrue($event->isRefused());
        self::assertSame('manually edited', $event->refusalReason());
    }

    public function testAValueStillEqualToWhatTheImportWroteIsAccepted(): void
    {
        $product = $this->createProduct('GUARD-3');
        $this->rowWritten($product, [$this->title('Casque jet')]);

        self::assertFalse($this->fieldWrite($product, 'title', null, 'fr_FR', 'Casque jet', 'Casque jet 2')->isRefused());
    }

    public function testAFieldTheModuleNeverWroteIsAccepted(): void
    {
        $product = $this->createProduct('GUARD-4');
        $this->rowWritten($product, [$this->title('Casque jet')]);

        self::assertFalse($this->fieldWrite($product, 'chapo', null, 'fr_FR', 'Edited by hand', 'New')->isRefused(), 'no fingerprint for the chapo');
        self::assertFalse($this->fieldWrite($product, 'title', null, 'en_US', 'Edited by hand', 'New')->isRefused(), 'no fingerprint for this language');
        self::assertFalse($this->fieldWrite($this->createProduct('GUARD-4B'), 'title', null, 'fr_FR', 'Edited by hand', 'New')->isRefused(), 'no fingerprint for this product');
    }

    private function assistantWrites(int $product, string $field, string $locale, string $text): void
    {
        (new FingerprintRepository())->record($product, null, $field, null, $locale, $text, FingerprintOrigin::Writing);
    }

    public function testATextTheAssistantWroteIsRefusedToTheImportWithAReasonThatSaysSo(): void
    {
        $product = $this->createProduct('GUARD-AI-1');
        $this->rowWritten($product, [$this->title('Casque jet')]);
        $this->assistantWrites($product, 'title', 'fr_FR', 'Written title');

        $event = $this->fieldWrite($product, 'title', null, 'fr_FR', 'Written title', 'Casque jet');

        self::assertTrue($event->isRefused());
        self::assertSame(ManualEditGuard::WRITTEN_BY_THE_ASSISTANT, $event->refusalReason());
        self::assertSame('written by the assistant', $event->refusalReason());
        self::assertFalse($this->fieldWrite($product, 'chapo', null, 'fr_FR', 'Anything', 'New')->isRefused(), 'a field the assistant did not write follows the file');
    }

    public function testATextTheAssistantWroteThenSomeoneEditedIsStillReportedAsEditedByHand(): void
    {
        $product = $this->createProduct('GUARD-AI-2');
        $this->assistantWrites($product, 'description', 'fr_FR', '<p>Written</p>');

        self::assertSame('manually edited', $this->fieldWrite($product, 'description', null, 'fr_FR', '<p>Retouched</p>', '<p>File</p>')->refusalReason());
    }

    public function testAnImportThatWritesAFieldAgainTakesItBackFromTheAssistantOnlyThroughAFreshRecord(): void
    {
        $product = $this->createProduct('GUARD-AI-3');
        $this->assistantWrites($product, 'title', 'fr_FR', 'Written title');
        $fingerprints = new FingerprintRepository();

        self::assertSame(FingerprintOrigin::Writing, $fingerprints->originOf($product, null, 'title', null, 'fr_FR'));

        $this->rowWritten($product, [$this->title('File title')], false);

        self::assertSame(FingerprintOrigin::Import, $fingerprints->originOf($product, null, 'title', null, 'fr_FR'));
        self::assertFalse($this->fieldWrite($product, 'title', null, 'fr_FR', 'File title', 'File title 2')->isRefused());
    }

    public function testARefusedTextOfTheFileThatChangedMakesTheSheetWaitForANewWritingOnlyOnce(): void
    {
        $product = $this->createProduct('GUARD-AI-4');
        $modelId = (new SupplierModelRepository())->findByProfileId($this->linkedProfile())->id;
        $sheets = new WritingSheetRepository();
        $this->rowWritten($product, [$this->title('Casque jet')]);
        $sheets->capture($product, $modelId, $product + 1000, ['Désignation' => 'Casque jet'], ['title' => 'Casque jet'], true);
        $this->assistantWrites($product, 'title', 'fr_FR', 'Written title');
        $sheets->markWritten($product, $sheets->find($product)->getSourceFingerprint());

        self::assertTrue($this->fieldWrite($product, 'title', null, 'fr_FR', 'Written title', 'Casque jet')->isRefused());
        self::assertSame([], $sheets->waitingFor($modelId), 'the file says what it said');

        self::assertTrue($this->fieldWrite($product, 'title', null, 'fr_FR', 'Written title', 'Casque jet new', true)->isRefused());
        self::assertSame([], $sheets->waitingFor($modelId), 'a simulation changes nothing');

        self::assertTrue($this->fieldWrite($product, 'title', null, 'fr_FR', 'Written title', 'Casque jet new')->isRefused());
        self::assertSame([$product], $sheets->waitingFor($modelId), 'the file says something else now');
        self::assertSame('Casque jet new', SheetSource::fromJson($sheets->find($product)->getSource())->texts['title']);
        self::assertSame('Casque jet new', SheetSource::fromJson($sheets->find($product)->getSource())->rows[$product + 1000]['Désignation']);

        $sheets->markWritten($product, $sheets->find($product)->getSourceFingerprint());
        $this->fieldWrite($product, 'title', null, 'fr_FR', 'Written title', 'Casque jet new');
        self::assertSame([], $sheets->waitingFor($modelId), 'the same file twice asks for nothing');

        // an announce of the row keeps the cell as the file spells it, with its double space: the cleaned text of the
        // next refusal must not take the sheet for a changed one every time
        $sheets->capture($product, $modelId, $product + 1000, ['Désignation' => 'Casque  jet new'], ['title' => 'Casque  jet new'], false);
        $sheets->markWritten($product, $sheets->find($product)->getSourceFingerprint());
        $this->fieldWrite($product, 'title', null, 'fr_FR', 'Written title', 'Casque jet new');
        self::assertSame([], $sheets->waitingFor($modelId), 'a file that did not change is not a change, whatever the spelling of the cell');
    }

    public function testATextOfTheFileInAnotherLanguageThatChangedDoesNotPutTheSheetBackInTheQueueWhileTheDefaultTextStays(): void
    {
        $product = $this->createProduct('GUARD-AI-4B');
        $modelId = (new SupplierModelRepository())->findByProfileId($this->linkedProfile())->id;
        $sheets = new WritingSheetRepository();
        $fingerprints = new FingerprintRepository();
        $this->rowWritten($product, [$this->title('Casque jet'), $this->title('Jethelm', 'de_DE')]);
        $sheets->capture($product, $modelId, $product + 1000, ['Désignation' => 'Casque jet'], ['title' => 'Casque jet'], true);
        $this->assistantWrites($product, 'title', 'de_DE', 'Jet-Helm');
        $sheets->markWritten($product, $sheets->find($product)->getSourceFingerprint());

        $event = $this->fieldWrite($product, 'title', null, 'de_DE', 'Jet-Helm', 'Jethelm neu');

        self::assertSame(ManualEditGuard::WRITTEN_BY_THE_ASSISTANT, $event->refusalReason(), 'the translation of the assistant is kept');
        self::assertSame([], $sheets->waitingFor($modelId), 'the translation follows the text in the default language: only that one asks for a new writing');
        self::assertTrue(hash_equals($fingerprints->hashOf('Jethelm neu'), (string) $fingerprints->sourceOf($product, null, 'title', null, 'de_DE')), 'the new text of the file is noted, so that it is refused once');
        self::assertSame('Casque jet', SheetSource::fromJson($sheets->find($product)->getSource())->texts['title']);
    }

    public function testEachFeatureAndEachLanguageHasItsOwnFingerprint(): void
    {
        $product = $this->createProduct('GUARD-5');
        $this->rowWritten($product, [
            ['field' => 'feature', 'name' => 'Couleur', 'locale' => 'fr_FR', 'value' => 'Noir'],
            ['field' => 'feature', 'name' => 'Matière', 'locale' => 'fr_FR', 'value' => 'Cuir'],
            $this->title('Casque'),
            $this->title('Helmet', 'en_US'),
        ]);

        self::assertTrue($this->fieldWrite($product, 'feature', 'Couleur', 'fr_FR', 'Gris', 'Rouge')->isRefused());
        self::assertFalse($this->fieldWrite($product, 'feature', 'Matière', 'fr_FR', 'Cuir', 'Tissu')->isRefused());
        self::assertFalse($this->fieldWrite($product, 'title', null, 'en_US', 'Helmet', 'Lid')->isRefused());
        self::assertTrue($this->fieldWrite($product, 'title', null, 'en_US', 'Hat', 'Lid')->isRefused());
    }

    public function testWritingAgainReplacesTheFingerprintInsteadOfAddingOne(): void
    {
        $product = $this->createProduct('GUARD-6');
        $this->rowWritten($product, [$this->title('First')]);
        $this->rowWritten($product, [$this->title('Second')], false);

        self::assertSame(1, FingerprintQuery::create()->filterByProductId($product)->count());
        self::assertFalse($this->fieldWrite($product, 'title', null, 'fr_FR', 'Second', 'Third')->isRefused());
        self::assertTrue($this->fieldWrite($product, 'title', null, 'fr_FR', 'First', 'Third')->isRefused());
    }

    public function testASimulationRefusesLikeARealRunAndWritesNothing(): void
    {
        $product = $this->createProduct('GUARD-7');
        $this->rowWritten($product, [$this->title('Casque jet')]);
        $before = FingerprintQuery::create()->count();

        $refused = $this->fieldWrite($product, 'title', null, 'fr_FR', 'Retouché', 'Nouveau', true);
        $accepted = $this->fieldWrite($product, 'chapo', null, 'fr_FR', 'Retouché', 'Nouveau', true);

        self::assertTrue($refused->isRefused());
        self::assertFalse($accepted->isRefused());
        self::assertSame($before, FingerprintQuery::create()->count());
    }

    public function testOnlyTheGuardedFieldsAreProtectedWhateverFingerprintExists(): void
    {
        $product = $this->createProduct('GUARD-12');
        (new FingerprintRepository())->record($product, null, 'price', null, null, '10.00');

        self::assertFalse($this->fieldWrite($product, 'price', null, null, '12.00', '11.00')->isRefused());
    }

    public function testAnEmptyStoredValueIsComparedAsEmpty(): void
    {
        $product = $this->createProduct('GUARD-8');
        $this->rowWritten($product, [$this->title('')]);

        self::assertFalse($this->fieldWrite($product, 'title', null, 'fr_FR', null, 'New')->isRefused());
        self::assertTrue($this->fieldWrite($product, 'title', null, 'fr_FR', 'Typed', 'New')->isRefused());
    }

    public function testACreatedProductSheetIsImportedAndAnUpdateLeavesTheStateAlone(): void
    {
        $sheets = new SheetStateRepository();
        $created = $this->createProduct('GUARD-9');
        $existing = $this->createProduct('GUARD-9B');

        $this->rowWritten($created, [], true);
        self::assertSame(SheetStatus::Imported, $sheets->statusOf($created));

        $sheets->set($created, SheetStatus::Online);
        $this->rowWritten($created, [], false);
        self::assertSame(SheetStatus::Online, $sheets->statusOf($created), 'a sheet online stays online');

        $this->rowWritten($existing, [], false);
        self::assertNull($sheets->statusOf($existing), 'an update does not invent a state');
    }

    public function testTheProjectIsToldWhenASheetIsWrittenWithItsRowAndItsSupplierModel(): void
    {
        $product = $this->createProduct('GUARD-10');
        $profile = $this->linkedProfile();
        $heard = [];
        $this->dispatcher()->addListener(ProductSheetWrittenEvent::class, static function (ProductSheetWrittenEvent $event) use (&$heard): void {
            $heard[] = $event;
        });

        $this->rowWritten($product, [], true, $profile, ['REF' => '06015162']);
        $this->rowWritten($product, [], false, $profile, ['REF' => 'DS393701']);

        self::assertCount(2, $heard);
        self::assertSame($product, $heard[0]->productId);
        self::assertSame($product + 1000, $heard[0]->productSaleElementsId);
        self::assertTrue($heard[0]->created);
        self::assertSame(['REF' => '06015162'], $heard[0]->cells);
        self::assertSame((new SupplierModelRepository())->findByProfileId($profile)->id, $heard[0]->supplierModelId);
        self::assertFalse($heard[1]->created);
    }

    public function testAnImportOfAProfileThatBelongsToNoModelIsNoneOfTheModulesBusiness(): void
    {
        $product = $this->createProduct('GUARD-13', true);
        $manual = $this->profile('Manual profile');
        $manualJob = $this->job($manual);
        $linkedProduct = $this->createProduct('GUARD-13B');
        $this->rowWritten($linkedProduct, [$this->title('Casque jet')]);
        $heard = [];
        $this->dispatcher()->addListener(ProductSheetWrittenEvent::class, static function (ProductSheetWrittenEvent $event) use (&$heard): void {
            $heard[] = $event;
        });

        $this->rowWritten($product, [$this->title('Casque jet')], true, $manual);

        self::assertSame([], $heard, 'no event for the project');
        self::assertSame(0, FingerprintQuery::create()->filterByProductId($product)->count(), 'no fingerprint');
        self::assertNull((new SheetStateRepository())->statusOf($product), 'no state');
        self::assertSame(1, ProductQuery::create()->findPk($product)->getVisible(), 'the sheet stays online');

        $fingerprints = new FingerprintRepository();
        $fingerprints->record($product, null, 'title', null, 'fr_FR', 'Casque jet');
        self::assertFalse($this->fieldWrite($product, 'title', null, 'fr_FR', 'Retouché', 'Nouveau', false, $manualJob)->isRefused(), 'a manual import overwrites freely');
        self::assertTrue($this->fieldWrite($product, 'title', null, 'fr_FR', 'Retouché', 'Nouveau')->isRefused(), 'the same value is guarded for a model import');
    }

    public function testAProfileLinkedToAModelAfterAFirstRunIsTakenIntoAccountByTheNextRunOfTheSameProcess(): void
    {
        $product = $this->createProduct('GUARD-N2');
        $profile = $this->profile('Linked later');
        $firstJob = $this->job($profile);
        (new FingerprintRepository())->record($product, null, 'title', null, 'fr_FR', 'Casque jet');

        self::assertFalse($this->fieldWrite($product, 'title', null, 'fr_FR', 'Retouché', 'Nouveau', false, $firstJob)->isRefused(), 'no model yet');
        $this->dispatcher()->dispatch(new RowWrittenEvent($firstJob, $profile, 2, $product, $product + 1000, false, [], [$this->title('Casque jet')]));

        (new SupplierModelRepository())->save(SupplierModelDefinition::fromArray(SupplierModelDefinitionTest::example())->withProfileId($profile));
        $secondJob = $this->job($profile);

        self::assertTrue($this->fieldWrite($product, 'title', null, 'fr_FR', 'Retouché', 'Nouveau', false, $secondJob)->isRefused(), 'the model is seen by the next run');

        $other = $this->createProduct('GUARD-N2B');
        $this->dispatcher()->dispatch(new RowWrittenEvent($secondJob, $profile, 2, $other, $other + 1000, false, [], [$this->title('Casque jet')]));
        self::assertSame(1, FingerprintQuery::create()->filterByProductId($other)->count(), 'the row of the next run is guarded too');
    }

    public function testASheetCreatedByAnImportOfAModelIsTakenOfflineAndAnExistingOneIsNotTouched(): void
    {
        $created = $this->createProduct('GUARD-14', true);
        $existing = $this->createProduct('GUARD-14B', true);

        $this->rowWritten($created, [], true);
        $this->rowWritten($existing, [], false);

        ProductTableMap::clearInstancePool();
        self::assertSame(0, ProductQuery::create()->findPk($created)->getVisible());
        self::assertSame(1, ProductQuery::create()->findPk($existing)->getVisible());
    }

    public function testASubscriberOfTheProjectThatRaisesLeavesNeitherFingerprintNorStateNorOfflineSheet(): void
    {
        $product = $this->createProduct('GUARD-15', true);
        $this->dispatcher()->addListener(ProductSheetWrittenEvent::class, static function (): void {
            throw new \RuntimeException('The project refuses the sheet');
        });

        try {
            $this->rowWritten($product, [$this->title('Casque jet')]);
            self::fail('The error of the subscriber is not swallowed');
        } catch (\RuntimeException $failure) {
            self::assertSame('The project refuses the sheet', $failure->getMessage());
        }

        self::assertSame(0, FingerprintQuery::create()->filterByProductId($product)->count());
        self::assertNull((new SheetStateRepository())->statusOf($product));
        ProductTableMap::clearInstancePool();
        self::assertSame(1, ProductQuery::create()->findPk($product)->getVisible());
    }

    public function testTheFingerprintsGoWithTheirProduct(): void
    {
        $product = $this->createProduct('GUARD-11');
        $this->rowWritten($product, [$this->title('Casque jet')]);

        ProductQuery::create()->filterById($product)->delete();

        self::assertSame(0, FingerprintQuery::create()->filterByProductId($product)->count());
        self::assertNull((new SheetStateRepository())->statusOf($product));
    }
}
