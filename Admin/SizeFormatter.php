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

use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Sizes as the language of the interface writes them: its decimal mark and its unit (o, Ko, Mo, Go in French).
 */
final readonly class SizeFormatter
{
    private const DOMAIN = 'catalogassistant.bo.default-twig';
    private const UNITS = ['B', 'KB', 'MB', 'GB'];

    public function __construct(private TranslatorInterface $translator)
    {
    }

    /**
     * @return list<string>
     */
    private function units(): array
    {
        return array_map(fn (string $unit): string => $this->translator->trans($unit, [], self::DOMAIN), self::UNITS);
    }

    public function format(int|float $bytes, int $precision = 1): string
    {
        $value = (float) $bytes;
        $unit = 0;

        while ($value >= 1024 && $unit < \count(self::UNITS) - 1) {
            $value /= 1024;
            ++$unit;
        }

        return $this->number($value, 0 === $unit ? 0 : $precision).' '.$this->units()[$unit];
    }

    /**
     * A number in the megabytes the texts of the screens count in, without the unit they write themselves.
     */
    public function megabytes(int|float $bytes): string
    {
        return $this->number($bytes / 1024 ** 2, 2);
    }

    private function number(float $value, int $precision): string
    {
        $formatter = new \NumberFormatter($this->translator->getLocale(), \NumberFormatter::DECIMAL);
        $formatter->setAttribute(\NumberFormatter::MAX_FRACTION_DIGITS, $precision);
        $formatter->setAttribute(\NumberFormatter::GROUPING_USED, 0);

        return (string) $formatter->format($value);
    }
}
