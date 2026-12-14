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

namespace CatalogAssistant\Tests\Unit\FeatureReference;

use CatalogAssistant\FeatureReference\TranslationValidator;
use PHPUnit\Framework\TestCase;

final class TranslationValidatorTest extends TestCase
{
    use FeatureFixtures;

    private const FR = 'fr_FR';
    private const DE = 'de_DE';

    private function validator(): TranslationValidator
    {
        return new TranslationValidator([
            0 => ['names' => [self::DE], 'values' => [0 => [self::FR, self::DE], 1 => [self::DE]]],
            1 => ['names' => [], 'values' => [0 => [self::DE]]],
        ], [self::FR, self::DE]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function complete(): array
    {
        return [
            ['index' => 0, 'names' => [self::DE => 'Farbe'], 'values' => [0 => [self::FR => 'Noir', self::DE => 'Schwarz'], 1 => [self::DE => 'Matt']]],
            ['index' => 1, 'values' => [0 => [self::DE => 'Leder']]],
        ];
    }

    public function testACompleteAnswerIsAccepted(): void
    {
        self::assertSame([], ($this->validator())(self::translation($this->complete())));
    }

    public function testEveryNameAndEveryFeatureAskedForMustBeAnswered(): void
    {
        $answers = $this->complete();
        $answers[0]['names'] = [];

        self::assertSame(['feature 0: the name in de_DE is missing'], ($this->validator())(self::translation($answers)));
        self::assertSame(['feature 1 is not answered'], ($this->validator())(self::translation([$this->complete()[0]])));
    }

    public function testEveryValueAskedForMustBeAnsweredInTheDefaultLanguageAtLeast(): void
    {
        $answers = $this->complete();
        unset($answers[0]['values'][1]);

        self::assertSame(['feature 0 value 1 is not answered'], ($this->validator())(self::translation($answers)));

        $answers = $this->complete();
        $answers[0]['values'][0] = [self::DE => 'Schwarz'];

        self::assertSame(['feature 0 value 0: the text in fr_FR is missing'], ($this->validator())(self::translation($answers)));
    }

    public function testAnotherLanguageOfAValueMayBeLeftForALaterCall(): void
    {
        $validator = new TranslationValidator([0 => ['names' => [], 'values' => [0 => [self::FR, self::DE]]]], [self::FR, self::DE]);

        self::assertSame([], $validator(self::translation([['index' => 0, 'values' => [0 => [self::FR => 'Noir']]]])));
    }

    public function testAValueNeverHoldsTheSeparatorOfValuesAndAnUnaskedLocaleOrIndexIsRefused(): void
    {
        $answers = $this->complete();
        $answers[0]['values'][1] = [self::DE => 'a|b'];

        self::assertNotSame([], ($this->validator())(self::translation($answers)));

        $answers = $this->complete();
        $answers[1]['values'][0] = [self::DE => 'Leder', self::FR => 'Cuir'];

        self::assertSame(['feature 1 value 0: a translation names a locale that was not asked for'], ($this->validator())(self::translation($answers)));

        $answers = $this->complete();
        $answers[0]['values'][9] = [self::DE => 'x'];

        self::assertSame(['feature 0: a value has an index that was not asked for'], ($this->validator())(self::translation($answers)));
    }
}
