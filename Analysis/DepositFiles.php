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

use CatalogAssistant\Recognition\SupplierRecognizer;
use CatalogAssistant\Supplier\FileDefinition;

/**
 * Which files of a deposit a file definition of the model stands for.
 */
final readonly class DepositFiles
{
    /**
     * A definition without a name pattern accepts every file of the deposit.
     *
     * @param list<DepositInput> $inputs
     *
     * @return list<DepositInput>
     */
    public static function matching(FileDefinition $definition, array $inputs): array
    {
        if (null === $definition->pattern) {
            return $inputs;
        }

        return array_values(array_filter($inputs, static fn (DepositInput $input): bool => SupplierRecognizer::matches((string) $definition->pattern, $input->name)));
    }

    /**
     * A name pattern that matches the file and its next editions: the runs of digits (dates, numbers of version) become jokers.
     * Two files of the same deposit that would get the same pattern keep their own name.
     *
     * @param list<string> $names
     *
     * @return list<string>
     */
    public static function patternsFor(array $names): array
    {
        $patterns = array_map(static fn (string $name): string => (string) preg_replace('/\*+/', '*', (string) preg_replace('/\d+/', '*', self::escape(basename($name)))), $names);

        if (\count($patterns) !== \count(array_unique($patterns))) {
            return array_map(static fn (string $name): string => self::escape(basename($name)), $names);
        }

        return $patterns;
    }

    private static function escape(string $name): string
    {
        return (string) preg_replace('/([\\\\*?\[])/', '\\\\$1', $name);
    }
}
