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

final class HeaderLinesRecognitionTest extends TestCase
{
    private function model(int $headerLines): SupplierModelDefinition
    {
        return new SupplierModelDefinition('Acme', 1, ['ref', 'dimensions_longueur', 'dimensions_largeur', 'prix_ht'], [new FileDefinition('price', FileLayout::Wide, 'REF', null, null, null, null, null, $headerLines)], 'REF', null, ['columns' => []], ['families' => [], 'attributeValues' => [], 'units' => []], '', 1);
    }

    private function deposit(): DepositFile
    {
        return new DepositFile('tarif.csv', ['REF', 'Dimensions', 'Prix'], ['REF', 'Dimensions Longueur', 'Dimensions Largeur', 'Prix HT']);
    }

    public function testAModelOnTwoHeaderLinesIsRecognisedByTheHeadersOfTheTwoLineReading(): void
    {
        $result = (new SupplierRecognizer())->recognize([$this->model(2)], [$this->deposit()]);

        self::assertSame(RecognitionStatus::Recognized, $result->status);
        self::assertSame(1.0, $result->best()?->score);
    }

    public function testAModelOnOneHeaderLineKeepsReadingTheFirstLine(): void
    {
        $result = (new SupplierRecognizer())->recognize([$this->model(1)], [$this->deposit()]);

        self::assertSame(RecognitionStatus::Unknown, $result->status);
    }

    public function testAFileWithoutATwoLineReadingFallsBackToItsFirstLine(): void
    {
        $result = (new SupplierRecognizer())->recognize([$this->model(2)], [new DepositFile('tarif.csv', ['REF', 'Dimensions', 'Prix'])]);

        self::assertSame(RecognitionStatus::Unknown, $result->status, 'nothing to compose the names from: the first line alone does not say the model');
    }

    public function testAModelOnOneHeaderLineIsStillRecognisedByAFileThatOffersBothReadings(): void
    {
        $model = new SupplierModelDefinition('Plain', 1, ['ref', 'dimensions', 'prix'], [new FileDefinition('price', FileLayout::Wide, 'REF', null, null, null, null, null, 1)], 'REF', null, ['columns' => []], ['families' => [], 'attributeValues' => [], 'units' => []], '', 1);

        $result = (new SupplierRecognizer())->recognize([$model], [$this->deposit()]);

        self::assertSame(RecognitionStatus::Recognized, $result->status);
        self::assertSame('Plain', $result->best()?->modelName);
    }
}
