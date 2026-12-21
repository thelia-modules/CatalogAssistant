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

namespace CatalogAssistant\Profile;

use CatalogAssistant\Analysis\InvalidAnswer;
use CsvImporter\Mapping\CatalogField;

/**
 * A supplier file often holds the price the supplier sells at, not the price the shop sells at. A column proposed as the
 * price whose header says it is a purchase price ("Purchase price", "Prix d'achat HT", "PAHT", "Net dealer price"), and that
 * no coefficient turns into a selling price, is never taken as the selling price without the merchant saying so: its
 * question names the choice, and the model cannot be saved while the column has neither a coefficient nor an answer.
 */
final readonly class PurchasePrice
{
    /** Shown on the question of a column that looks like a purchase price */
    public const NOTE = 'This column looks like a purchase price: if it is imported as it stands, the products are sold at the price you pay. Give the coefficient that makes the selling price, or say that it already is one.';

    public const AS_IT_STANDS = 'as-is';
    public const COEFFICIENT = 'coefficient';

    /** The fields of the catalogue a price column can be proposed as */
    private const PRICE_FIELDS = [CatalogField::Price->value, CatalogField::PromoPrice->value];

    /** The lowest and the highest factor between a purchase price and a selling price: under 1 the shop sells at a loss, over 10 a figure was mistyped */
    private const MINIMUM_FACTOR = 1.0;
    private const MAXIMUM_FACTOR = 10.0;

    /** Words, with their accents folded, that say a price is the one of the supplier */
    private const PURCHASE_WORDS = [
        'achat', 'achats', 'paht', 'purchase', 'purchases', 'purchasing', 'buy', 'buying', 'cost', 'costs', 'cout', 'couts',
        'net', 'nets', 'revendeur', 'revendeurs', 'reseller', 'resellers', 'dealer', 'dealers', 'wholesale', 'gros', 'trade',
        'pro', 'revient', 'fournisseur', 'fournisseurs', 'supplier', 'suppliers', 'pa', 'pau',
    ];

    /** Words that say a price is the one the shop sells at: they win over the words above ("Prix de vente net" is a selling price) */
    private const SELLING_WORDS = [
        'vente', 'ventes', 'public', 'publics', 'retail', 'selling', 'sell', 'sale', 'sales', 'pvc', 'pvp', 'rrp', 'msrp',
        'conseille', 'conseillee', 'conseilles', 'conseillees', 'recommended',
    ];

    public function isPriceField(?string $field): bool
    {
        return \in_array($field, self::PRICE_FIELDS, true);
    }

    /**
     * True when the header says that the column holds a purchase price: a word of the supplier ("achat", "PAHT", "PrixAchat",
     * "P.A.", "buy", "trade", "prix pro", "net"), and no word of the selling price ("vente", "public", "retail", "PVC",
     * "conseillé"), which wins. The reason the AI gives for the column is not read: it repeats the question it was asked.
     */
    public function looksLikeOne(string $header): bool
    {
        $words = self::folded($header);

        return 1 !== preg_match(self::pattern(self::SELLING_WORDS), $words) && 1 === preg_match(self::pattern(self::PURCHASE_WORDS), $words);
    }

    /**
     * True when a coefficient of the model writes the price of the column: it reads the column and writes in place, or it
     * writes into the column from another one.
     *
     * @param list<array<string, mixed>> $rules
     */
    public function isPriced(string $column, array $rules): bool
    {
        foreach ($rules as $rule) {
            if (self::COEFFICIENT === ($rule['type'] ?? null) && $column === ($rule['target'] ?? $rule['column'] ?? null)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The rules with each coefficient after the rules that clean the column it reads (an "EUR" to remove, a decimal comma):
     * the importer applies the rules in the order of the profile, and a coefficient that reads "40,50 EUR" refuses the cell.
     * The order of the other rules does not change.
     *
     * @param array<int, array<string, mixed>> $rules
     *
     * @return list<array<string, mixed>>
     */
    public function coefficientsLast(array $rules): array
    {
        $rules = array_values($rules);

        do {
            $moved = false;

            foreach ($rules as $index => $rule) {
                if (self::COEFFICIENT !== ($rule['type'] ?? null)) {
                    continue;
                }

                $last = null;

                foreach ($rules as $later => $other) {
                    if ($later > $index && self::COEFFICIENT !== ($other['type'] ?? null) && (($other['column'] ?? null) === ($rule['column'] ?? null) || ($other['target'] ?? null) === ($rule['column'] ?? null))) {
                        $last = $later;
                    }
                }

                if (null !== $last) {
                    array_splice($rules, $index, 1);
                    array_splice($rules, $last, 0, [$rule]);
                    $moved = true;

                    break;
                }
            }
        } while ($moved);

        return $rules;
    }

    /**
     * The rule that turns a purchase price into a selling price, written in place: the factor, and the ending the price
     * is rounded up to when there is one (0.90 makes 72,90 of 72,05).
     *
     * @return array<string, mixed>
     *
     * @throws InvalidAnswer
     */
    public function ruleFor(string $column, mixed $factor, mixed $ending): array
    {
        $factor = \is_string($factor) ? str_replace(',', '.', trim($factor)) : '';

        if (1 !== preg_match('/^\d{1,6}(?:\.\d{1,6})?$/', $factor) || (float) $factor < self::MINIMUM_FACTOR || (float) $factor > self::MAXIMUM_FACTOR) {
            throw new InvalidAnswer('The factor is a number from 1 to 10, like 1.8.');
        }

        $rule = ['type' => self::COEFFICIENT, 'column' => $column, 'factor' => $factor];

        if (null !== $ending && '' !== trim((string) $ending)) {
            $ending = str_replace(',', '.', trim((string) $ending));

            if (1 !== preg_match('/^0?\.\d{1,6}$/', $ending)) {
                throw new InvalidAnswer('The ending is a fraction below one, like 0.90.');
            }

            $rule['ending'] = '0'.ltrim($ending, '0');
        }

        return $rule;
    }

    /**
     * @param list<array<string, mixed>> $rules
     *
     * @return list<array<string, mixed>> the rules without the coefficients that write the column in place
     */
    public function withoutCoefficientOf(string $column, array $rules): array
    {
        return array_values(array_filter($rules, static fn (array $rule): bool => !(self::COEFFICIENT === ($rule['type'] ?? null) && $column === ($rule['column'] ?? null) && !isset($rule['target']))));
    }

    /**
     * @param list<string> $words
     */
    private static function pattern(array $words): string
    {
        return '/(?<![\p{L}\p{N}])(?:'.implode('|', $words).')(?![\p{L}\p{N}])/u';
    }

    /**
     * The header in lower case without accents, with "PrixAchat" cut into words and "P.A." read as "pa".
     */
    private static function folded(string $text): string
    {
        $text = (string) preg_replace('/(?<=[\p{Ll}\p{N}])(?=\p{Lu})/u', ' ', $text);
        $text = strtr(mb_strtolower($text), ['é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'à' => 'a', 'â' => 'a', 'î' => 'i', 'ï' => 'i', 'ô' => 'o', 'ö' => 'o', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ç' => 'c']);

        return (string) preg_replace('/(?<![\p{L}\p{N}])(\p{L})\.(\p{L})\.?(?![\p{L}\p{N}])/u', '$1$2', $text);
    }
}
