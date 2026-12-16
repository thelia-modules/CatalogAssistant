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

namespace CatalogAssistant\Admin;

use Symfony\Contracts\Translation\LocaleAwareInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * What the AI cost, as a sum of money in the language of the interface: two decimals, and "< 0.01" for a sum under a cent
 * (the AI prices things in fractions of a cent, and a sum of zero is not told apart from a sum too small to show). The
 * AI is paid in US dollars.
 */
final readonly class CostFormatter
{
    private const CURRENCY = 'USD';
    private const SYMBOL = '$';

    public function __construct(private TranslatorInterface $translator)
    {
    }

    public function format(?string $cost): string
    {
        $cost = null === $cost ? '' : trim($cost);

        if (1 !== preg_match('/^\d+(\.\d+)?$/', $cost) || !class_exists(\NumberFormatter::class)) {
            return $cost;
        }

        $formatter = new \NumberFormatter($this->translator instanceof LocaleAwareInterface ? $this->translator->getLocale() : 'en_US', \NumberFormatter::CURRENCY);
        $formatter->setTextAttribute(\NumberFormatter::CURRENCY_CODE, self::CURRENCY);
        $formatter->setSymbol(\NumberFormatter::CURRENCY_SYMBOL, self::SYMBOL);

        if (1 === bccomp($cost, '0', 6) && -1 === bccomp($cost, '0.01', 6)) {
            return '< '.$formatter->format(0.01);
        }

        return (string) $formatter->format((float) bcadd(bcadd($cost, '0.005', 3), '0', 2));
    }
}
