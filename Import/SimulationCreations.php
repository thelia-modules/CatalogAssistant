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

namespace CatalogAssistant\Import;

use CsvImporter\Report\ReportMessage;
use Propel\Runtime\Propel;

/**
 * What a simulation reported the import will create: brands, categories, attributes and their values, features. The
 * report of a large file holds as many lines as products: they are grouped by the database, and only the first ones
 * are read.
 */
final readonly class SimulationCreations
{
    public const LISTED = 100;

    /**
     * @return array{total: int, items: list<array{kind: string, name: string}>} each thing once, in the order of the file
     */
    public function ofJob(int $jobId): array
    {
        // The messages are compared to the byte: two names that only an accent tells apart are two creations
        $statement = Propel::getConnection()->prepare(
            'SELECT `told`, COUNT(*) OVER () AS `total` FROM ('
            .'SELECT `message` COLLATE utf8mb4_bin AS `told`, MIN(`id`) AS `first_id` FROM `csv_importer_job_row`'
            .' WHERE `job_id` = ? AND `outcome` = \'creation\' AND `message` IS NOT NULL GROUP BY `told`'
            .') AS `creations` ORDER BY `first_id` LIMIT '.self::LISTED,
        );
        $statement->execute([$jobId]);
        $total = 0;
        $items = [];

        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $total = (int) $row['total'];
            $parameters = ReportMessage::fromJson((string) $row['told'])->parameters;
            $items[] = ['kind' => (string) ($parameters['%kind'] ?? ''), 'name' => (string) ($parameters['%name'] ?? '')];
        }

        return ['total' => $total, 'items' => $items];
    }
}
