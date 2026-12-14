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

use Thelia\Domain\Ai\AiOutputSchema;

/**
 * The shapes of the two answers. Every object lists all its properties and forbids the others, so that the provider
 * is asked for a strict structure.
 */
final readonly class FeatureSchemas
{
    public static function decision(): AiOutputSchema
    {
        return new AiOutputSchema('feature_decisions', self::object([
            'features' => ['type' => 'array', 'items' => self::object([
                'index' => ['type' => 'integer'],
                'keep' => ['type' => 'boolean'],
                'matchedFeatureId' => ['type' => 'integer'],
                'names' => self::translations(),
                'templateIds' => ['type' => 'array', 'items' => ['type' => 'integer']],
                'certainty' => ['type' => 'number'],
                'reason' => ['type' => 'string'],
            ])],
        ]));
    }

    public static function translation(): AiOutputSchema
    {
        return new AiOutputSchema('feature_translations', self::object([
            'features' => ['type' => 'array', 'items' => self::object([
                'index' => ['type' => 'integer'],
                'names' => self::translations(),
                'values' => ['type' => 'array', 'items' => self::object([
                    'index' => ['type' => 'integer'],
                    'translations' => self::translations(),
                ])],
            ])],
        ]));
    }

    /**
     * @return array<string, mixed>
     */
    private static function translations(): array
    {
        return ['type' => 'array', 'items' => self::object(['locale' => ['type' => 'string'], 'text' => ['type' => 'string']])];
    }

    /**
     * @param array<string, array<string, mixed>> $properties
     *
     * @return array<string, mixed>
     */
    private static function object(array $properties): array
    {
        return ['type' => 'object', 'additionalProperties' => false, 'required' => array_keys($properties), 'properties' => $properties];
    }
}
