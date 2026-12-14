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

use CatalogAssistant\Supplier\SupplierModelDefinition;

/**
 * Plans how a proposal passed without the merchant's answer is found again at import, to put the sheets it touches in
 * review. A family or an attribute value is rewritten by the dictionaries before the line is written: the model then
 * keeps a copy of the column as it was read, and the mark looks for the value there.
 */
final readonly class MarkPlanner
{
    private const SOURCE_SUFFIX = ' (as in the file)';

    /**
     * @return array{0: SupplierModelDefinition, 1: array{column: string, value: ?string, reason: string}|null} the model, with the copy of the column when it needed one, and the mark
     */
    public function plan(SupplierModelDefinition $model, Proposal $proposal): array
    {
        if (ProposalKind::SkippedLine === $proposal->kind) {
            return [$model, null];
        }

        if (!$proposal->kind->isAboutAValue()) {
            return [$model, ['column' => ReviewMarkRepository::EVERY_LINE, 'value' => null, 'reason' => $proposal->reason]];
        }

        if (ProposalKind::Reference === $proposal->kind) {
            return [$model, ['column' => $proposal->column ?? ReviewMarkRepository::PARENT_REFERENCE, 'value' => $proposal->subject, 'reason' => $proposal->reason]];
        }

        if (null === $proposal->column) {
            return [$model, null];
        }

        $source = $proposal->column.self::SOURCE_SUFFIX;
        $rules = $model->profile['rules'] ?? [];
        $copy = ['type' => 'regex', 'column' => $proposal->column, 'target' => $source, 'pattern' => '/^/', 'replacement' => ''];

        if (!\in_array($copy, $rules, true)) {
            array_unshift($rules, $copy);
            $model = $model->withChanges(['profile' => [...$model->profile, 'rules' => $rules]]);
        }

        return [$model, ['column' => $source, 'value' => $proposal->subject, 'reason' => $proposal->reason]];
    }
}
