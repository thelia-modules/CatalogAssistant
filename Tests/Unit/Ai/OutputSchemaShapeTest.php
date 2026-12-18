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

namespace CatalogAssistant\Tests\Unit\Ai;

use CatalogAssistant\Analysis\AnalysisSchemas;
use CatalogAssistant\FeatureReference\FeatureSchemas;
use CatalogAssistant\Writing\SheetOutput;
use CsvImporter\Import\HtmlCleaner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Thelia\Domain\Ai\AiOutputSchema;

/**
 * Strict structured output refuses a schema the whole call fails on, before any answer: an enum on a list of types
 * ("Enum value '.' does not match declared type"), an object that does not close its keys ("'additionalProperties' must be
 * explicitly set to false") or that leaves a property optional. A nullable choice is anyOf of the enum and null.
 */
final class OutputSchemaShapeTest extends TestCase
{
    #[DataProvider('schemas')]
    public function testTheSchemaKeepsTheShapeStrictOutputAccepts(AiOutputSchema $schema): void
    {
        self::assertSame([], self::violations($schema->schema, '$'), $schema->name);
    }

    public static function schemas(): iterable
    {
        yield 'file analysis' => [AnalysisSchemas::fileAnalysis()];
        yield 'value matching' => [AnalysisSchemas::valueMatching()];
        yield 'feature decision' => [FeatureSchemas::decision()];
        yield 'feature translation' => [FeatureSchemas::translation()];
        yield 'sheet writing' => [(new SheetOutput(new HtmlCleaner()))->schema('product_sheets')];
    }

    public function testTheDecimalSeparatorStaysANullableChoice(): void
    {
        $property = AnalysisSchemas::fileAnalysis()->schema['properties']['decimalSeparator'] ?? null;

        self::assertSame(['anyOf' => [['type' => 'string', 'enum' => ['.', ',']], ['type' => 'null']]], $property);
    }

    /**
     * @param array<mixed> $node
     *
     * @return list<string>
     */
    private static function violations(array $node, string $path): array
    {
        $found = [];
        $type = $node['type'] ?? null;

        if (\is_array($type) && isset($node['enum'])) {
            $found[] = $path.': an enum on a list of types';
        }

        if ('object' === $type || (\is_array($type) && \in_array('object', $type, true)) || isset($node['properties'])) {
            if (false !== ($node['additionalProperties'] ?? null)) {
                $found[] = $path.': additionalProperties is not false';
            }

            $optional = array_diff(array_keys(\is_array($node['properties'] ?? null) ? $node['properties'] : []), \is_array($node['required'] ?? null) ? $node['required'] : []);

            if ([] !== $optional) {
                $found[] = $path.': optional '.implode(', ', $optional);
            }
        }

        foreach ($node as $key => $child) {
            if (\is_array($child)) {
                $found = [...$found, ...self::violations($child, $path.'.'.$key)];
            }
        }

        return $found;
    }
}
