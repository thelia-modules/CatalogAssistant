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

use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CatalogAssistant\Tests\Unit\Supplier\SupplierModelDefinitionTest;
use Thelia\Test\IntegrationTestCase;

final class SupplierModelRepositoryTest extends IntegrationTestCase
{
    public function testAModelIsSavedAndFoundAgainByIdNameAndProfile(): void
    {
        $repository = new SupplierModelRepository();
        $saved = $repository->save(SupplierModelDefinition::fromArray(SupplierModelDefinitionTest::example()));

        self::assertNotNull($saved->id);
        self::assertEquals(SupplierModelDefinitionTest::example(), $saved->toArray());
        self::assertEquals($saved, $repository->find($saved->id));
        self::assertEquals($saved, $repository->findByName('Acme Distribution'));
        self::assertNull($repository->findByProfileId(999999));
    }

    public function testTheExtendedKeysSurviveASaveAndAFind(): void
    {
        $repository = new SupplierModelRepository();
        $model = SupplierModelDefinition::fromArray(SupplierModelDefinitionTest::example())->withChanges([
            'certaintyThreshold' => 0.65,
            'defaultCategory' => 'Casques > Jet',
            'categoryExclusions' => ['Promotions'],
            'writing' => ['mode' => 'translate', 'examples' => ['<p>Sample</p>']],
        ]);

        $saved = $repository->save($model);
        $found = $repository->find($saved->id);

        self::assertSame($saved->toArray(), $found->toArray());
        self::assertSame(0.65, $found->certaintyThreshold);
        self::assertSame('Casques > Jet', $found->defaultCategory);
        self::assertSame(['Promotions'], $found->categoryExclusions);
        self::assertSame('translate', $found->writing->mode->value);
        self::assertSame($model->dictionaries, $found->dictionaries);
        self::assertSame($found->toArray(), $repository->findByName('Acme Distribution')->toArray());
    }

    public function testARowWrittenBeforeTheSettingsColumnIsReadWithTheDefaults(): void
    {
        $repository = new SupplierModelRepository();
        $saved = $repository->save(SupplierModelDefinition::fromArray(SupplierModelDefinitionTest::example()));
        $row = \CatalogAssistant\Model\SupplierModelQuery::create()->findPk($saved->id);
        $row->setSettings(null)->save();

        $found = $repository->find($saved->id);

        self::assertSame(0.8, $found->certaintyThreshold);
        self::assertNull($found->defaultCategory);
        self::assertSame([], $found->categoryExclusions);
        self::assertSame('rewrite', $found->writing->mode->value);
    }

    public function testSavingAgainUnderTheSameIdUpdatesTheModelAndKeepsItsLinkToAProfile(): void
    {
        $repository = new SupplierModelRepository();
        $saved = $repository->save(SupplierModelDefinition::fromArray(SupplierModelDefinitionTest::example()));

        $linked = $repository->save($saved->withProfileId(null));
        self::assertNull($repository->find($linked->id)->profileId);

        $data = SupplierModelDefinitionTest::example();
        $data['version'] = 2;
        $data['instruction'] = 'Write in Spanish.';
        $updated = $repository->save(SupplierModelDefinition::fromArray($data, $saved->id));

        self::assertSame($saved->id, $updated->id);
        self::assertSame(2, $repository->find($saved->id)->version);
        self::assertSame('Write in Spanish.', $repository->find($saved->id)->instruction);
        self::assertCount(1, array_filter($repository->all(), static fn (SupplierModelDefinition $model): bool => $model->id === $saved->id));
    }

    public function testTheFilePatternsAreStoredForAQuickLookup(): void
    {
        $repository = new SupplierModelRepository();
        $saved = $repository->save(SupplierModelDefinition::fromArray(SupplierModelDefinitionTest::example()));

        $row = \CatalogAssistant\Model\SupplierModelQuery::create()->findPk($saved->id);

        self::assertSame('["acme_tarif_*.xlsx","acme_caracteristiques_*.csv"]', $row->getFilePatterns());
        self::assertSame('["reference","designation","famille","marque","prix_achat_ht","stock","poids_g","ean","taille"]', $row->getHeaders());
    }
}
