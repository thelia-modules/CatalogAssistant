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

namespace CatalogAssistant\Analysis;

/**
 * What an import will create in the shop that no question of the series asked about, one line for each thing created
 * from a column, with the lines of the file it concerns.
 */
final readonly class Creations
{
    /**
     * @param list<Proposal> $proposals the proposals taken without a question
     *
     * @return list<array{kind: 'category'|'value', name: string, column: ?string, attribute: ?string, rows: int}>
     */
    public static function of(array $proposals): array
    {
        $creations = [];

        foreach ($proposals as $proposal) {
            if (!$proposal->createsSomething()) {
                continue;
            }

            $isValue = ProposalKind::AttributeValue === $proposal->kind;
            $name = (string) ($proposal->answer[$isValue ? 'value' : 'category'] ?? '');

            if ('' === $name) {
                continue;
            }

            $attribute = $isValue ? (string) ($proposal->details['attribute'] ?? '') : null;
            $key = implode("\x1F", [$isValue ? 'value' : 'category', $name, $proposal->column, $attribute]);
            $creations[$key] ??= ['kind' => $isValue ? 'value' : 'category', 'name' => $name, 'column' => $proposal->column, 'attribute' => $attribute, 'rows' => 0];
            $creations[$key]['rows'] += $proposal->rows;
        }

        return array_values($creations);
    }
}
