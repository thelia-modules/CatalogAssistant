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

namespace CatalogAssistant\Tests\Integration\Analysis;

use CatalogAssistant\Analysis\ReviewMarkRepository;
use CatalogAssistant\Model\AnalysisSeriesQuery;
use CatalogAssistant\Model\SupplierModelQuery;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CatalogAssistant\Tests\Ai\ScriptedGateway;
use CatalogAssistant\Tests\TemporaryDirectory;
use Thelia\Test\IntegrationTestCase;

/**
 * What an analysis writes (the model, its marks, the series) is written together. A rollback cannot be seen from a
 * test that runs inside a transaction of its own: this one commits, and removes what it created.
 */
final class DepositAnalysisAtomicityTest extends IntegrationTestCase
{
    use AnalysisFixtures;
    use TemporaryDirectory {
        tearDown as private removeTemporaryDirectory;
    }

    private const NAME = 'Atomic zz';

    protected bool $useTransaction = false;

    protected function tearDown(): void
    {
        SupplierModelQuery::create()->filterByName(self::NAME)->delete();
        $this->removeTemporaryDirectory();
    }

    public function testAFailureWhileTheSeriesIsWrittenLeavesNeitherTheModelNorTheMarksChanged(): void
    {
        $data = self::acmeData();
        $data['name'] = self::NAME;
        $model = (new SupplierModelRepository())->save(SupplierModelDefinition::fromArray($data));
        $lines = [...$this->knownLines(), ...array_map(static fn (int $number): string => \sprintf('%02d-1-M;Item;ATOMIC FAMILY %02d;M;10,00', $number, $number), range(1, 25))];
        $matches = array_map(static fn (int $id): array => ['id' => $id, 'target' => 'Atomic zz > Category zz', 'alternatives' => [], 'certainty' => 0.9, 'reason' => 'Looks like it'], range(1, 25));

        try {
            // a language longer than the column of the series: the series is the last thing written
            $this->analyzer(new ScriptedGateway([self::matchesAnswer($matches)]))->analyse('Whatever', $this->deposit($lines), 'fr_FR_far_too_long');
            self::fail('The series cannot be written with this language.');
        } catch (\Propel\Runtime\Exception\PropelException) {
            self::assertCount(2, (new SupplierModelRepository())->find((int) $model->id)->dictionaries['families'], 'the answers of the overflow were not kept');
            self::assertSame([], (new ReviewMarkRepository())->forModel((int) $model->id), 'nor their marks');
            self::assertSame(0, AnalysisSeriesQuery::create()->filterBySupplierModelId($model->id)->count());
        }
    }
}
