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

namespace CatalogAssistant\Writing;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Where a run stands: its state, the language it also translates into, and the number of sheets in each state.
 * The message, when there is one, is an English text of the translation catalog of the module.
 */
#[Exclude]
final readonly class WritingProgress
{
    /**
     * @param list<string> $locales languages the texts are translated into, besides the default one
     * @param string       $cost    what the calls of the run cost so far, a decimal text
     */
    public function __construct(
        public int $runId,
        public WritingStatus $status,
        public ?string $message,
        public array $locales,
        public int $total,
        public int $written,
        public int $toReview,
        public int $pending,
        public string $cost,
    ) {
    }
}
