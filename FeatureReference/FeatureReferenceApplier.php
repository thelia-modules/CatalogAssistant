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

use CatalogAssistant\Model\Map\FeatureReferenceProposalTableMap;
use CatalogAssistant\Model\Map\SupplierModelTableMap;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Supplier\SupplierModelRepository;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Event\Feature\FeatureAvCreateEvent;
use Thelia\Core\Event\Feature\FeatureAvUpdateEvent;
use Thelia\Core\Event\Feature\FeatureCreateEvent;
use Thelia\Core\Event\Feature\FeatureUpdateEvent;
use Thelia\Core\Event\Template\TemplateAddFeatureEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Model\FeatureAvI18nQuery;
use Thelia\Model\FeatureAvQuery;
use Thelia\Model\FeatureI18nQuery;
use Thelia\Model\FeatureQuery;
use Thelia\Model\FeatureTemplateQuery;
use Thelia\Model\Map\FeatureAvI18nTableMap;
use Thelia\Model\Map\FeatureAvTableMap;
use Thelia\Model\Map\FeatureI18nTableMap;
use Thelia\Model\Map\FeatureTableMap;
use Thelia\Model\TemplateQuery;

/**
 * Applies a validated proposal: creates the features and the values the shop lacks, completes the translations that are
 * empty, attaches the features to their templates, then records the decisions in the supplier model and writes its profile.
 *
 * An existing feature or value is never renamed and never loses a text: a title is written in a language only when that
 * language has none. A value the shop already holds, under the same text in the default language, is reused, not created again.
 * Everything is written in one transaction.
 *
 * @phpstan-import-type Entry from FeatureProposal
 */
