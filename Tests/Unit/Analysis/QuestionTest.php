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

namespace CatalogAssistant\Tests\Unit\Analysis;

use CatalogAssistant\Analysis\Proposal;
use CatalogAssistant\Analysis\ProposalKind;
use CatalogAssistant\Analysis\Question;
use PHPUnit\Framework\TestCase;

final class QuestionTest extends TestCase
{
    private function question(float $certainty): Question
    {
        return new Question(1, 1, 1, new Proposal(ProposalKind::Family, 'X', 'Famille', [], ['category' => 'A'], [], $certainty, 'Reason', 3), 'open', null);
    }

    public function testAProposalIsAcceptableInBlockFromTheThresholdUpOnly(): void
    {
        self::assertTrue($this->question(0.85)->isAcceptableInBlock(0.8));
        self::assertTrue($this->question(0.8)->isAcceptableInBlock(0.8));
        self::assertFalse($this->question(0.79)->isAcceptableInBlock(0.8));
    }
}
