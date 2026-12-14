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

use CatalogAssistant\FeatureReference\DecisionValidator;
use PHPUnit\Framework\TestCase;

final class DecisionValidatorTest extends TestCase
{
    use FeatureFixtures;

    private const FR = 'fr_FR';
    private const DE = 'de_DE';

    /**
     * @param list<int|null>      $groups
     * @param array<string, true> $takenNames
     * @param array<int, true>    $takenIds
     */
    private function validator(int $features = 1, array $groups = [], array $takenNames = [], array $takenIds = []): DecisionValidator
    {
        $batch = [];

        for ($index = 0; $index < $features; ++$index) {
            $batch[] = self::source('Feature '.$index.' zz', 10, ['v']);
        }

        return new DecisionValidator($batch, [self::FR, self::DE], [7 => 'Couleur', 8 => 'Matiere'], [3, 4], ['couleur' => 7, 'matiere' => 8], $groups ?: array_fill(0, $features, null), $takenNames, $takenIds);
    }

    /**
     * @param array<string, mixed> $answer
     *
     * @return list<string>
     */
    private function errorsOf(DecisionValidator $validator, array $answer): array
    {
        $data = self::decision([$answer + ['index' => 0, 'names' => [self::FR => 'Nom', self::DE => 'Name']]]);

        return $validator($data);
    }

    public function testAnAnswerThatKeepsAFeatureWithItsNamesIsAccepted(): void
    {
        self::assertSame([], $this->errorsOf($this->validator(), ['templates' => [3]]));
        self::assertSame([], $this->errorsOf($this->validator(), ['matched' => 7]));
        self::assertSame([], $this->errorsOf($this->validator(), ['keep' => false, 'names' => []]));
    }

    public function testEveryFeatureOfTheCallMustBeAnsweredOnce(): void
    {
        $validator = $this->validator(2);

        self::assertSame(['feature 1 is not answered'], $validator(self::decision([['index' => 0, 'names' => [self::FR => 'A', self::DE => 'B']]])));
        self::assertSame(['feature 0 is answered twice', 'feature 1 is not answered'], $validator(self::decision([
            ['index' => 0, 'names' => [self::FR => 'A', self::DE => 'B']],
            ['index' => 0, 'names' => [self::FR => 'A', self::DE => 'B']],
        ])));
        self::assertContains('an answer has an index that is not one of the features sent', $validator(self::decision([['index' => 5]])));
        self::assertSame(['"features" is a list'], $validator(['features' => 'none']));
    }

    public function testAKeptFeatureNeedsItsNameInEveryLanguage(): void
    {
        self::assertSame(['feature 0: the name in de_DE is missing'], $this->errorsOf($this->validator(), ['names' => [self::FR => 'Nom']]));
        self::assertContains('feature 0 names: a translation names a locale that was not asked for', $this->errorsOf($this->validator(), ['names' => [self::FR => 'Nom', self::DE => 'Name', 'it_IT' => 'Nome']]));
    }

    public function testANameMustBeAUsableText(): void
    {
        self::assertNotSame([], $this->errorsOf($this->validator(), ['names' => [self::FR => '  ', self::DE => 'Name']]));
        self::assertNotSame([], $this->errorsOf($this->validator(), ['names' => [self::FR => str_repeat('a', 256), self::DE => 'Name']]));
        self::assertNotSame([], $this->errorsOf($this->validator(), ['names' => [self::FR => "Line\nbreak", self::DE => 'Name']]));
    }

    public function testTheMatchMustBeAFeatureOfTheShopAndTheTemplatesTemplatesOfTheShop(): void
    {
        self::assertSame(['feature 0: matchedFeatureId is 0 or the id of a feature of the shop'], $this->errorsOf($this->validator(), ['matched' => 99]));
        self::assertSame(['feature 0: templateIds are ids of templates of the shop'], $this->errorsOf($this->validator(), ['templates' => [3, 99]]));
    }

    public function testTheCertaintyIsBetweenZeroAndOne(): void
    {
        self::assertSame(['feature 0: the certainty is a number from 0 to 1'], $this->errorsOf($this->validator(), ['certainty' => 1.5]));
        self::assertSame(['feature 0: the certainty is a number from 0 to 1'], $this->errorsOf($this->validator(), ['certainty' => -0.1]));
        self::assertSame([], $this->errorsOf($this->validator(), ['certainty' => 1]));
    }

    public function testAnExistingFeatureIsMatchedNeverCreatedAgain(): void
    {
        $errors = $this->errorsOf($this->validator(), ['names' => [self::FR => 'COULEUR', self::DE => 'Farbe']]);

        self::assertSame(['feature 0: its name is the name of the feature 7 of the shop, which must be matched, not created again'], $errors);
        self::assertSame([], $this->errorsOf($this->validator(), ['matched' => 7, 'names' => [self::FR => 'Couleur', self::DE => 'Farbe']]), 'matching it is the way');
    }

    public function testTwoKeptFeaturesNeverShareANameOrAShopFeature(): void
    {
        self::assertSame(['feature 0: its name is already the name of another kept feature'], $this->errorsOf($this->validator(1, [], ['nom' => true]), []));
        self::assertSame(['feature 0: the feature 7 of the shop is already matched by another feature'], $this->errorsOf($this->validator(1, [], [], [7 => true]), ['matched' => 7]));

        $validator = $this->validator(2);

        self::assertContains('feature 1: its name is already the name of another kept feature', $validator(self::decision([
            ['index' => 0, 'names' => [self::FR => 'Nom', self::DE => 'A']],
            ['index' => 1, 'names' => [self::FR => 'nom', self::DE => 'B']],
        ])));
        self::assertContains('feature 1: the feature 7 of the shop is already matched by another feature', $validator(self::decision([
            ['index' => 0, 'matched' => 7, 'names' => [self::FR => 'X', self::DE => 'A']],
            ['index' => 1, 'matched' => 7, 'names' => [self::FR => 'Y', self::DE => 'B']],
        ])));
    }

    public function testOneFeatureOnlyIsKeptAmongTheSameMeasureInSeveralUnits(): void
    {
        $validator = $this->validator(3, [1, 1, null]);
        $answer = static fn (bool $first, bool $second): array => self::decision([
            ['index' => 0, 'keep' => $first, 'names' => $first ? [self::FR => 'A', self::DE => 'A'] : []],
            ['index' => 1, 'keep' => $second, 'names' => $second ? [self::FR => 'B', self::DE => 'B'] : []],
            ['index' => 2, 'names' => [self::FR => 'C', self::DE => 'C']],
        ]);

        self::assertSame(['features 0, 1 hold the same measure in different units: keep one of them'], $validator($answer(true, true)));
        self::assertSame([], $validator($answer(true, false)));
        self::assertSame([], $validator($answer(false, false)));
    }

    public function testNoMessageRepeatsATextOfTheSupplierFile(): void
    {
        $batch = [self::source('Secret supplier name', 10, ['Secret value'])];
        $validator = new DecisionValidator($batch, [self::FR], [], [], [], [null], [], []);

        $errors = $validator(['features' => [['index' => 0, 'keep' => true, 'matchedFeatureId' => 5, 'names' => [], 'templateIds' => [9], 'certainty' => 3, 'reason' => 1]]]);

        self::assertNotSame([], $errors);
        self::assertStringNotContainsString('Secret', implode(' ', $errors));
    }
}
