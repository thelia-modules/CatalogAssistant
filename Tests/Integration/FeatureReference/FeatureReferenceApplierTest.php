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

namespace CatalogAssistant\Tests\Integration\FeatureReference;

use CatalogAssistant\FeatureReference\FeatureProfileBinder;
use CatalogAssistant\FeatureReference\FeatureProposal;
use CatalogAssistant\FeatureReference\FeatureProposalRepository;
use CatalogAssistant\FeatureReference\FeatureReferenceApplier;
use CatalogAssistant\FeatureReference\InvalidFeatureProposal;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use CatalogAssistant\Supplier\SupplierModelRepository;
use CatalogAssistant\Tests\Unit\FeatureReference\FeatureFixtures;
use Propel\Runtime\Propel;
use Psr\Log\AbstractLogger;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Thelia\Model\Feature;
use Thelia\Model\FeatureAv;
use Thelia\Model\FeatureAvI18nQuery;
use Thelia\Model\FeatureAvQuery;
use Thelia\Model\FeatureI18nQuery;
use Thelia\Model\FeatureQuery;
use Thelia\Model\FeatureTemplateQuery;
use Thelia\Model\Lang;
use Thelia\Model\Template;
use Thelia\Test\IntegrationTestCase;

final class FeatureReferenceApplierTest extends IntegrationTestCase
{
    use FeatureFixtures;

    private string $default;
    private string $other;

    protected function setUp(): void
    {
        parent::setUp();

        $this->default = Lang::getDefaultLanguage()->getLocale();
        $this->other = 'de_DE' === $this->default ? 'en_US' : 'de_DE';
    }

    private function applier(): FeatureReferenceApplier
    {
        return new FeatureReferenceApplier(static::getContainer()->get(EventDispatcherInterface::class), new FeatureProfileBinder(), new SupplierModelRepository(), new FeatureProposalRepository());
    }

    private function savedModel(): SupplierModelDefinition
    {
        return (new SupplierModelRepository())->save(self::model());
    }

    /**
     * @param array<string, string> $titles by locale
     * @param list<string>          $values default-language titles of the values
     */
    private function feature(array $titles, array $values = []): Feature
    {
        $feature = new Feature();
        $feature->setPosition(1);

        foreach ($titles as $locale => $title) {
            $feature->setLocale($locale)->setTitle($title);
        }

        $feature->save();

        foreach ($values as $position => $title) {
            (new FeatureAv())->setFeatureId($feature->getId())->setPosition($position + 1)->setLocale($this->default)->setTitle($title)->save();
        }

        return $feature;
    }

    private function titleOf(int $featureId, string $locale): ?string
    {
        return FeatureI18nQuery::create()->filterById($featureId)->filterByLocale($locale)->findOne()?->getTitle();
    }

    /**
     * @return array<string, int> title in the default language => id
     */
    private function valuesOf(int $featureId): array
    {
        $values = [];

        foreach (FeatureAvQuery::create()->filterByFeatureId($featureId)->find() as $value) {
            $values[(string) FeatureAvI18nQuery::create()->filterById($value->getId())->filterByLocale($this->default)->findOne()?->getTitle()] = $value->getId();
        }

        return $values;
    }

    private function valueTitle(int $valueId, string $locale): ?string
    {
        return FeatureAvI18nQuery::create()->filterById($valueId)->filterByLocale($locale)->findOne()?->getTitle();
    }

    /**
     * Color, matched with an existing feature of the shop, one new value, and a second language ticked.
     */
    private function colorProposal(int $featureId): FeatureProposal
    {
        return new FeatureProposal([$this->default, $this->other], ['Color' => self::entry(true, [$this->default => 'Couleur zz', $this->other => 'Farbe zz'], [
            'Black' => [$this->default => 'Noir zz', $this->other => 'Schwarz zz'],
            'White' => [$this->default => 'blanc zz', $this->other => 'Weiss zz'],
            'Matte' => [$this->default => 'Mat zz', $this->other => 'Matt zz'],
        ], $featureId)], [], ['Color' => ['Black| Matte']], ['Color']);
    }

