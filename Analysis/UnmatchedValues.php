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

use CatalogAssistant\Referential\ShopReferential;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use Thelia\Model\Lang;

/**
 * Whether the files of a deposit hold values that an analysis stopped before matching: imported as they are, the text of
 * the file would be taken for a category or a value of the shop. The files are read only when the model holds such
 * values; no AI is called.
 */
final readonly class UnmatchedValues
{
    public function __construct(
        private NewValueResolver $resolver,
        private ShopReferential $referential,
    ) {
    }

    /**
     * @param list<DepositInput> $inputs
     *
     * @throws \CsvImporter\Reader\UnreadableFileException
     */
    public function countIn(SupplierModelDefinition $model, array $inputs): int
    {
        if ([] === $model->unmatched) {
            return 0;
        }

        $shop = new ShopIndex($this->referential->snapshot(Lang::getDefaultLanguage()->getLocale()), $model->categoryExclusions);

        return $this->resolver->countUnmatched($model, $inputs, $shop);
    }
}
