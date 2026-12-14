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

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * The texts of one sheet in one language, by field. A field the sheet does not have is absent.
 */
#[Exclude]
final readonly class SheetTexts
{
    public const TITLE = 'title';
    public const CHAPO = 'chapo';
    public const DESCRIPTION = 'description';
    public const META_TITLE = 'meta_title';
    public const META_DESCRIPTION = 'meta_description';
    public const FIELDS = [self::TITLE, self::CHAPO, self::DESCRIPTION, self::META_TITLE, self::META_DESCRIPTION];
    public const MAXIMUM_TITLE_LENGTH = 255;
    public const MAXIMUM_META_TITLE_LENGTH = 65;
    public const MAXIMUM_META_DESCRIPTION_LENGTH = 155;

    /**
     * @param array<string, string> $values
     */
    public function __construct(public array $values)
    {
    }

    public function get(string $field): ?string
    {
        return $this->values[$field] ?? null;
    }
}
