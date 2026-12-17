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

use CatalogAssistant\Supplier\InvalidSupplierModel;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Supplier\WritingMode;
use CatalogAssistant\Supplier\WritingSettings;

/**
 * What the settings page of a supplier model shows (the categories kept out of the analysis, the way the texts are
 * written, the guide and the examples that set the tone) and what a form sent back changes in the model. The models
 * of the constructors do the validation; this class only takes the fields in and bounds the length of the texts.
 */
final readonly class ModelSettingsPresenter
{
    public const MAXIMUM_TEXT_LENGTH = 4000;

    public function __construct(private CategoryChoices $categories)
    {
    }

    /**
     * @return array<string, mixed>
     */
    public function show(SupplierModelDefinition $model): array
    {
        $examples = $model->writing->examples;

        return [
            'model' => $model,
            'category_choices' => $this->categories->offer($model->categoryExclusions),
            'writing_modes' => array_map(static fn (WritingMode $mode): string => $mode->value, WritingMode::cases()),
            'mode' => $model->writing->mode->value,
            'instruction' => $model->instruction,
            'example_slots' => array_pad($examples, WritingSettings::MAXIMUM_EXAMPLES, ''),
            'maximum_text_length' => self::MAXIMUM_TEXT_LENGTH,
        ];
    }

    /**
     * The first-level keys of the model a form changes, to hand to SupplierModelDefinition::withChanges().
     *
     * @param array<string, mixed> $posted
     *
     * @return array<string, mixed>
     *
     * @throws InvalidSupplierModel
     */
    public function changes(array $posted, SupplierModelDefinition $current): array
    {
        $changes = [
            'instruction' => $this->text($posted['instruction'] ?? ''),
            'writing' => [
                'mode' => \is_string($posted['mode'] ?? null) ? $posted['mode'] : '',
                'examples' => $this->examples($posted['examples'] ?? []),
            ],
        ];

        if ('1' === ($posted['exclusions_sent'] ?? null)) {
            $changes['categoryExclusions'] = $this->categories->chosen($posted['exclusions'] ?? [], $current->categoryExclusions);
        }

        return $changes;
    }

    /**
     * @return list<string> the examples that hold something, in the order of the form
     */
    private function examples(mixed $posted): array
    {
        if (!\is_array($posted)) {
            return [];
        }

        $examples = [];

        foreach ($posted as $example) {
            $text = $this->text($example);

            if ('' !== $text) {
                $examples[] = $text;
            }
        }

        return $examples;
    }

    /**
     * @throws InvalidSupplierModel
     */
    private function text(mixed $posted): string
    {
        $text = trim(str_replace(["\r\n", "\r"], "\n", \is_string($posted) ? $posted : ''));

        if (mb_strlen($text) > self::MAXIMUM_TEXT_LENGTH) {
            throw new InvalidSupplierModel('The writing guide and each example hold at most 4000 characters');
        }

        return $text;
    }
}
