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

namespace CatalogAssistant\Tests\Integration\Absence;

use CatalogAssistant\Absence\FileListRepository;
use CatalogAssistant\Absence\FileReferenceCollector;
use CatalogAssistant\Deposit\Deposit;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CatalogAssistant\Tests\Integration\Deposit\DepositTestCase;
use CatalogAssistant\Tests\Unit\Supplier\SupplierModelDefinitionTest;
use CsvImporter\Mapping\ImportMapping;
use Propel\Runtime\Propel;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class FileReferenceCollectorTest extends DepositTestCase
{
    private function model(): SupplierModelDefinition
    {
        $data = SupplierModelDefinitionTest::example();
        $data['name'] = 'Acme tabs '.bin2hex(random_bytes(3));

        return (new SupplierModelRepository())->save(SupplierModelDefinition::fromArray($data));
    }

    /**
     * @param list<UploadedFile> $files
     *
     * @return array{references: list<string>, unreadable: int}
     */
    private function collected(array $files): array
    {
        $model = $this->model();
        $deposit = $this->store()->store($files, $model->id, null, null);
        \assert($deposit instanceof Deposit);
        $workFile = $this->writeFile('work.csv', "REF;REF_PARENT\nAA-1-S;AA-1\n");
        $mapping = ImportMapping::fromJson((string) json_encode($model->profile));
        $listId = static::getContainer()->get(FileReferenceCollector::class)->collect($deposit, $model, $workFile, static fn (): ImportMapping => $mapping, static function (): void {});
        self::assertNotNull($listId);
        (new FileListRepository())->attach($listId, $listId);

        $statement = Propel::getConnection()->prepare('SELECT `reference` FROM `catalog_assistant_file_reference` WHERE `list_id` = ? ORDER BY `reference`');
        $statement->execute([$listId]);

        return [
            'references' => array_map(strval(...), $statement->fetchAll(\PDO::FETCH_COLUMN)),
            'unreadable' => (new FileListRepository())->ofJob($listId)->unreadableLines,
        ];
    }

    public function testEveryTabOfTheWorkbookAndEveryOtherFileOfTheDepositCounts(): void
    {
        $found = $this->collected([
            $this->sheetsUpload('acme_tarif_2026.xlsx', [
                'Tarif' => [['Référence', 'Désignation'], ['AA-1-S', 'Jet helmet']],
                'Stopped' => [['Référence', 'Note'], ['BB-1-S', 'no longer made']],
            ]),
            $this->upload('notes.csv', "Article;Comment\nCC-1-S;on its way\n"),
        ]);

        foreach (['AA-1-S', 'AA-1', 'BB-1-S', 'BB-1', 'CC-1-S'] as $reference) {
            self::assertContains($reference, $found['references']);
        }

        self::assertSame(0, $found['unreadable']);
    }

    public function testALineOfAFileOfTheSupplierThatCannotBeReadIsCounted(): void
    {
        $data = "Référence;Caractéristique;Valeur\nAA-1-S;Couleur;NR\nBB-1-S;broken\n";

        self::assertSame(1, $this->collected([$this->upload('acme_caracteristiques_2026.csv', $data)])['unreadable']);
    }
}
