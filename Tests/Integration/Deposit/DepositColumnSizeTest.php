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

namespace CatalogAssistant\Tests\Integration\Deposit;

use CatalogAssistant\Deposit\DepositedFile;
use CatalogAssistant\Deposit\DepositRepository;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CatalogAssistant\Tests\Unit\Supplier\SupplierModelDefinitionTest;
use PHPUnit\Framework\Attributes\DataProvider;
use Propel\Runtime\Propel;
use Thelia\Test\IntegrationTestCase;

/**
 * A deposit of as many files and columns as the screens accept is kept whole: a TEXT column stops at 64 KB, which a
 * few dozen wide files with long headers already pass.
 */
final class DepositColumnSizeTest extends IntegrationTestCase
{
    private const FILES = 100;
    private const COLUMNS = 60;

    /**
     * @return list<string>
     */
    private static function headers(int $file): array
    {
        return array_map(static fn (int $column): string => \sprintf('Désignation détaillée de la caractéristique n° %d.%d (référence fabricant épurée)', $file, $column), range(1, self::COLUMNS));
    }

    public function testADepositOfAHundredFilesOfSixtyColumnsIsReadBackWhole(): void
    {
        $files = array_map(static fn (int $file): DepositedFile => new DepositedFile(
            "/nowhere/$file.csv",
            "tarif_fournisseur_détaillé_$file.csv",
            1000,
            hash('sha256', (string) $file),
            self::headers($file),
            [],
        ), range(1, self::FILES));

        $repository = new DepositRepository();
        $deposit = $repository->create(null, 'Fournisseur zz', $files, null);

        self::assertEquals($files, $repository->find($deposit->id)->files);
    }

    public function testASupplierModelOfThatManyFilesAndColumnsIsReadBackWhole(): void
    {
        $data = SupplierModelDefinitionTest::example();
        $data['name'] = 'Modèle très large zz';
        $headers = [];
        $columns = [];
        $files = [];
        $references = [];

        foreach (range(1, self::FILES) as $file) {
            array_push($headers, ...self::headers($file));
            $files[] = ['pattern' => "tarif_fournisseur_détaillé_{$file}_*.csv"] + $data['files'][0];

            foreach (self::headers($file) as $header) {
                $columns[$header] = ['feature' => $header];
                $references["CA-$file-".\count($references)] = 'Équipement > Casques modulables';
            }
        }

        $data['recognition']['headers'] = $headers;
        $data['files'] = $files;
        $data['profile']['columns'] = $columns;
        $data['dictionaries']['references'] = $references;
        $repository = new SupplierModelRepository();
        $saved = $repository->save(SupplierModelDefinition::fromArray($data));
        $read = $repository->find((int) $saved->id);

        self::assertSame($saved->headers, $read->headers);
        self::assertSame($saved->filePatterns(), $read->filePatterns());
        self::assertCount(self::FILES, $read->files);
        self::assertSame($columns, $read->profile['columns']);
        self::assertSame($references, $read->dictionaries['references']);
    }

    /**
     * The columns whose content grows with the number of files, of columns or of values of a deposit.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function growingColumns(): iterable
    {
        foreach ([
            'supplier_model' => ['headers', 'file_patterns', 'files', 'profile', 'dictionaries'],
            'deposit' => ['files'],
            'analysis_series' => ['proposed_model', 'pending_marks'],
            'analysis_question' => ['proposal', 'given_answer'],
            'analysis_run' => ['outcome'],
        ] as $table => $columns) {
            foreach ($columns as $column) {
                yield "$table.$column" => ["catalog_assistant_$table", $column];
            }
        }
    }

    #[DataProvider('growingColumns')]
    public function testAColumnThatGrowsWithTheDepositTakesMoreThanSixtyFourKilobytes(string $table, string $column): void
    {
        $statement = Propel::getConnection()->prepare('SELECT `DATA_TYPE` FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = ? AND `COLUMN_NAME` = ?');
        $statement->execute([$table, $column]);

        self::assertSame('mediumtext', $statement->fetchColumn());
    }
}
