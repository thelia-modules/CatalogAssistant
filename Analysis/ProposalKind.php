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

namespace CatalogAssistant\Analysis;

/**
 * What a proposal of the AI is about. Each kind has a sentence for the merchant, a key of the translation
 * domain "catalogassistant.bo.default-twig" with its parameters between percent signs.
 */
enum ProposalKind: string
{
    case Column = 'column';
    case Rule = 'rule';
    case Grouping = 'grouping';
    case SkippedLine = 'skipped_line';
    case DefaultCategory = 'default_category';
    case Family = 'family';
    case AttributeValue = 'attribute_value';
    case Reference = 'reference';

    public function template(bool $creates = false): string
    {
        return match ($this) {
            self::Column => 'The column "%column%" holds: %target%',
            self::Rule => 'Apply this rule to the column "%column%": %description%',
            self::Grouping => 'Gather the lines into products by: %description%',
            self::SkippedLine => 'Leave out the line "%value%" of the column "%column%": %description%',
            self::DefaultCategory => 'Put the products in the category "%category%" when nothing says better',
            self::Family => $creates ? 'Create the category "%category%" for the family "%value%"' : 'Put the family "%value%" in the category "%category%"',
            self::AttributeValue => 'The value "%value%" of the attribute "%attribute%" is not known in the shop: use "%target%"',
            self::Reference => $creates ? 'Create the category "%category%" for the products of the reference "%value%"' : 'Put the products of the reference "%value%" in the category "%category%"',
        };
    }

    /**
     * The sentence of a value the AI gave no usable answer for. Only values of a column have one.
     */
    public function unansweredTemplate(): string
    {
        return match ($this) {
            self::Family => 'In which category does the family "%value%" go?',
            self::Reference => 'In which category do the products of the reference "%value%" (%title%) go?',
            self::AttributeValue => 'Which value of the attribute "%attribute%" is "%value%"?',
            default => $this->template(),
        };
    }

    /**
     * @return list<string>
     */
    public static function templates(): array
    {
        $templates = [];

        foreach (self::cases() as $kind) {
            $templates[] = $kind->template(false);
            $templates[] = $kind->template(true);
            $templates[] = $kind->unansweredTemplate();
        }

        return array_values(array_unique($templates));
    }

    /**
     * True when an answer already given can be given again: it only sets an entry of the profile or of a dictionary, so a
     * new answer replaces the old one without leaving a trace. A rule, a grouping or a line left out, once accepted, adds
     * to the profile, and nothing takes it back.
     */
    public function isRevisable(): bool
    {
        return !\in_array($this, [self::Rule, self::Grouping, self::SkippedLine], true);
    }

    /**
     * True for the proposals that are about values of a column: a value passed without an answer touches the lines that hold it.
     */
    public function isAboutAValue(): bool
    {
        return \in_array($this, [self::Family, self::AttributeValue, self::Reference], true);
    }

    /**
     * True when the answer picks a category or a value of the shop, the default category included.
     */
    public function choosesInTheShop(): bool
    {
        return self::DefaultCategory === $this || $this->isAboutAValue();
    }
}
