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

use CatalogAssistant\Ai\UntrustedText;
use CatalogAssistant\Supplier\FileDefinition;
use CatalogAssistant\Supplier\FileLayout;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * The columns the work file of a deposit will hold, which are the ones a profile and its rules can name: the
 * headers of the files in wide layout (the key column carries the name of the join key), and for a file in long
 * layout the names it holds.
 */
#[Exclude]
final readonly class WorkColumns
{
    /**
     * @param list<string>          $columns
     * @param array<string, string> $aliases the way the AI sees a name (tags and doubled spaces removed) => the name
     */
    public function __construct(public array $columns, public string $joinKey, private array $aliases = [])
    {
    }

    /**
     * @param list<FileDefinition> $definitions the first one is the main file
     * @param list<FileSample>     $samples     one per definition, in the same order
     */
    public static function of(array $definitions, array $samples, string $joinKey): self
    {
        $columns = [$joinKey];

        foreach ($definitions as $position => $definition) {
            $sample = $samples[$position];

            if (FileLayout::Wide === $definition->layout) {
                foreach ($sample->headers as $header) {
                    $columns[] = $header === $definition->key ? $joinKey : $header;
                }

                continue;
            }

            $names = $definition->keep ?? array_keys($sample->distinct[(string) $definition->nameColumn]['values'] ?? []);

            foreach ($names as $name) {
                $columns[] = (string) $name;
            }
        }

        $columns = array_values(array_unique($columns));
        $aliases = [];

        foreach ($columns as $column) {
            $aliases[UntrustedText::plain($column)] ??= $column;
        }

        return new self($columns, $joinKey, $aliases);
    }

    /**
     * The real name of a column the AI named, or null when there is none.
     */
    public function resolve(string $name): ?string
    {
        if (\in_array($name, $this->columns, true)) {
            return $name;
        }

        return $this->aliases[UntrustedText::plain($name)] ?? null;
    }

    /**
     * The header a work column has in a file in wide layout.
     */
    public function headerIn(FileDefinition $definition, string $column): string
    {
        return $column === $this->joinKey ? $definition->key : $column;
    }
}