    public function testAnExistingFeatureIsNeverRenamedItsValuesAreReusedAndOnlyTheMissingValueIsCreated(): void
    {
        $feature = $this->feature([$this->default => 'Couleur zz'], ['Noir zz', 'Blanc zz']);
        $features = FeatureQuery::create()->count();
        $values = FeatureAvQuery::create()->count();
        $before = $this->valuesOf($feature->getId());

        $model = $this->applier()->applyTo($this->savedModel(), $this->colorProposal($feature->getId()));

        self::assertSame($features, FeatureQuery::create()->count(), 'no feature created');
        self::assertSame('Couleur zz', $this->titleOf($feature->getId(), $this->default), 'the title in the default language is unchanged');
        self::assertSame($values + 1, FeatureAvQuery::create()->count(), 'one value created: Mat zz');
        $after = $this->valuesOf($feature->getId());
        self::assertSame($before['Noir zz'], $after['Noir zz']);
        self::assertSame($before['Blanc zz'], $after['Blanc zz'], 'blanc zz is the existing Blanc zz');
        self::assertArrayHasKey('Mat zz', $after);
        self::assertSame('Matt zz', $this->valueTitle($after['Mat zz'], $this->other));
        self::assertSame('Schwarz zz', $this->valueTitle($after['Noir zz'], $this->other), 'a language with no title gets it');

        $entry = $model->dictionaries['features']['Color'];
        self::assertSame($feature->getId(), $entry['featureId']);
        self::assertSame('Couleur zz', $entry['names'][$this->default]);
        self::assertSame('Blanc zz', $entry['values']['White'][$this->default], 'the dictionary holds the title as the shop stores it');
    }

    public function testAnAnswerWrittenInTheModelWhileTheProposalIsAppliedIsKept(): void
    {
        $models = new SupplierModelRepository();
        $saved = $this->savedModel();
        $feature = $this->feature([$this->default => 'Couleur zz'], ['Noir zz']);
        $proposalId = (new FeatureProposalRepository())->save((int) $saved->id, $this->colorProposal($feature->getId()))->id;
        $connection = Propel::getWriteConnection('TheliaMain');
        $connection->useDebug(true);
        $connection->setLogger(new class(static fn () => $models->save($saved->withChanges(['dictionaries' => ['families' => ['BOOTS' => 'Boots zz']] + $saved->dictionaries]))) extends AbstractLogger {
            public function __construct(private ?\Closure $write)
            {
            }

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                if (null !== $this->write && str_contains((string) $message, 'FOR UPDATE')) {
                    [$write, $this->write] = [$this->write, null];
                    $write();
                }
            }
        });

        try {
            $updated = $this->applier()->apply($proposalId);
        } finally {
            $connection->useDebug(false);
        }

