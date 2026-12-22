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

namespace CatalogAssistant\Tests\Unit\Admin;

use CatalogAssistant\Admin\FieldLabel;
use CsvImporter\Mapping\CatalogField;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\Loader\ArrayLoader;
use Symfony\Component\Translation\Translator;

/**
 * A field is named the way the mapping screen of the importer names it, with the name of the feature or attribute and the
 * language of the text when there are, in both languages of the interface.
 */
final class FieldLabelTest extends TestCase
{
    private const MODULE = __DIR__.'/../../..';

    #[DataProvider('labels')]
    public function testAFieldIsNamedInTheLanguageOfTheInterface(string $locale, string $field, ?string $name, ?string $locale2, string $expected): void
    {
        self::assertSame($expected, $this->translated($locale)->of($field, $name, $locale2));
    }

    /**
     * @return iterable<string, array{string, string, ?string, ?string, string}>
     */
    public static function labels(): iterable
    {
        yield 'price in French' => ['fr_FR', 'price', null, null, 'Prix'];
        yield 'price in English' => ['en_US', 'price', null, null, 'Price'];
        yield 'brand' => ['fr_FR', 'brand', null, null, 'Marque'];
        yield 'category' => ['fr_FR', 'category', null, null, 'Catégorie'];
        yield 'title with its language' => ['fr_FR', 'title', null, 'fr_FR', 'Titre (Français)'];
        yield 'title with its language in English' => ['en_US', 'title', null, 'fr_FR', 'Title (French)'];
        yield 'a language nobody knows stays as it is' => ['fr_FR', 'title', null, 'zz_ZZ', 'Titre (zz_ZZ)'];
        yield 'feature with its name' => ['fr_FR', 'feature', 'Material', null, 'Caractéristique « Material »'];
        yield 'feature with its name in English' => ['en_US', 'feature', 'Material', null, 'Feature "Material"'];
        yield 'attribute with its name and language' => ['fr_FR', 'attribute', 'Taille', 'fr_FR', 'Attribut « Taille » (Français)'];
        yield 'an empty name is no name' => ['fr_FR', 'feature', '  ', '', 'Caractéristique'];
        yield 'left out' => ['fr_FR', 'ignore', null, null, 'Ignorée'];
        yield 'a field the importer does not know is kept as it is' => ['fr_FR', 'mystery', null, null, 'mystery'];
    }

    public function testAnAnswerIsReadWithItsNameAndItsLanguage(): void
    {
        self::assertSame('Caractéristique « Material » (Anglais)', $this->translated('fr_FR')->ofAnswer(['field' => 'feature', 'name' => 'Material', 'locale' => 'en_US']));
        self::assertSame('Prix', $this->translated('fr_FR')->ofAnswer(['field' => 'price', 'name' => null, 'locale' => null]));
    }

    public function testEveryFieldOfTheCatalogHasALabelInBothLanguages(): void
    {
        foreach (['fr_FR', 'en_US'] as $locale) {
            $labels = $this->translated($locale);

            foreach (CatalogField::cases() as $field) {
                self::assertNotSame($field->value, $labels->of($field->value), $locale.': '.$field->value);
            }
        }
    }

    private function translated(string $locale): FieldLabel
    {
        $translator = new Translator($locale);
        $translator->addLoader('array', new ArrayLoader());
        // The importer is not always installed next to this module.
        $importer = \dirname((string) (new \ReflectionClass(CatalogField::class))->getFileName(), 2);

        foreach (['fr_FR', 'en_US'] as $language) {
            $translator->addResource('array', require self::MODULE.'/I18n/backOffice/default-twig/'.$language.'.php', $language, 'catalogassistant.bo.default-twig');
            $translator->addResource('array', require $importer.'/I18n/backOffice/default-twig/'.$language.'.php', $language, 'csvimporter.bo.default-twig');
        }

        return new FieldLabel($translator);
    }
}
