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

namespace CatalogAssistant\Admin\Presenter;

use CatalogAssistant\Analysis\Run\AnalysisLauncher;

/**
 * What the analyses of a series created without a question, for the merchant to read before the import. Every creation is
 * now asked: only the runs kept from an earlier version hold such a list. Reading it calls no AI and writes nothing.
 */
final readonly class CreationsPresenter
{
    /** Lines shown on a page, the total being told beyond them */
    public const LISTED = 100;

    public function __construct(private AnalysisLauncher $analyses)
    {
    }

    /**
     * @return array{total: int, items: list<array{kind: string, name: string, column: ?string, attribute: ?string, rows: int}>}
     */
    public function ofSeries(int $seriesId): array
    {
        $items = [];
        $unlisted = 0;

        foreach ($this->analyses->outcomesOfSeries($seriesId) as $outcome) {
            $listed = \is_array($outcome['creations'] ?? null) ? $outcome['creations'] : [];
            $unlisted += max(0, (int) ($outcome['creationsTotal'] ?? 0) - \count($listed));

            foreach ($listed as $item) {
                $items[implode("\x1F", [$item['kind'], $item['name'], $item['column'], $item['attribute']])] = $item;
            }
        }

        return ['total' => \count($items) + $unlisted, 'items' => \array_slice(array_values($items), 0, self::LISTED)];
    }
}
