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

namespace CatalogAssistant\Supplier;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * How the texts of a supplier are written: the mode, and up to three sample descriptions that set the tone.
 */
#[Exclude]
final readonly class WritingSettings
{
    public const MAXIMUM_EXAMPLES = 3;

    /**
     * @param list<string> $examples
     */
    public function __construct(
        public WritingMode $mode = WritingMode::Rewrite,
        public array $examples = [],
    ) {
        if (!array_is_list($examples) || \count($examples) > self::MAXIMUM_EXAMPLES) {
            throw new InvalidSupplierModel(\sprintf('The writing settings hold a list of at most %d examples', self::MAXIMUM_EXAMPLES));
        }

        foreach ($examples as $example) {
            if (!\is_string($example) || '' === trim($example)) {
                throw new InvalidSupplierModel('Each writing example is a text that is not empty');
            }
        }
    }

    /**
     * @param array<mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $mode = $data['mode'] ?? WritingMode::Rewrite->value;
        $examples = $data['examples'] ?? [];

        if (!\is_string($mode) || null === ($writingMode = WritingMode::tryFrom($mode))) {
            throw new InvalidSupplierModel('The writing mode is "rewrite", "translate" or "verbatim"');
        }

        if (!\is_array($examples)) {
            throw new InvalidSupplierModel('The writing examples are a list of texts');
        }

        return new self($writingMode, $examples);
    }

    /**
     * @return array{mode: string, examples: list<string>}
     */
    public function toArray(): array
    {
        return ['mode' => $this->mode->value, 'examples' => $this->examples];
    }
}
