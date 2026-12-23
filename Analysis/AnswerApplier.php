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

use CatalogAssistant\Profile\PurchasePrice;
use CatalogAssistant\Profile\WeightUnit;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CsvImporter\Mapping\CatalogField;

/**
 * Writes an answer in the supplier model: the profile for a column, a rule, a grouping or a line to leave out, the
 * dictionaries for a family, a value or a reference, the default category. Nothing is saved here.
 *
 * Shapes of an answer, by kind:
 *  - column: {"field": <CatalogField value or "ignore">, "name": ?string, "locale": ?string}; the question of a column that
 *    looks like a purchase price also needs, for the price, {"price": "as-is"} or {"price": "coefficient", "factor": string, "ending": ?string}
 *  - rule, grouping, skipped_line: {"accept": bool}
 *  - default_category: {"category": ?string}
 *  - family, reference: {"category": string}
 *  - attribute_value: {"value": string}
 */
final readonly class AnswerApplier
{
    public function __construct(
        private WeightUnit $weightUnit = new WeightUnit(),
        private PurchasePrice $purchasePrice = new PurchasePrice(),
    ) {
    }

    /**
     * The model with every proposal answered the way it was proposed, columns first, then rules, grouping, lines to leave
     * out, then the categories and values. The price of a purchase price column is only mapped: how it becomes a selling
     * price is the merchant's to say, and a model that still waits for it cannot be saved (see SeriesService).
     *
     * @param list<Proposal> $proposals
     *
     * @throws InvalidAnswer
     */
    public function applyAll(SupplierModelDefinition $model, array $proposals): SupplierModelDefinition
    {
        $order = [ProposalKind::Column, ProposalKind::Rule, ProposalKind::Grouping, ProposalKind::SkippedLine, ProposalKind::DefaultCategory, ProposalKind::Family, ProposalKind::AttributeValue, ProposalKind::Reference];

        foreach ($order as $kind) {
            foreach ($proposals as $proposal) {
                if ($kind === $proposal->kind) {
                    $model = ProposalKind::Column === $kind ? $this->column($model, $proposal, $proposal->answer, true) : $this->apply($model, $proposal, $proposal->answer);
                }
            }
        }

        return $model;
    }

    /**
     * @param array<string, mixed> $answer
     *
     * @throws InvalidAnswer
     */
    public function apply(SupplierModelDefinition $model, Proposal $proposal, array $answer): SupplierModelDefinition
    {
        return match ($proposal->kind) {
            ProposalKind::Column => $this->withValuesOf($this->column($model, $proposal, $answer), (string) $proposal->column),
            ProposalKind::Rule, ProposalKind::SkippedLine => $this->rule($model, $proposal, $answer),
            ProposalKind::Grouping => $this->grouping($model, $proposal, $answer),
            ProposalKind::DefaultCategory => $this->defaultCategory($model, $answer),
            ProposalKind::Family => $this->family($model, $proposal, $answer),
            ProposalKind::Reference => $this->reference($model, $proposal, $answer),
            ProposalKind::AttributeValue => $this->attributeValue($model, $proposal, $answer),
        };
    }

    /**
     * @param array<string, mixed> $answer
     * @param bool                 $provisional the answer is the one the AI proposed, not the merchant's: a purchase price is mapped without a rule
     */
    private function column(SupplierModelDefinition $model, Proposal $proposal, array $answer, bool $provisional = false): SupplierModelDefinition
    {
        $header = (string) $proposal->column;
        $field = (string) ($answer['field'] ?? '');
        $profile = $model->profile;
        $columns = $profile['columns'];

        if ('ignore' === $field) {
            unset($columns[$header]);

            return $model->withChanges(['profile' => $this->withPurchasePrice($this->withWeightConversion([...$profile, 'columns' => $columns], $proposal, false), $proposal, null)]);
        }

        $catalogField = CatalogField::tryFrom($field) ?? throw new InvalidAnswer('The target of a column is a field of the catalogue, or "ignore".');
        $name = $answer['name'] ?? null;
        $locale = $answer['locale'] ?? null;

        if ((null !== $name && !\is_string($name)) || (null !== $locale && !\is_string($locale))) {
            throw new InvalidAnswer('The name and the language of a column are texts.');
        }

        if (null !== $locale && (!$catalogField->isLocalized() || 1 !== preg_match('/^[a-z]{2}_[A-Z]{2}$/', $locale))) {
            throw new InvalidAnswer('Only a text field takes a language, written like "fr_FR".');
        }

        if (\in_array($catalogField, [CatalogField::Feature, CatalogField::Attribute], true) && (null === $name || '' === trim($name))) {
            $name = $header;
        }

        $target = ['field' => $catalogField->value];

        if (null !== $name && '' !== trim($name) && \in_array($catalogField, [CatalogField::Feature, CatalogField::Attribute], true)) {
            $target['name'] = $name;
        }

        if (null !== $locale) {
            $target['locale'] = $locale;
        }

        $columns[$header] = $target;
        $profile = $this->withWeightConversion([...$profile, 'columns' => $columns], $proposal, CatalogField::Weight === $catalogField);

        return $model->withChanges(['profile' => $provisional ? $profile : $this->withPurchasePrice($profile, $proposal, $this->purchasePrice->isPriceField($catalogField->value) ? $answer : null)]);
    }

    /**
     * The way a purchase price becomes a selling price belongs to the answer of the question of its column: the coefficient
     * is written with the answer "coefficient", and taken away whatever the answer is before, so that it never outlives it.
     * Another field than a price needs no word about the price. A question that is not about a purchase price is left alone,
     * and so is the coefficient of a column that a proposed coefficient covers, while the answer says nothing of the price:
     * the question of that coefficient owns it. The coefficient is always after the rules that clean its column.
     *
     * @param array<string, mixed>      $profile
     * @param array<string, mixed>|null $answer  the answer when the column stays a price, null when it does not
     *
     * @return array<string, mixed>
     *
     * @throws InvalidAnswer
     */
    private function withPurchasePrice(array $profile, Proposal $proposal, ?array $answer): array
    {
        if (!$proposal->isPurchasePrice() || null === $proposal->column) {
            return $profile;
        }

        $how = $answer['price'] ?? null;

        if (null !== $answer && null === $how && !$proposal->mustBeAnswered()) {
            return $profile;
        }

        $column = $proposal->column;
        $rules = $this->purchasePrice->withoutCoefficientOf($column, $profile['rules'] ?? []);

        if (null !== $answer) {
            if (PurchasePrice::COEFFICIENT === $how) {
                $rules[] = $this->purchasePrice->ruleFor($column, $answer['factor'] ?? null, $answer['ending'] ?? null);
            } elseif (PurchasePrice::AS_IT_STANDS !== $how) {
                throw new InvalidAnswer('This column looks like a purchase price: say that it is imported as it stands, or give the coefficient that makes the selling price.');
            }
        }

        return [...$profile, 'rules' => $this->purchasePrice->coefficientsLast($rules)];
    }

    /**
     * The conversion of a weight to kilograms belongs to the answer "weight" of the question of the column: it is written when
     * the column becomes the weight, and taken away when the column becomes anything else, so it never outlives the answer.
     * Only the rule the analysis offered is concerned: a rule the merchant or the AI wrote is left alone.
     *
     * @param array<string, mixed> $profile
     *
     * @return array<string, mixed>
     */
    private function withWeightConversion(array $profile, Proposal $proposal, bool $isWeight): array
    {
        $unit = $proposal->details['weightUnit'] ?? null;
        $rule = \is_string($unit) && null !== $proposal->column ? $this->weightUnit->ruleFor($proposal->column, $unit) : null;

        if (null === $rule) {
            return $profile;
        }

        $rules = $profile['rules'] ?? [];

        if ($isWeight) {
            if (!$this->weightUnit->isConverted((string) $proposal->column, $rules)) {
                $rules[] = $rule;
            }
        } else {
            $rules = array_values(array_filter($rules, static fn (array $existing): bool => $existing !== $rule));
        }

        return [...$profile, 'rules' => $this->purchasePrice->coefficientsLast($rules)];
    }

    /**
     * @param array<string, mixed> $answer
     */
    private function rule(SupplierModelDefinition $model, Proposal $proposal, array $answer): SupplierModelDefinition
    {
        if (true !== ($answer['accept'] ?? null)) {
            return $model;
        }

        return $this->withRule($model, $proposal->details['rule'] ?? throw new InvalidAnswer('This proposal holds no rule.'));
    }

    /**
     * @param array<string, mixed> $answer
     */
    private function grouping(SupplierModelDefinition $model, Proposal $proposal, array $answer): SupplierModelDefinition
    {
        if (true !== ($answer['accept'] ?? null)) {
            return $model;
        }

        if (isset($proposal->details['rule'])) {
            $model = $this->withRule($model, $proposal->details['rule']);
        }

        return $model->withChanges(['profile' => [...$model->profile, 'grouping' => $proposal->details['grouping'] ?? throw new InvalidAnswer('This proposal holds no grouping.')]]);
    }

    /**
     * @param array<string, mixed> $answer
     */
    private function defaultCategory(SupplierModelDefinition $model, array $answer): SupplierModelDefinition
    {
        $category = $answer['category'] ?? null;

        if (null === $category || '' === $category) {
            return $model->withChanges(['defaultCategory' => null]);
        }

        return $model->withChanges(['defaultCategory' => $this->category($model, $category)]);
    }

    /**
     * @param array<string, mixed> $answer
     */
    private function family(SupplierModelDefinition $model, Proposal $proposal, array $answer): SupplierModelDefinition
    {
        $path = $this->category($model, $answer['category'] ?? null);
        $dictionaries = $model->dictionaries;
        $dictionaries['families'][$proposal->subject] = $path;

        $model = $model->withChanges(['dictionaries' => $dictionaries]);

        return null === $proposal->column || $model->readsAsAnotherField('family', $proposal->column) ? $model : $this->withMap($model, $proposal->column, $dictionaries['families']);
    }

    /**
     * @param array<string, mixed> $answer
     */
    private function reference(SupplierModelDefinition $model, Proposal $proposal, array $answer): SupplierModelDefinition
    {
        $dictionaries = $model->dictionaries;
        $dictionaries['references'][$proposal->subject] = $this->category($model, $answer['category'] ?? null);

        return $model->withChanges(['dictionaries' => $dictionaries]);
    }

    /**
     * @param array<string, mixed> $answer
     */
    private function attributeValue(SupplierModelDefinition $model, Proposal $proposal, array $answer): SupplierModelDefinition
    {
        $value = $answer['value'] ?? null;

        if (!\is_string($value) || '' === trim($value)) {
            throw new InvalidAnswer('The value of an attribute is a text that is not empty.');
        }

        $attribute = (string) ($proposal->details['attribute'] ?? '');
        $dictionaries = $model->dictionaries;
        $dictionaries['attributeValues'][$attribute][$proposal->subject] = trim($value);

        $model = $model->withChanges(['dictionaries' => $dictionaries]);

        return null === $proposal->column || $model->readsAsAnotherField('attribute_value', $proposal->column, $attribute) ? $model : $this->withMap($model, $proposal->column, $dictionaries['attributeValues'][$attribute]);
    }

    private function category(SupplierModelDefinition $model, mixed $path): string
    {
        $normalised = \is_string($path) ? CategoryPaths::normalise($path) : null;

        if (null === $normalised) {
            throw new InvalidAnswer(\sprintf('A category is a path of 1 to %d levels, like "Helmets > Jet".', CategoryPaths::MAXIMUM_DEPTH));
        }

        if (CategoryPaths::isExcluded($normalised, $model->categoryExclusions)) {
            throw new InvalidAnswer('This category, or one above it, is excluded: the merchant never wants products in it.');
        }

        return $normalised;
    }

    /**
     * @param array<string, mixed> $rule
     */
    private function withRule(SupplierModelDefinition $model, array $rule): SupplierModelDefinition
    {
        $rules = $model->profile['rules'] ?? [];

        if (\in_array($rule, $rules, true)) {
            return $model;
        }

        $rules[] = $rule;

        return $model->withChanges(['profile' => [...$model->profile, 'rules' => $this->purchasePrice->coefficientsLast($rules)]]);
    }

    /**
     * The "map" rule written for the values of a column follows what the column holds: read as another field, the column
     * loses the rule its categories or values had written, and gets it back when it is read that way again. The
     * dictionaries keep the answers. A rule that is not the copy of a dictionary is left alone.
     */
    private function withValuesOf(SupplierModelDefinition $model, string $column): SupplierModelDefinition
    {
        $target = $model->profile['columns'][$column] ?? null;
        $values = $model->dictionaries['attributeValues'];
        $current = match ($target['field'] ?? null) {
            CatalogField::Category->value => $model->dictionaries['families'],
            CatalogField::Attribute->value => $this->valuesOfAttribute($values, (string) ($target['name'] ?? $column)),
            default => [],
        };
        $rules = [];
        $mapped = false;

        foreach ($model->profile['rules'] ?? [] as $rule) {
            if ('map' === ($rule['type'] ?? null) && $column === ($rule['column'] ?? null) && !isset($rule['target'])) {
                if (!$this->isCopyOf($rule['values'], $current) && $this->isCopyOfOne($rule['values'], [$model->dictionaries['families'], ...array_values($values)])) {
                    continue;
                }

                $mapped = true;
            }

            $rules[] = $rule;
        }

        if ($rules !== ($model->profile['rules'] ?? [])) {
            $model = $model->withChanges(['profile' => [...$model->profile, 'rules' => $rules]]);
        }

        return $mapped || [] === $current ? $model : $this->withMap($model, $column, $current);
    }

    /**
     * The dictionary carries the title of the shop, the column the name the AI or the merchant gave: the same attribute
     * whatever the case and the spaces around it.
     *
     * @param array<string, array<string, string>> $dictionaries
     *
     * @return array<string, string>
     */
    private function valuesOfAttribute(array $dictionaries, string $name): array
    {
        $values = [];

        foreach ($dictionaries as $attribute => $dictionary) {
            if (mb_strtolower(trim((string) $attribute)) === mb_strtolower(trim($name))) {
                $values += $dictionary;
            }
        }

        return $values;
    }

    /**
     * @param array<string, string>       $values
     * @param list<array<string, string>> $dictionaries
     */
    private function isCopyOfOne(array $values, array $dictionaries): bool
    {
        foreach ($dictionaries as $dictionary) {
            if ($this->isCopyOf($values, $dictionary)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, string> $values
     * @param array<string, string> $dictionary
     */
    private function isCopyOf(array $values, array $dictionary): bool
    {
        foreach ($values as $from => $to) {
            if ($to !== ($dictionary[$from] ?? null)) {
                return false;
            }
        }

        return [] !== $values;
    }

    /**
     * Keeps the "map" rule of a column equal to its dictionary: what the merchant settled is what the import applies.
     * A value that maps to itself needs no rule.
     *
     * @param array<string, string> $dictionary
     */
    private function withMap(SupplierModelDefinition $model, string $column, array $dictionary): SupplierModelDefinition
    {
        $values = [];

        foreach ($dictionary as $from => $to) {
            if ((string) $from !== $to) {
                $values[(string) $from] = $to;
            }
        }

        $rules = [];
        $placed = false;

        foreach ($model->profile['rules'] ?? [] as $rule) {
            if ('map' === ($rule['type'] ?? null) && $column === ($rule['column'] ?? null) && !isset($rule['target'])) {
                if (!$placed && [] !== $values) {
                    $rules[] = ['type' => 'map', 'column' => $column, 'values' => $values];
                }

                $placed = true;

                continue;
            }

            $rules[] = $rule;
        }

        if (!$placed && [] !== $values) {
            $rules[] = ['type' => 'map', 'column' => $column, 'values' => $values];
        }

        return $model->withChanges(['profile' => [...$model->profile, 'rules' => $rules]]);
    }
}
