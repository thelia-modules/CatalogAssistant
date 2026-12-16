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
 * What a field of the catalog is called for the merchant, in the language of the interface: the names the mapping screen
 * of the importer uses, followed by the name of the feature or the attribute and the language of the text when there are.
 */
final readonly class FieldLabel
{
    private const DOMAIN = 'catalogassistant.bo.default-twig';
    private const IMPORTER_DOMAIN = 'csvimporter.bo.default-twig';

    private LanguageName $languages;

    public function __construct(private TranslatorInterface $translator, ?LanguageName $languages = null)
    {
        $this->languages = $languages ?? new LanguageName($translator);
    }

    public function of(string $field, ?string $name = null, ?string $locale = null): string
    {
        if ('ignore' === $field) {
            return $this->translator->trans('Ignored', [], self::DOMAIN);
        }

        $key = 'field.'.$field;
        $label = $this->translator->trans($key, [], self::IMPORTER_DOMAIN);
        $label = $label === $key ? $field : $label;
        $name = null === $name || '' === trim($name) ? null : $name;
        $locale = null === $locale || '' === $locale ? null : $this->languages->of($locale);

        return match (true) {
            null !== $name && null !== $locale => $this->translator->trans('%field% "%name%" (%locale%)', ['%field%' => $label, '%name%' => $name, '%locale%' => $locale], self::DOMAIN),
            null !== $name => $this->translator->trans('%field% "%name%"', ['%field%' => $label, '%name%' => $name], self::DOMAIN),
            null !== $locale => $this->translator->trans('%field% (%locale%)', ['%field%' => $label, '%locale%' => $locale], self::DOMAIN),
            default => $label,
        };
    }

    /**
     * @param array<string, mixed> $answer the answer of a question about a column: {"field", "name", "locale"}
     */
    public function ofAnswer(array $answer): string
    {
        return $this->of((string) ($answer['field'] ?? ''), isset($answer['name']) ? (string) $answer['name'] : null, isset($answer['locale']) ? (string) $answer['locale'] : null);
    }
}