        self::assertSame('Boots zz', $updated->dictionaries['families']['BOOTS'] ?? null);
        self::assertArrayHasKey('Color', $updated->dictionaries['features']);
    }

    public function testTheDictionaryHoldsTheTitleOfTheShopWhenTheProposalWritesItAnotherWay(): void
    {
        $feature = $this->feature([$this->default => 'Couleur zz']);
        $proposal = new FeatureProposal([$this->default], ['Color' => self::entry(true, [$this->default => 'COULEUR ZZ'], [], $feature->getId())], [], [], ['Color']);

        $model = $this->applier()->applyTo($this->savedModel(), $proposal);

        self::assertSame('Couleur zz', $model->dictionaries['features']['Color']['names'][$this->default]);
        self::assertSame('Couleur zz', $this->titleOf($feature->getId(), $this->default));
    }

    public function testATitleAlreadyWrittenInALanguageIsNeverReplaced(): void
    {
        $feature = $this->feature([$this->default => 'Couleur zz', $this->other => 'Eigene Farbe zz'], ['Noir zz']);
        $black = $this->valuesOf($feature->getId())['Noir zz'];
        (new \Thelia\Model\FeatureAvI18n())->setId($black)->setLocale($this->other)->setTitle('Eigenes Schwarz zz')->save();

        $this->applier()->applyTo($this->savedModel(), $this->colorProposal($feature->getId()));

        self::assertSame('Eigene Farbe zz', $this->titleOf($feature->getId(), $this->other));
        self::assertSame('Eigenes Schwarz zz', $this->valueTitle($black, $this->other));
    }

    public function testAnEmptyTitleInALanguageIsFilled(): void
    {
        $feature = $this->feature([$this->default => 'Couleur zz']);
        (new \Thelia\Model\FeatureI18n())->setId($feature->getId())->setLocale($this->other)->setTitle('')->setDescription('Kept description')->save();

        $this->applier()->applyTo($this->savedModel(), $this->colorProposal($feature->getId()));

        self::assertSame('Farbe zz', $this->titleOf($feature->getId(), $this->other));
        self::assertSame('Kept description', FeatureI18nQuery::create()->filterById($feature->getId())->filterByLocale($this->other)->findOne()->getDescription(), 'what else the language holds is kept');
    }

    public function testANewFeatureIsCreatedWithItsTranslationsItsValuesAndItsTemplates(): void
    {
        $template = new Template();
        $template->setLocale($this->default)->setName('Helmet zz')->save();
        $features = FeatureQuery::create()->count();
        $entry = self::entry(true, [$this->default => 'Matière zz', $this->other => 'Material zz'], ['Leather' => [$this->default => 'Cuir zz', $this->other => 'Leder zz']], null, 'ai', [$template->getId()]);

        $model = $this->applier()->applyTo($this->savedModel(), new FeatureProposal([$this->default, $this->other], ['Material' => $entry], [], [], ['Material']));

        self::assertSame($features + 1, FeatureQuery::create()->count());
        $id = $model->dictionaries['features']['Material']['featureId'];
        self::assertNotNull($id);
        self::assertSame('Matière zz', $this->titleOf($id, $this->default));
        self::assertSame('Material zz', $this->titleOf($id, $this->other));
        self::assertSame(['Cuir zz'], array_keys($this->valuesOf($id)));
        self::assertSame(1, FeatureTemplateQuery::create()->filterByFeatureId($id)->count(), 'attached to the template asked, not to every template');
        self::assertSame($template->getId(), FeatureTemplateQuery::create()->filterByFeatureId($id)->findOne()->getTemplateId());
        self::assertSame('Leder zz', $this->valueTitle($this->valuesOf($id)['Cuir zz'], $this->other));
    }

    public function testApplyingTwiceCreatesNothingTwice(): void
    {
        $template = new Template();
        $template->setLocale($this->default)->setName('Helmet zz')->save();
        $entry = self::entry(true, [$this->default => 'Matière zz'], ['Leather' => [$this->default => 'Cuir zz']], null, 'ai', [$template->getId()]);
        $proposal = new FeatureProposal([$this->default], ['Material' => $entry], [], [], ['Material']);
        $model = $this->applier()->applyTo($this->savedModel(), $proposal);
        $features = FeatureQuery::create()->count();
        $values = FeatureAvQuery::create()->count();

        $again = $this->applier()->applyTo($model, $proposal);

        self::assertSame($features, FeatureQuery::create()->count());
        self::assertSame($values, FeatureAvQuery::create()->count());
        self::assertSame(1, FeatureTemplateQuery::create()->filterByFeatureId($again->dictionaries['features']['Material']['featureId'])->count());
        self::assertSame($model->dictionaries['features']['Material']['featureId'], $again->dictionaries['features']['Material']['featureId']);
    }

    public function testADroppedFeatureCreatesNothingAndIsRecordedAsDropped(): void
    {
        $features = FeatureQuery::create()->count();

        $model = $this->applier()->applyTo($this->savedModel(), new FeatureProposal([$this->default], ['Pallet' => self::entry(false)], [], [], ['Pallet']));

        self::assertSame($features, FeatureQuery::create()->count());
        self::assertFalse($model->dictionaries['features']['Pallet']['keep']);
    }

    public function testTheModelFollowsTheDecisionsInItsDictionaryItsProfileAndItsPivot(): void
    {
        $feature = $this->feature([$this->default => 'Couleur zz'], ['Noir zz']);

        $model = $this->applier()->applyTo($this->savedModel(), $this->colorProposal($feature->getId()));
        $found = (new SupplierModelRepository())->find($model->id);

        self::assertSame($model->toArray(), $found->toArray(), 'the model is saved');
        self::assertSame(['field' => 'feature', 'name' => 'Couleur zz'], $found->profile['columns']['Color']);
        $rules = $found->profile['rules'];
        $rule = end($rules);
        self::assertSame('Color', $rule['column']);
        self::assertSame('Noir zz', $rule['values']['Black']);
        self::assertSame('Noir zz|Mat zz', $rule['values']['Black| Matte']);
        self::assertContains('Color', $found->files[1]->keep);
    }

    public function testAnExistingFeatureOfTheDictionaryFollowsTheTitleItHasInTheShopNow(): void
    {
        $feature = $this->feature([$this->default => 'Teinte zz']);
        $model = self::model(['Color' => self::entry(true, [$this->default => 'Couleur zz'], [], $feature->getId())]);
        $saved = (new SupplierModelRepository())->save($model);

        $updated = $this->applier()->applyTo($saved, new FeatureProposal([$this->default], [], [], [], ['Color']));

        self::assertSame('Teinte zz', $updated->dictionaries['features']['Color']['names'][$this->default]);
        self::assertSame('Teinte zz', $updated->profile['columns']['Color']['name']);
    }

    public function testNothingIsWrittenWhenOneEntryCannotBeApplied(): void
    {
        $features = FeatureQuery::create()->count();
        $good = self::entry(true, [$this->default => 'Matière zz'], ['Leather' => [$this->default => 'Cuir zz']]);
        $gone = self::entry(true, [$this->default => 'Gone zz'], [], 99999999);
        $saved = $this->savedModel();

        try {
            $this->applier()->applyTo($saved, new FeatureProposal([$this->default], ['Material' => $good, 'Gone' => $gone], [], [], ['Material', 'Gone']));
            self::fail('The proposal must be refused');
        } catch (InvalidFeatureProposal) {
            self::assertSame($features, FeatureQuery::create()->count(), 'the first feature is not created');
            self::assertSame($saved->toArray(), (new SupplierModelRepository())->find($saved->id)->toArray());
        }
    }

    public function testATemplateThatDoesNotExistAnyMoreRefusesTheProposalBeforeAnyCreation(): void
    {
        $features = FeatureQuery::create()->count();

        $this->expectException(InvalidFeatureProposal::class);

        try {
            $this->applier()->applyTo($this->savedModel(), new FeatureProposal([$this->default], ['Material' => self::entry(true, [$this->default => 'Matière zz'], [], null, 'ai', [99999999])]));
        } finally {
            self::assertSame($features, FeatureQuery::create()->count());
        }
    }

    public function testAStoredProposalIsAppliedOnceAndThenFinal(): void
    {
        $proposals = new FeatureProposalRepository();
        $model = $this->savedModel();
        $stored = $proposals->save($model->id, new FeatureProposal([$this->default], ['Material' => self::entry(true, [$this->default => 'Matière zz'])], [], [], ['Material']));

        $applied = $this->applier()->apply($stored->id);

        self::assertNotNull($applied->dictionaries['features']['Material']['featureId']);
        self::assertSame('applied', $proposals->find($stored->id)->status);

        $this->expectException(InvalidFeatureProposal::class);
        $this->applier()->apply($stored->id);
    }
}
