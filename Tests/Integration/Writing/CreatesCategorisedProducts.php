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

namespace CatalogAssistant\Tests\Integration\Writing;

use Thelia\Model\Category;
use Thelia\Model\Product;

trait CreatesCategorisedProducts
{
    private ?int $categoryId = null;

    private function category(): int
    {
        if (null === $this->categoryId) {
            $category = (new Category())->setParent(0)->setVisible(1)->setPosition(1)->setLocale('fr_FR')->setTitle('Writing tests');
            $category->save();
            $this->categoryId = $category->getId();
        }

        return $this->categoryId;
    }

    private function createCategorisedProduct(string $reference, bool $visible = false, ?string $title = null): int
    {
        $product = (new Product())->setRef($reference)->setVisible($visible ? 1 : 0)->setPosition(1);

        if (null !== $title) {
            $product->setLocale('fr_FR')->setTitle($title);
        }

        $product->save();
        $product->setDefaultCategory($this->category());

        return $product->getId();
    }
}
