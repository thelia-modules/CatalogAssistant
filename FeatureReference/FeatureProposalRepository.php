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

use CatalogAssistant\Model\FeatureReferenceProposal;
use CatalogAssistant\Model\FeatureReferenceProposalQuery;

/**
 * Keeps the proposals waiting for a validation. A model has one pending proposal at a time: a new one replaces the previous.
 */
final readonly class FeatureProposalRepository
{
    public function save(int $supplierModelId, FeatureProposal $proposal): StoredFeatureProposal
    {
        FeatureReferenceProposalQuery::create()
            ->filterBySupplierModelId($supplierModelId)
            ->filterByStatus(StoredFeatureProposal::PENDING)
            ->update(['Status' => StoredFeatureProposal::DISCARDED]);

        $row = (new FeatureReferenceProposal())
            ->setSupplierModelId($supplierModelId)
            ->setStatus(StoredFeatureProposal::PENDING)
            ->setPayload($this->encode($proposal));
        $row->save();

        return $this->toStored($row);
    }

    public function find(int $id): ?StoredFeatureProposal
    {
        $row = FeatureReferenceProposalQuery::create()->findPk($id);

        return null === $row ? null : $this->toStored($row);
    }

    public function pendingFor(int $supplierModelId): ?StoredFeatureProposal
    {
        $row = FeatureReferenceProposalQuery::create()
            ->filterBySupplierModelId($supplierModelId)
            ->filterByStatus(StoredFeatureProposal::PENDING)
            ->orderById('DESC')
            ->findOne();

        return null === $row ? null : $this->toStored($row);
    }

    /**
     * The merchant corrected the proposal before validating it.
     */
    public function replace(int $id, FeatureProposal $proposal): StoredFeatureProposal
    {
        $row = $this->pending($id);
        $row->setPayload($this->encode($proposal))->save();

        return $this->toStored($row);
    }

    public function markApplied(int $id): void
    {
        $this->pending($id)->setStatus(StoredFeatureProposal::APPLIED)->save();
    }

    public function discard(int $id): void
    {
        $this->pending($id)->setStatus(StoredFeatureProposal::DISCARDED)->save();
    }

    private function pending(int $id): FeatureReferenceProposal
    {
        $row = FeatureReferenceProposalQuery::create()->findPk($id);

        if (null === $row || StoredFeatureProposal::PENDING !== $row->getStatus()) {
            throw new InvalidFeatureProposal('The proposal does not exist or is not waiting for a validation any more');
        }

        return $row;
    }

    private function encode(FeatureProposal $proposal): string
    {
        return json_encode($proposal->toArray(), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_PRESERVE_ZERO_FRACTION);
    }

    private function toStored(FeatureReferenceProposal $row): StoredFeatureProposal
    {
        return new StoredFeatureProposal(
            $row->getId(),
            $row->getSupplierModelId(),
            $row->getStatus(),
            FeatureProposal::fromArray(json_decode($row->getPayload(), true, 64, \JSON_THROW_ON_ERROR)),
        );
    }
}
