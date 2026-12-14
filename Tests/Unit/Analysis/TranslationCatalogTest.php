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

use CatalogAssistant\Analysis\ProposalKind;
use PHPUnit\Framework\TestCase;

final class TranslationCatalogTest extends TestCase
{
    /** English texts the analysis hands to the screens as the explanation of a proposal */
    private const DESCRIPTIONS = [
        'This line looks like a total',
        'This line looks like a second line of header: it holds no number, the lines below do',
    ];

    public function testTheSentenceOfEveryKindOfQuestionIsTranslatedInBothLocales(): void
    {
        $missing = [];

        foreach (['fr_FR', 'en_US'] as $locale) {
            $catalog = require \dirname(__DIR__, 3).'/I18n/backOffice/default-twig/'.$locale.'.php';

            foreach ([...ProposalKind::templates(), ...self::DESCRIPTIONS] as $text) {
                if (!isset($catalog[$text]) || '' === $catalog[$text]) {
                    $missing[$locale][] = $text;
                }
            }
        }

        self::assertSame([], $missing);
    }

    public function testEveryKindHasASentenceAndTheCreationVariantsDiffer(): void
    {
        self::assertGreaterThanOrEqual(10, \count(ProposalKind::templates()));
        self::assertNotSame(ProposalKind::Family->template(false), ProposalKind::Family->template(true));
        self::assertNotSame(ProposalKind::Reference->template(false), ProposalKind::Reference->template(true));
    }

    public function testTheTextsOfTheDescriptionsAreTheOnesTheCodeWrites(): void
    {
        $code = (string) file_get_contents(\dirname(__DIR__, 3).'/Analysis/StrayLines.php');

        foreach (self::DESCRIPTIONS as $text) {
            self::assertStringContainsString("'".$text."'", $code);
        }
    }
}
