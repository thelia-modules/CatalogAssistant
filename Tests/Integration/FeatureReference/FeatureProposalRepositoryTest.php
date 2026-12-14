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

use CatalogAssistant\FeatureReference\FeatureProposal;
use CatalogAssistant\FeatureReference\FeatureProposalRepository;
use CatalogAssistant\FeatureReference\InvalidFeatureProposal;
use CatalogAssistant\FeatureReference\StoredFeatureProposal;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CatalogAssistant\Tests\Unit\FeatureReference\FeatureFixtures;
use Thelia\Test\IntegrationTestCase;

final class FeatureProposalRepositoryTest extends IntegrationTestCase
{
    use FeatureFixtures;

    private function proposal(string $name = 'Couleur'): FeatureProposal
    {
        return new FeatureProposal(['fr_FR'], ['Color' => self::entry(true, ['fr_FR' => $name], ['Black' => ['fr_FR' => 'Noir']])], ['Color' => ['certainty' => 0.9, 'reason' => 'Useful.']], ['Color' => ['Black|White']], ['Color'], [], [], '0.003000', 2);
    }

    private function modelId(): int
    {
        return (new SupplierModelRepository())->save(self::model())->id;
    }

    public function testAProposalWaitsForItsValidationAndIsReadBackAsItWas(): void
    {
        $repository = new FeatureProposalRepository();
        $modelId = $this->modelId();

        $stored = $repository->save($modelId, $this->proposal());

        self::assertSame(StoredFeatureProposal::PENDING, $stored->status);
        self::assertEquals($this->proposal(), $repository->find($stored->id)->proposal);
        self::assertSame($stored->id, $repository->pendingFor($modelId)->id);
        self::assertNull($repository->pendingFor($modelId + 1000));
    }

    public function testANewProposalReplacesThePendingOneOfTheModel(): void
    {
        $repository = new FeatureProposalRepository();
        $modelId = $this->modelId();

        $first = $repository->save($modelId, $this->proposal('First'));
        $second = $repository->save($modelId, $this->proposal('Second'));

        self::assertSame($second->id, $repository->pendingFor($modelId)->id);
        self::assertSame(StoredFeatureProposal::DISCARDED, $repository->find($first->id)->status);
    }

    public function testTheMerchantCanCorrectAPendingProposalAndAnAppliedOneIsFinal(): void
    {
        $repository = new FeatureProposalRepository();
        $stored = $repository->save($this->modelId(), $this->proposal());

        $repository->replace($stored->id, $this->proposal('Teinte'));
        self::assertSame('Teinte', $repository->find($stored->id)->proposal->entries['Color']['names']['fr_FR']);

        $repository->markApplied($stored->id);
        self::assertSame(StoredFeatureProposal::APPLIED, $repository->find($stored->id)->status);
        self::assertNull($repository->pendingFor($stored->supplierModelId));

        $this->expectException(InvalidFeatureProposal::class);
        $repository->replace($stored->id, $this->proposal('Late'));
    }

    public function testADiscardedProposalCannotBeAppliedOrDiscardedAgain(): void
    {
        $repository = new FeatureProposalRepository();
        $stored = $repository->save($this->modelId(), $this->proposal());
        $repository->discard($stored->id);

        $this->expectException(InvalidFeatureProposal::class);
        $repository->discard($stored->id);
    }
}
