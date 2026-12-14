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

namespace CatalogAssistant\FeatureReference;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * A mapping table the module cannot use. The template is an English sentence for the merchant, a key of the translation
 * domain "catalogassistant.bo.default-twig"; a line number or a locale is given apart in the parameters.
 */
#[Exclude]
final class InvalidMappingTable extends \RuntimeException
{
    /**
     * @param array<string, string> $parameters
     */
    public function __construct(public readonly string $template, public readonly array $parameters = [], ?\Throwable $previous = null)
    {
        parent::__construct(strtr($template, $parameters), 0, $previous);
    }
}