final readonly class FeatureReferenceApplier
{
    public function __construct(
        private EventDispatcherInterface $dispatcher,
        private FeatureProfileBinder $binder,
        private SupplierModelRepository $models,
        private FeatureProposalRepository $proposals,
    ) {
    }

    /**
     * @throws InvalidFeatureProposal
     */
    public function apply(int $proposalId): SupplierModelDefinition
    {
        $stored = $this->pending($proposalId);
        $connection = Propel::getWriteConnection(FeatureTableMap::DATABASE_NAME);
        $connection->beginTransaction();

        try {
            // Read under the lock: an answer given meanwhile to a question of this supplier is in the model that is written back
            $this->lockModel($stored->supplierModelId, $connection);
            $stored = $this->pending($proposalId);
            $model = $this->models->find($stored->supplierModelId) ?? throw new InvalidFeatureProposal('The supplier model of the proposal does not exist any more');
            $updated = $this->applyTo($model, $stored->proposal);
            $this->proposals->markApplied($proposalId);
            $connection->commit();
        } catch (\Throwable $failure) {
            $connection->rollBack();

            throw $failure;
        }

        return $updated;
    }

    /**
     * @throws InvalidFeatureProposal
     */
    private function pending(int $proposalId): StoredFeatureProposal
    {
        $stored = $this->proposals->find($proposalId);

        if (null === $stored || StoredFeatureProposal::PENDING !== $stored->status) {
            throw new InvalidFeatureProposal('The proposal does not exist or is not waiting for a validation any more');
        }

        return $stored;
    }

    private function lockModel(int $supplierModelId, ConnectionInterface $connection): void
    {
        $statement = $connection->prepare('SELECT `id` FROM `catalog_assistant_supplier_model` WHERE `id` = ? FOR UPDATE');
        $statement->execute([$supplierModelId]);
        $statement->closeCursor();
        SupplierModelTableMap::clearInstancePool();
        FeatureReferenceProposalTableMap::clearInstancePool();
    }

    /**
     * Writes in the shop and in the model; the caller owns the transaction.
     *
     * @throws InvalidFeatureProposal
     */
    public function applyTo(SupplierModelDefinition $model, FeatureProposal $proposal): SupplierModelDefinition
    {
        $this->forget();
        $default = $proposal->defaultLocale();
        $features = $model->dictionaries['features'];

        foreach ($proposal->entries as $entry) {
            if ($entry['keep']) {
                $this->assertApplicable($entry, $default);
            }
        }

        foreach ($proposal->entries as $name => $entry) {
            $features[(string) $name] = $entry['keep'] ? $this->materialise($entry, $proposal->locales) : $entry;
        }

        $features = $this->syncWithShop($features, $default);
        $dictionaries = ['features' => $features] + $model->dictionaries;
        $bound = $this->binder->bind($model, $features, $proposal->observed, $proposal->combinations, $default);

        return $this->models->save($model->withChanges(['dictionaries' => $dictionaries, 'profile' => $bound['profile'], 'files' => $bound['files']]));
    }

    /**
     * Nothing is written when one entry cannot be: the shop is checked before the first creation.
     *
     * @param Entry $entry
     */
    private function assertApplicable(array $entry, string $default): void
    {
        if (!isset($entry['names'][$default])) {
            throw new InvalidFeatureProposal('A kept feature needs its name in the default language');
        }

        if (null !== $entry['featureId'] && null === FeatureQuery::create()->findPk($entry['featureId'])) {
            throw new InvalidFeatureProposal(\sprintf('The feature %d of the shop does not exist any more', $entry['featureId']));
        }

        foreach ($entry['templateIds'] as $templateId) {
            if (null === TemplateQuery::create()->findPk($templateId)) {
                throw new InvalidFeatureProposal(\sprintf('The template %d does not exist any more', $templateId));
            }
        }
    }

    /**
     * @param Entry        $entry
     * @param list<string> $locales
     *
     * @return Entry
     */
    private function materialise(array $entry, array $locales): array
    {
        $default = $locales[0];
        $featureId = $entry['featureId'];

        if (null !== $featureId && null === FeatureQuery::create()->findPk($featureId)) {
            throw new InvalidFeatureProposal(\sprintf('The feature %d of the shop does not exist any more', $featureId));
        }

        $name = $entry['names'][$default] ?? throw new InvalidFeatureProposal('A kept feature needs its name in the default language');
        $featureId ??= $this->featureNamed($name, $default);

        if (null === $featureId) {
            $event = (new FeatureCreateEvent())->setLocale($default)->setTitle($name)->setAddToAllTemplates(0);
            $this->dispatcher->dispatch($event, TheliaEvents::FEATURE_CREATE);
            $featureId = (int) $event->getFeature()->getId();
        }

        $this->forget();

        foreach ($locales as $locale) {
            if (isset($entry['names'][$locale])) {
                $this->completeFeatureTitle($featureId, $locale, $entry['names'][$locale]);
            }
        }

        foreach ($entry['templateIds'] as $templateId) {
            $template = TemplateQuery::create()->findPk($templateId) ?? throw new InvalidFeatureProposal(\sprintf('The template %d does not exist any more', $templateId));

            if (0 === FeatureTemplateQuery::create()->filterByFeatureId($featureId)->filterByTemplateId($templateId)->count()) {
                $this->dispatcher->dispatch(new TemplateAddFeatureEvent($template, $featureId), TheliaEvents::TEMPLATE_ADD_FEATURE);
            }
        }

        $entry['featureId'] = $featureId;
        $entry['names'][$default] = $this->titleOf($featureId, $default) ?? $name;
        $entry['values'] = $this->materialiseValues($featureId, $entry['values'], $locales);

        return $entry;
    }

    /**
     * @param array<string, array<string, string>> $values
     * @param list<string>                         $locales
     *
     * @return array<string, array<string, string>>
     */
    private function materialiseValues(int $featureId, array $values, array $locales): array
    {
        $default = $locales[0];
        $byTitle = [];

        foreach (FeatureAvQuery::create()->filterByFeatureId($featureId)->select(['Id'])->find()->toArray() as $id) {
            $title = $this->valueTitleOf((int) $id, $default);

            if (null !== $title) {
                $byTitle[mb_strtolower($title)] ??= (int) $id;
            }
        }

        $result = [];

        foreach ($values as $source => $texts) {
            $text = $texts[$default] ?? null;

            if (null === $text) {
                $result[(string) $source] = $texts;

                continue;
            }

            $valueId = $byTitle[mb_strtolower($text)] ?? null;

            if (null === $valueId) {
                $event = (new FeatureAvCreateEvent())->setLocale($default)->setTitle($text)->setFeatureId($featureId);
                $this->dispatcher->dispatch($event, TheliaEvents::FEATURE_AV_CREATE);
                $valueId = (int) $event->getFeatureAv()->getId();
                $byTitle[mb_strtolower($text)] = $valueId;
                $this->forget();
            }

            foreach ($locales as $locale) {
                if (isset($texts[$locale])) {
                    $this->completeValueTitle($valueId, $locale, $texts[$locale]);
                }
            }

            $texts[$default] = $this->valueTitleOf($valueId, $default) ?? $text;
            $result[(string) $source] = $texts;
        }

        return $result;
    }

    private function featureNamed(string $name, string $locale): ?int
    {
        foreach (FeatureI18nQuery::create()->filterByLocale($locale)->filterByTitle($name)->find() as $row) {
            if (mb_strtolower(trim((string) $row->getTitle())) === mb_strtolower($name)) {
                return (int) $row->getId();
            }
        }

        return null;
    }

    private function completeFeatureTitle(int $featureId, string $locale, string $title): void
    {
        $row = FeatureI18nQuery::create()->filterById($featureId)->filterByLocale($locale)->findOne();

        if (null !== $row && '' !== trim((string) $row->getTitle())) {
            return;
        }

        $event = (new FeatureUpdateEvent($featureId))
            ->setDescription($row?->getDescription())
            ->setChapo($row?->getChapo())
            ->setPostscriptum($row?->getPostscriptum());
        $event->setLocale($locale)->setTitle($title);
        $this->dispatcher->dispatch($event, TheliaEvents::FEATURE_UPDATE);
        $this->forget();
    }

    private function completeValueTitle(int $valueId, string $locale, string $title): void
    {
        $row = FeatureAvI18nQuery::create()->filterById($valueId)->filterByLocale($locale)->findOne();

        if (null !== $row && '' !== trim((string) $row->getTitle())) {
            return;
        }

        $event = (new FeatureAvUpdateEvent($valueId))
            ->setDescription($row?->getDescription())
            ->setChapo($row?->getChapo())
            ->setPostscriptum($row?->getPostscriptum());
        $event->setLocale($locale)->setTitle($title);
        $this->dispatcher->dispatch($event, TheliaEvents::FEATURE_AV_UPDATE);
        $this->forget();
    }

    private function titleOf(int $featureId, string $locale): ?string
    {
        $title = trim((string) FeatureI18nQuery::create()->filterById($featureId)->filterByLocale($locale)->findOne()?->getTitle());

        return '' === $title ? null : $title;
    }

    private function valueTitleOf(int $valueId, string $locale): ?string
    {
        $title = trim((string) FeatureAvI18nQuery::create()->filterById($valueId)->filterByLocale($locale)->findOne()?->getTitle());

        return '' === $title ? null : $title;
    }

    /**
     * The profile names a feature by its title in the default language: a feature renamed in the back-office since
     * the entry was written is followed, and a feature deleted since is forgotten.
     *
     * @param array<string, Entry> $features
     *
     * @return array<string, Entry>
     */
    private function syncWithShop(array $features, string $default): array
    {
        foreach ($features as $name => $entry) {
            if (!$entry['keep'] || null === $entry['featureId']) {
                continue;
            }

            if (null === FeatureQuery::create()->findPk($entry['featureId'])) {
                $features[$name]['featureId'] = null;

                continue;
            }

            $title = $this->titleOf($entry['featureId'], $default);

            if (null !== $title) {
                $features[$name]['names'][$default] = $title;
            }
        }

        return $features;
    }

    private function forget(): void
    {
        FeatureTableMap::clearInstancePool();
        FeatureI18nTableMap::clearInstancePool();
        FeatureAvTableMap::clearInstancePool();
        FeatureAvI18nTableMap::clearInstancePool();
    }
}
