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

use CatalogAssistant\Event\ProductSheetWrittenEvent;
use CatalogAssistant\Model\WritingSheetQuery;
use CatalogAssistant\Writing\SheetSource;
use CatalogAssistant\Writing\WritingSheetRepository;
use Thelia\Test\IntegrationTestCase;

final class SheetCaptureTest extends IntegrationTestCase
{
    use WritingFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useFrenchAndGerman();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $this->forgetTheLanguages();
    }

    /**
     * @param array<string, string> $cells
     */
    private function announce(int $productId, array $cells, bool $created = false, int $combination = 1, ?int $modelId = null): void
    {
        $this->dispatcher()->dispatch(new ProductSheetWrittenEvent($productId, $combination, $created, $cells, $modelId ?? $this->model->id));
    }

    private function sheetOf(int $productId): \CatalogAssistant\Model\WritingSheet
    {
        return WritingSheetQuery::create()->findOneByProductId($productId);
    }

    public function testTheTextsOfTheFileAreTakenFromTheMappedColumnsInTheDefaultLanguage(): void
    {
        $this->supplierModel();
        $a = $this->importRow('A', ['Désignation' => 'Casque jet', 'Description' => '<p>Calotte ABS</p>', 'Prix' => '72,90', 'Taille' => 'M', 'Autre' => 'valeur']);

        $source = SheetSource::fromJson($this->sheetOf($a)->getSource());

        self::assertSame(['description' => '<p>Calotte ABS</p>', 'title' => 'Casque jet'], $source->texts);
        self::assertSame(['Description' => '<p>Calotte ABS</p>', 'Désignation' => 'Casque jet', 'Taille' => 'M'], $source->rows[$a + 1000], 'the price, the reference and the column the profile does not map are not kept: they never change a text');
    }

    public function testTheWeightIsGivenToTheAiInKilogramsUnderOneNameWhateverTheHeaderOfTheFileSays(): void
    {
        $this->supplierModel();
        $a = $this->importRow('A', ['Désignation' => 'Casque jet', 'Poids (g)' => '0.512']);

        $source = SheetSource::fromJson($this->sheetOf($a)->getSource());

        self::assertSame('0.512', $source->rows[$a + 1000]['Weight (kg)']);
        self::assertArrayNotHasKey('Poids (g)', $source->rows[$a + 1000], 'the header of the file gives a unit the stored value no longer has');
        self::assertStringContainsString('Weight (kg): 0.512', $source->content($a)->content);
    }

    public function testAColumnTheProfileDoesNotMapThatChangesDoesNotAskForNewTexts(): void
    {
        $model = $this->supplierModel();
        $a = $this->importRow('A', ['Désignation' => 'Casque', 'Taille' => 'M', 'Date MAJ' => '2026-01-01']);
        $repository = new WritingSheetRepository();
        $repository->markWritten($a, $this->sheetOf($a)->getSourceFingerprint());

        $this->announce($a, ['Désignation' => 'Casque', 'Taille' => 'M', 'Date MAJ' => '2026-02-01', 'Stock fournisseur' => '12'], false, $a + 1000);

        self::assertSame([], $repository->waitingFor($model->id), 'a date of update that the profile does not map writes nothing again');

        $this->announce($a, ['Désignation' => 'Casque', 'Taille' => 'L', 'Date MAJ' => '2026-03-01'], false, $a + 1000);

        self::assertSame([$a], $repository->waitingFor($model->id), 'a mapped column that changes does');
    }

    public function testAPriceOrAStockThatChangesDoesNotAskForNewTexts(): void
    {
        $model = $this->supplierModel();
        $a = $this->importRow('A', ['Désignation' => 'Casque', 'Prix' => '10', 'Taille' => 'M']);
        $repository = new WritingSheetRepository();
        $repository->markWritten($a, $this->sheetOf($a)->getSourceFingerprint());

        $this->announce($a, ['Désignation' => 'Casque', 'Prix' => '12', 'Taille' => 'M', 'REF' => 'A'], false, $a + 1000);
        self::assertSame([], $repository->waitingFor($model->id));

        $this->announce($a, ['Désignation' => 'Casque', 'Prix' => '12', 'Taille' => 'L', 'REF' => 'A'], false, $a + 1000);
        self::assertSame([$a], $repository->waitingFor($model->id));
    }

    public function testTheRowsOfAProductAreGatheredAndEachOneCountsInTheDataOfTheSheet(): void
    {
        $model = $this->supplierModel();
        $a = $this->importRow('A', ['Désignation' => 'Casque', 'Taille' => 'M']);
        $repository = new WritingSheetRepository();

        $this->announce($a, ['Désignation' => 'Casque', 'Taille' => 'L'], false, $a + 2000);
        $source = SheetSource::fromJson($this->sheetOf($a)->getSource());

        self::assertCount(2, $source->rows);
        self::assertStringContainsString('Taille: M | L', $source->content($a, SheetSource::attributeHeadersOf($model->profile), SheetSource::labelsOf($model->profile))->content);
        self::assertSame(1, WritingSheetQuery::create()->filterByProductId($a)->count());

        $repository->markWritten($a, $this->sheetOf($a)->getSourceFingerprint());
        $this->announce($a, ['Désignation' => 'Casque', 'Taille' => 'XL'], false, $a + 2000);
        self::assertSame([$a], $repository->waitingFor($model->id));
    }

    public function testTheSameRowAnnouncedAgainChangesNothing(): void
    {
        $this->supplierModel();
        $a = $this->importRow('A', ['Désignation' => 'Casque', 'Taille' => 'M']);
        $fingerprint = $this->sheetOf($a)->getSourceFingerprint();

        $this->importRow('A', ['Désignation' => 'Casque', 'Taille' => 'M'], $a);

        self::assertSame($fingerprint, $this->sheetOf($a)->getSourceFingerprint());
    }

    public function testAnEventOfNoModelOrOfAnUnknownModelIsLeftAlone(): void
    {
        $this->supplierModel();
        $a = $this->importRow('A', ['Désignation' => 'Casque']);
        $other = $this->importRow('B', ['Désignation' => 'Casque']);

        $this->dispatcher()->dispatch(new ProductSheetWrittenEvent($other, 1, true, ['Désignation' => 'Casque'], null));
        $this->dispatcher()->dispatch(new ProductSheetWrittenEvent($other, 1, true, ['Désignation' => 'Casque'], 999999));

        self::assertNotNull($this->sheetOf($a));
        self::assertSame(2, WritingSheetQuery::create()->count());
    }

    public function testATextColumnOfAnotherLanguageIsNotTheSourceOfTheDefaultLanguage(): void
    {
        $this->supplierModel();
        $a = $this->importRow('A', ['Titel' => 'Helm', 'Désignation' => 'Casque']);

        self::assertSame(['title' => 'Casque'], SheetSource::fromJson($this->sheetOf($a)->getSource())->texts);
    }

    public function testOnlyTheSheetsOfTheModelWaitForIt(): void
    {
        $first = $this->supplierModel();
        $a = $this->importRow('A', ['Désignation' => 'Casque']);
        $second = $this->supplierModel();
        $b = $this->importRow('B', ['Désignation' => 'Gants']);
        $repository = new WritingSheetRepository();

        self::assertSame([$a], $repository->waitingFor($first->id));
        self::assertSame([$b], $repository->waitingFor($second->id));
    }

    public function testTheRowsOfOneProductAreCappedAndTheKnownOnesStayUpToDate(): void
    {
        $this->supplierModel();
        $a = $this->importRow('A', ['Désignation' => 'Casque', 'Taille' => 'M']);

        for ($combination = 1; $combination <= 205; ++$combination) {
            $this->announce($a, ['Désignation' => 'Casque', 'Taille' => 'T'.$combination], false, $a + 5000 + $combination);
        }

        $source = SheetSource::fromJson($this->sheetOf($a)->getSource());
        self::assertCount(WritingSheetRepository::MAXIMUM_ROWS, $source->rows);

        $this->announce($a, ['Désignation' => 'Casque', 'Taille' => 'Changed'], false, $a + 1000);
        self::assertSame('Changed', SheetSource::fromJson($this->sheetOf($a)->getSource())->rows[$a + 1000]['Taille']);
    }
}
