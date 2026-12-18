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

namespace CatalogAssistant\FeatureReference;

use CatalogAssistant\Ai\AiCallFailed;
use CatalogAssistant\Referential\ShopReferential;
use CatalogAssistant\Supplier\InvalidSupplierModel;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use Thelia\Model\Lang;

/**
 * The feature reference of a deposit, in two steps the merchant sees: a proposal to read, then its application.
 */
final readonly class FeatureReferenceService
{
    public function __construct(
        private FeatureInventoryReader $inventory,
        private MappingTableReader $tables,
        private FeatureReferenceProposer $proposer,
        private ShopReferential $shop,
        private FeatureProposalRepository $proposals,
        private FeatureReferenceApplier $applier,
    ) {
    }

    /**
     * Reads the features of the deposit and stores what the shop and the model still lack, for a validation. Run it again with
     * a language more to get its missing translations only, and before each import to follow the new values of a deposit.
     * An AI failure stores nothing and changes nothing.
     *
     * @param list<string>          $paths        the files of the deposit
     * @param list<string>          $extraLocales the languages ticked for the import, besides the default one
     * @param string|null           $mappingTable a CSV or xlsx file of the merchant
     * @param array<string, string> $names        the name a file is known by, by path: the name patterns of the model are matched against it
     * @param string|null           $reasonLocale the language of the reasons the AI writes; the default language of the shop when omitted
     *
     * @throws AiCallFailed
     * @throws InvalidMappingTable
     * @throws InvalidSupplierModel
     * @throws InvalidFeatureProposal
     */
    public function prepare(SupplierModelDefinition $model, array $paths, array $extraLocales = [], ?string $mappingTable = null, array $names = [], ?string $reasonLocale = null): StoredFeatureProposal
    {
        if (null === $model->id) {
            throw new InvalidFeatureProposal('The supplier model must be saved before its features are prepared');
        }

        $default = Lang::getDefaultLanguage()->getLocale();
        $table = null === $mappingTable ? null : $this->tables->read($mappingTable, $default);
        $inventory = $this->inventory->read($model, $paths, $names);
        $proposal = $this->proposer->propose($model, $inventory, [$default, ...$extraLocales], $this->shop->snapshot($default), $table, $reasonLocale);

        return $this->proposals->save($model->id, $proposal);
    }

    /**
     * @throws InvalidFeatureProposal
     */
    public function apply(int $proposalId): SupplierModelDefinition
    {
        return $this->applier->apply($proposalId);
    }
}
