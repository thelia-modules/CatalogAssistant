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

namespace CatalogAssistant\Tests\Unit\Recognition;

use CatalogAssistant\Recognition\DepositFile;
use CatalogAssistant\Recognition\RecognitionStatus;
use CatalogAssistant\Recognition\SupplierRecognizer;
use CatalogAssistant\Supplier\FileDefinition;
use CatalogAssistant\Supplier\FileLayout;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use PHPUnit\Framework\TestCase;

final class SupplierRecognizerTest extends TestCase
{
    /**
     * @param list<string>      $headers
     * @param list<string|null> $patterns
     */
    private function model(int $id, string $name, array $headers, array $patterns = [null]): SupplierModelDefinition
    {
        $files = [];

        foreach ($patterns as $index => $pattern) {
            $files[] = new FileDefinition('file'.$index, FileLayout::Wide, 'REF', $pattern);
        }

        return new SupplierModelDefinition($name, 1, $headers, $files, 'REF', null, ['columns' => []], ['families' => [], 'attributeValues' => [], 'units' => []], '', $id);
    }

    /**
     * @return list<string>
     */
    private function names(int $count, string $prefix = 'col'): array
    {
        return array_map(static fn (int $index): string => $prefix.$index, range(1, $count));
    }

    public function testTheSameHeadersWrittenDifferentlyScoreOne(): void
    {
        $result = (new SupplierRecognizer())->recognize(
            [$this->model(1, 'Acme', ['reference', 'designation', 'prix_achat_ht'])],
            [new DepositFile('tarif.csv', ['Référence', 'Désignation', 'Prix achat HT'])],
        );

        self::assertSame(RecognitionStatus::Recognized, $result->status);
        self::assertSame(1.0, $result->best()?->score);
        self::assertSame(1, $result->best()?->modelId);
    }

    public function testTwoCloseModelsAreAmbiguousAndBothAreOffered(): void
    {
        $twenty = $this->names(20);
        $result = (new SupplierRecognizer())->recognize(
            [$this->model(1, 'Acme', $twenty), $this->model(2, 'Acme bis', [...$twenty, 'extra'])],
            [new DepositFile('tarif.csv', $twenty)],
        );

        self::assertSame(RecognitionStatus::Ambiguous, $result->status);
        self::assertSame([1, 2], array_map(static fn ($candidate): ?int => $candidate->modelId, $result->candidates));
        self::assertEqualsWithDelta(0.952, $result->candidates[1]->score, 0.001);
        self::assertNull($result->best());
    }

    public function testTwoModelsApartByMoreThanTheGapGiveTheBestOne(): void
    {
        $ten = $this->names(10);
        $result = (new SupplierRecognizer())->recognize(
            [$this->model(1, 'Acme', $ten), $this->model(2, 'Acme bis', [...$ten, 'extra'])],
            [new DepositFile('tarif.csv', $ten)],
        );

        self::assertSame(RecognitionStatus::Recognized, $result->status);
        self::assertSame(1, $result->best()?->modelId);
    }

    public function testAModelAtHalfTheHeadersIsNotRecognised(): void
    {
        $recognizer = new SupplierRecognizer();
        $models = [$this->model(1, 'Acme', ['a', 'b', 'c', 'd'])];
        $files = [new DepositFile('tarif.csv', ['a', 'b'])];

        $result = $recognizer->recognize($models, $files);

        self::assertSame(RecognitionStatus::Unknown, $result->status);
        self::assertSame([], $result->candidates);
        self::assertSame(RecognitionStatus::Recognized, $recognizer->recognize($models, $files, 0.5)->status, 'the threshold is adjustable');
    }

    public function testTheThresholdItselfIsEnough(): void
    {
        $result = (new SupplierRecognizer())->recognize(
            [$this->model(1, 'Acme', ['a', 'b', 'c', 'd'])],
            [new DepositFile('tarif.csv', ['a', 'b', 'c', 'd', 'e'])],
        );

        self::assertSame(RecognitionStatus::Recognized, $result->status);
        self::assertSame(0.8, $result->best()?->score);
    }

    public function testADepositOfSeveralFilesNeedsEveryPatternToMatch(): void
    {
        $model = $this->model(1, 'Acme', ['reference', 'prix'], ['acme_tarif_*.xlsx', 'acme_caracteristiques_*.csv']);
        $tarif = new DepositFile('ACME_Tarif_2026.xlsx', ['Référence', 'Prix']);
        $features = new DepositFile('acme_caracteristiques_2026.csv', ['Référence', 'Caractéristique', 'Valeur']);
        $recognizer = new SupplierRecognizer();

        self::assertSame(RecognitionStatus::Recognized, $recognizer->recognize([$model], [$tarif, $features])->status);
        self::assertSame(RecognitionStatus::Unknown, $recognizer->recognize([$model], [$tarif])->status);
    }

    public function testTheFileNamePatternTellsApartTwoModelsWithTheSameHeaders(): void
    {
        $recognizer = new SupplierRecognizer();
        $result = $recognizer->recognize(
            [
                $this->model(1, 'North', ['reference', 'prix'], ['north_*.csv']),
                $this->model(2, 'South', ['reference', 'prix'], ['south_*.csv']),
            ],
            [new DepositFile('south_2026.csv', ['Référence', 'Prix'])],
        );

        self::assertSame(RecognitionStatus::Recognized, $result->status);
        self::assertSame(2, $result->best()?->modelId);
    }

    public function testAModelWithoutHeadersIsRecognisedByItsPatternsAlone(): void
    {
        $result = (new SupplierRecognizer())->recognize(
            [$this->model(1, 'Acme', [], ['acme_*.csv'])],
            [new DepositFile('acme_2026.csv', ['anything'])],
        );

        self::assertSame(RecognitionStatus::Recognized, $result->status);
    }

    public function testNoModelMeansNoRecognition(): void
    {
        self::assertSame(RecognitionStatus::Unknown, (new SupplierRecognizer())->recognize([], [new DepositFile('a.csv', ['a'])])->status);
    }
}
