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

use Thelia\Domain\Ai\AiOutputSchema;

/**
 * The JSON schemas of the two answers the module asks for. The rules have free keys (they depend on their type), which
 * strict structured output refuses: a rule travels as a JSON object written as text, and the code decodes and checks every
 * rule itself.
 */
final readonly class AnalysisSchemas
{
    public static function fileAnalysis(): AiOutputSchema
    {
        $certainty = ['type' => 'number', 'minimum' => 0, 'maximum' => 1];
        $text = ['type' => 'string'];
        $nullableText = ['type' => ['string', 'null']];

        $object = static fn (array $properties): array => ['type' => 'object', 'properties' => $properties, 'required' => array_keys($properties), 'additionalProperties' => false];

        return new AiOutputSchema('supplier_file_analysis', $object([
            'files' => ['type' => 'array', 'items' => $object([
                'file' => ['type' => 'integer'],
                'role' => $text,
                'layout' => ['type' => 'string', 'enum' => ['wide', 'long']],
                'key' => $text,
                'headerLines' => ['type' => 'integer', 'enum' => [1, 2]],
                'nameColumn' => $nullableText,
                'valueColumn' => $nullableText,
                'keep' => ['type' => ['array', 'null'], 'items' => $text],
            ])],
            'decimalSeparator' => ['anyOf' => [['type' => 'string', 'enum' => ['.', ',']], ['type' => 'null']]],
            'columns' => ['type' => 'array', 'items' => $object([
                'column' => $text,
                'field' => $text,
                'name' => $nullableText,
                'locale' => $nullableText,
                'certainty' => $certainty,
                'reason' => $text,
            ])],
            'rules' => ['type' => 'array', 'items' => [
                'type' => 'object',
                // Strict structured output refuses an object of free keys: the rule travels as a JSON object written as text.
                'properties' => ['rule' => $text, 'certainty' => $certainty, 'reason' => $text],
                'required' => ['rule', 'certainty', 'reason'],
                'additionalProperties' => false,
            ]],
            'grouping' => ['type' => ['object', 'null'], 'properties' => [
                'parentColumn' => $nullableText,
                'keyColumns' => ['type' => ['array', 'null'], 'items' => $text],
                'prefix' => $nullableText,
                'regexColumn' => $nullableText,
                'regexPattern' => $nullableText,
                'regexReplacement' => $nullableText,
                'certainty' => $certainty,
                'reason' => $text,
            ], 'required' => ['parentColumn', 'keyColumns', 'prefix', 'regexColumn', 'regexPattern', 'regexReplacement', 'certainty', 'reason'], 'additionalProperties' => false],
            'defaultCategory' => ['type' => ['object', 'null'], 'properties' => [
                'path' => $text,
                'certainty' => $certainty,
                'reason' => $text,
            ], 'required' => ['path', 'certainty', 'reason'], 'additionalProperties' => false],
        ]));
    }

    public static function valueMatching(): AiOutputSchema
    {
        $object = static fn (array $properties): array => ['type' => 'object', 'properties' => $properties, 'required' => array_keys($properties), 'additionalProperties' => false];

        return new AiOutputSchema('supplier_value_matching', $object([
            'matches' => ['type' => 'array', 'items' => $object([
                'id' => ['type' => 'integer'],
                'target' => ['type' => ['string', 'null']],
                'alternatives' => ['type' => 'array', 'items' => ['type' => 'string']],
                'associated' => ['type' => 'array', 'items' => ['type' => 'string']],
                'certainty' => ['type' => 'number', 'minimum' => 0, 'maximum' => 1],
                'reason' => ['type' => 'string'],
            ])],
        ]));
    }
}
