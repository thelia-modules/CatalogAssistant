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

namespace CatalogAssistant\Tests\Unit\Supplier;

use CatalogAssistant\Supplier\FileDefinition;
use CatalogAssistant\Supplier\FileLayout;
use CatalogAssistant\Supplier\InvalidSupplierModel;
use CatalogAssistant\Supplier\SupplierModelDefinition;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FileDefinitionHeaderLinesTest extends TestCase
{
    public function testAFileHasOneHeaderLineByDefaultAndTheKeyIsNotWritten(): void
    {
        $definition = FileDefinition::fromArray(['role' => 'price', 'layout' => 'wide', 'key' => 'REF']);

        self::assertSame(1, $definition->headerLines);
        self::assertArrayNotHasKey('headerLines', $definition->toArray());
    }

    public function testTwoHeaderLinesAreWrittenAndReadBack(): void
    {
        $definition = FileDefinition::fromArray(['role' => 'price', 'layout' => 'wide', 'key' => 'REF', 'headerLines' => 2]);

        self::assertSame(2, $definition->headerLines);
        self::assertSame(2, $definition->toArray()['headerLines']);
        self::assertEquals($definition, FileDefinition::fromArray($definition->toArray()));
    }

    public function testAModelCarriesTheHeaderLinesOfItsFilesThroughItsJson(): void
    {
        $data = SupplierModelDefinitionTest::example();
        $data['files'][0]['headerLines'] = 2;

        $model = SupplierModelDefinition::fromArray($data);

        self::assertSame([2, 1], array_map(static fn (FileDefinition $file): int => $file->headerLines, $model->files));
        self::assertSame(2, $model->toArray()['files'][0]['headerLines']);
        self::assertArrayNotHasKey('headerLines', $model->toArray()['files'][1]);
    }

    #[DataProvider('invalidValues')]
    public function testAnythingButOneOrTwoIsRefused(mixed $value): void
    {
        $this->expectException(InvalidSupplierModel::class);

        FileDefinition::fromArray(['role' => 'price', 'layout' => 'wide', 'key' => 'REF', 'headerLines' => $value]);
    }

    public static function invalidValues(): iterable
    {
        yield 'zero' => [0];
        yield 'three' => [3];
        yield 'negative' => [-1];
        yield 'text' => ['2'];
        yield 'decimal' => [2.0];
        yield 'boolean' => [true];
    }

    public function testTheConstructorRefusesTheSameValues(): void
    {
        $this->expectException(InvalidSupplierModel::class);

        new FileDefinition('price', FileLayout::Wide, 'REF', null, null, null, null, null, 3);
    }
}
