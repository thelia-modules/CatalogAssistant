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

namespace CatalogAssistant\Tests;

trait TemporaryDirectory
{
    private ?string $temporaryDirectory = null;

    protected function tearDown(): void
    {
        if (null !== $this->temporaryDirectory) {
            foreach (glob($this->temporaryDirectory.'/{,var/catalog-assistant/work/}*', \GLOB_BRACE) ?: [] as $file) {
                is_file($file) && unlink($file);
            }

            foreach ([$this->temporaryDirectory.'/var/catalog-assistant/work', $this->temporaryDirectory.'/var/catalog-assistant', $this->temporaryDirectory.'/var', $this->temporaryDirectory] as $directory) {
                is_dir($directory) && @rmdir($directory);
            }

            $this->temporaryDirectory = null;
        }

        parent::tearDown();
    }

    private function directory(): string
    {
        if (null === $this->temporaryDirectory) {
            $this->temporaryDirectory = sys_get_temp_dir().'/catalog-assistant-'.bin2hex(random_bytes(6));
            mkdir($this->temporaryDirectory, 0o700);
        }

        return $this->temporaryDirectory;
    }

    private function writeFile(string $name, string $content): string
    {
        $path = $this->directory().'/'.$name;
        file_put_contents($path, $content);

        return $path;
    }
}
