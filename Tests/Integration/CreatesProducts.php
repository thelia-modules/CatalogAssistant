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

namespace CatalogAssistant\Tests\Integration;

use Thelia\Model\Product;

trait CreatesProducts
{
    private function createProduct(string $reference, bool $visible = false): int
    {
        $product = (new Product())->setRef($reference)->setVisible($visible ? 1 : 0)->setPosition(1);
        $product->save();

        return $product->getId();
    }
}
