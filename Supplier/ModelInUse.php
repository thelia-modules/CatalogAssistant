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

namespace CatalogAssistant\Supplier;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * A model cannot be deleted, nor have its settings changed, while work that depends on it is running; the message is an
 * English text of the translation catalog of the module.
 */
#[Exclude]
final class ModelInUse extends \RuntimeException
{
    public const MESSAGE = 'This supplier model cannot be deleted while a writing, an analysis or an import is running for it.';

    public const CHANGE_MESSAGE = 'The settings of this supplier model cannot be changed while a writing, an analysis or an import is running for it.';

    public static function of(int $supplierModelId): self
    {
        return new self(self::MESSAGE, $supplierModelId);
    }

    public static function forChange(int $supplierModelId): self
    {
        return new self(self::CHANGE_MESSAGE, $supplierModelId);
    }
}
