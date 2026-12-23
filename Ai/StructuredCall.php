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
     * @param bool                   $errorsHoldNoData  true when no error of the check quotes the answer, the supplier file or the shop: only then does the log hold the whole errors
     * @param bool                   $stopWhenCut       true when the caller can ask for less: an answer cut at the output limit is then not asked again as it is
     */
    public function __construct(
        public string $usageId,
        public string $system,
        public string $instruction,
        public array $untrustedContents,
        public AiOutputSchema $schema,
        public int $maxOutputTokens,
        public ?string $correlationId = null,
        public bool $errorsHoldNoData = false,
        public bool $stopWhenCut = false,
    ) {
    }
}
