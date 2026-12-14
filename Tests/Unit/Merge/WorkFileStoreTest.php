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

namespace CatalogAssistant\Tests\Unit\Merge;

use CatalogAssistant\Merge\WorkFileStore;
use CatalogAssistant\Tests\TemporaryDirectory;
use PHPUnit\Framework\TestCase;

final class WorkFileStoreTest extends TestCase
{
    use TemporaryDirectory;

    public function testAWorkFileLivesInAPrivateDirectoryUnderTheNameOfItsBatch(): void
    {
        $store = new WorkFileStore($this->directory());

        self::assertSame($this->directory().'/var/catalog-assistant/work/0123456789abcdef.csv', $store->pathFor('0123456789abcdef'));
        self::assertSame(0o700, fileperms($store->directory()) & 0o777);
    }

    public function testABatchThatIsNotItsOwnGeneratedNameCannotLeadOutOfTheDirectory(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new WorkFileStore($this->directory()))->pathFor('../../etc/passwd');
    }
}
