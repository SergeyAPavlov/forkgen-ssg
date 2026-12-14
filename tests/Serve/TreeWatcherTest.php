<?php

declare(strict_types=1);

namespace ForkGen\Tests\Serve;

use ForkGen\Serve\TreeWatcher;
use ForkGen\Tests\Support\TempDirectory;
use PHPUnit\Framework\TestCase;

/**
 * Polling watcher of docs/spec.md, section 23.2: a snapshot of "file → mtime:size", and
 * every poll names the files that appeared, changed or disappeared.
 */
final class TreeWatcherTest extends TestCase
{
    use TempDirectory;

    protected function tearDown(): void
    {
        $this->cleanupTemporaryDirectory();
    }

    public function testSnapshotWithoutChangesReportsNothing(): void
    {
        $this->write('content/title.md', "# Home\n");
        $watcher = new TreeWatcher([$this->path('content')]);

        self::assertSame([], $watcher->poll());
        self::assertSame([], $watcher->poll());
    }

    public function testEditedFileIsReportedOnce(): void
    {
        $file = $this->write('content/title.md', "# Home\n");
        $watcher = new TreeWatcher([$this->path('content')]);

        // The size is part of the signature: the edit is visible even when the coarse
        // mtime of the file system did not move.
        file_put_contents($file, "# Home again\n");

        self::assertSame([$file], $watcher->poll());
        self::assertSame([], $watcher->poll());
    }

    public function testCreatedAndDeletedFilesAreReported(): void
    {
        $this->write('content/title.md', "# Home\n");
        $watcher = new TreeWatcher([$this->path('content')]);

        $added = $this->write('content/about/title.md', "# About\n");

        self::assertSame([$added], $watcher->poll());

        unlink($added);

        self::assertSame([$added], $watcher->poll());
    }

    public function testDeletedDirectoryReportsItsFiles(): void
    {
        $file = $this->write('content/about/title.md', "# About\n");
        $watcher = new TreeWatcher([$this->path('content')]);

        unlink($file);
        rmdir($this->path('content/about'));

        self::assertSame([$file], $watcher->poll());
    }

    public function testSeveralChangesComeSorted(): void
    {
        $this->write('content/a.md', "a\n");
        $this->write('content/b.md', "b\n");
        $watcher = new TreeWatcher([$this->path('content')]);

        file_put_contents($this->path('content/b.md'), "bb\n");
        file_put_contents($this->path('content/a.md'), "aa\n");

        self::assertSame(
            [$this->path('content/a.md'), $this->path('content/b.md')],
            $watcher->poll(),
        );
    }

    /**
     * The routes file and the config file are watched as single files, and a missing one
     * is not an error: it simply appears in the snapshot when it is created.
     */
    public function testFileOptionIsWatchedAndMayBeMissing(): void
    {
        $watcher = new TreeWatcher([$this->path('routes.yaml')]);

        self::assertSame([], $watcher->poll());

        $routes = $this->write('routes.yaml', "routes: []\n");

        self::assertSame([$routes], $watcher->poll());

        file_put_contents($routes, "routes: []\n# changed\n");

        self::assertSame([$routes], $watcher->poll());
    }

    private function path(string $relative): string
    {
        return $this->temporaryDirectory() . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
    }
}
