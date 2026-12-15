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

namespace CatalogAssistant\Deposit;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Where the files of the deposits live: one folder per deposit under `var/catalog-assistant/deposits`, named by 32
 * hexadecimal characters. A path that is not in such a folder is never written to nor removed from.
 */
final readonly class DepositFolders
{
    public function __construct(
        #[Autowire('%kernel.project_dir%')] private string $projectDirectory,
    ) {
    }

    public function root(): string
    {
        return $this->projectDirectory.'/var/catalog-assistant/deposits';
    }

    /**
     * @return string|null the folder of the store that holds the file, null for a file anywhere else
     */
    public function ownDirectoryOf(string $path): ?string
    {
        $directory = \dirname($path);

        if (\dirname($directory) !== $this->root() || 1 !== preg_match('/^[a-f0-9]{32}$/', basename($directory)) || is_link($directory)) {
            return null;
        }

        return $directory;
    }
}
