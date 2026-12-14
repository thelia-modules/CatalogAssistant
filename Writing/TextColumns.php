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

namespace CatalogAssistant\Writing;

/**
 * Where the text of a field is in the columns of a profile.
 */
final readonly class TextColumns
{
    /**
     * The first column of the profile that holds the field in the default language.
     *
     * @param array<string, mixed> $profile the profile of a supplier model
     */
    public function headerOf(array $profile, string $field, string $defaultLocale): ?string
    {
        $columns = \is_array($profile['columns'] ?? null) ? $profile['columns'] : [];

        foreach ($columns as $header => $target) {
            if (!\is_array($target) || ($target['field'] ?? null) !== $field) {
                continue;
            }

            $locale = $target['locale'] ?? null;

            if (null === $locale || $defaultLocale === $locale) {
                return (string) $header;
            }
        }

        return null;
    }
}
