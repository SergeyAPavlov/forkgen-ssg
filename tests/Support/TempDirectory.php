<?php

declare(strict_types=1);

namespace ForkGen\Tests\Support;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Creates an isolated directory for a test and removes it on cleanup.
 */
trait TempDirectory
{
    private string $temporaryDirectory = '';

    protected function temporaryDirectory(): string
    {
        if ($this->temporaryDirectory === '') {
            $this->temporaryDirectory = sys_get_temp_dir()
                . DIRECTORY_SEPARATOR
                . 'forkgen-'
                . bin2hex(random_bytes(6));

            mkdir($this->temporaryDirectory, 0777, true);
        }

        return $this->temporaryDirectory;
    }

    /**
     * Writes a file with a slash-separated relative path and returns its absolute path.
     */
    protected function write(string $relativePath, string $contents): string
    {
        $file = $this->temporaryDirectory()
            . DIRECTORY_SEPARATOR
            . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);

        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0777, true);
        }

        file_put_contents($file, $contents);

        return $file;
    }

    protected function cleanupTemporaryDirectory(): void
    {
        if ($this->temporaryDirectory === '' || !is_dir($this->temporaryDirectory)) {
            return;
        }

        /** @var SplFileInfo $entry */
        foreach (new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->temporaryDirectory, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        ) as $entry) {
            // A symlink is removed as a link: isDir() follows it and rmdir() on a symlink
            // to a directory fails on Unix (ENOTDIR) and leaves the link behind.
            if ($entry->isLink() || !$entry->isDir()) {
                unlink($entry->getPathname());
            } else {
                rmdir($entry->getPathname());
            }
        }

        rmdir($this->temporaryDirectory);
        $this->temporaryDirectory = '';
    }
}
