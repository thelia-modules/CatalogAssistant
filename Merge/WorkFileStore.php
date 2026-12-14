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

namespace CatalogAssistant\Merge;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Where the work files live: outside the document root, readable by the web user only.
 */
final readonly class WorkFileStore
{
    public function __construct(
        #[Autowire('%kernel.project_dir%')] private string $projectDirectory,
    ) {
    }

    public function directory(): string
    {
        $directory = $this->projectDirectory.'/var/catalog-assistant/work';

        if (!is_dir($directory) && !@mkdir($directory, 0o700, true) && !is_dir($directory)) {
            throw new \RuntimeException('The work directory cannot be created');
        }

        return $directory;
    }

    public function pathFor(string $batch): string
    {
        if (1 !== preg_match('/^[a-f0-9]{16}$/', $batch)) {
            throw new \InvalidArgumentException('A batch is 16 hexadecimal characters');
        }

        return $this->directory().'/'.$batch.'.csv';
    }
}
