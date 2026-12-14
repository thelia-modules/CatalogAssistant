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

namespace CatalogAssistant\Ai;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Thelia\Domain\Ai\AiOutputSchema;
use Thelia\Domain\Ai\UntrustedContent;

#[Exclude]
final readonly class StructuredCall
{
    /**
     * @param list<UntrustedContent> $untrustedContents data of the supplier file and of the merchant, never put in "system" or "instruction"
     */
    public function __construct(
        public string $usageId,
        public string $system,
        public string $instruction,
        public array $untrustedContents,
        public AiOutputSchema $schema,
        public int $maxOutputTokens,
        public ?string $correlationId = null,
    ) {
    }
}
