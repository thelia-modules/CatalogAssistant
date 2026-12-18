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

use CatalogAssistant\Analysis\FileAnalyzer;
use Thelia\Domain\Ai\Service\AiUsageRegister;
use Thelia\Test\IntegrationTestCase;

/**
 * The register of the AI usages of the shop shows the purpose of the usages of the module in the language asked.
 */
final class AiUsageRegisterTest extends IntegrationTestCase
{
    private function purposeOf(string $locale): string
    {
        foreach ($this->getService(AiUsageRegister::class)->rows($locale) as $row) {
            if (FileAnalyzer::USAGE === $row['id']) {
                return $row['purpose'];
            }
        }

        self::fail('the usage is not in the register');
    }

    public function testThePurposeOfAUsageIsTranslatedByTheCatalogOfTheModule(): void
    {
        self::assertStringStartsWith('Lit les fichiers d\'un fournisseur inconnu', $this->purposeOf('fr_FR'));
        self::assertStringStartsWith('Reads the files of an unknown supplier', $this->purposeOf('en_US'));
    }
}
