<?php

declare(strict_types=1);

namespace ForkGen\Serve;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Snapshot of the build inputs for the development server (docs/spec.md, section 23.2).
 *
 * The build reads the content tree, the templates, the assets, routes.yaml and the config
 * file; the watcher maps every file below those paths to "mtime:size" and compares two
 * snapshots. Polling instead of inotify: Windows has no inotify, a watcher extension would
 * be a new dependency for a development-only feature, and the snapshot of a small site is
 * cheaper than one build. The size is part of the signature because the mtime resolution
 * is one second on some file systems: an edit that changes the length of a file is always
 * visible, an edit of the same length within the same second may wait for the next change.
 *
 * A path that does not exist yet is not an error: it is simply absent from the snapshot,
 * so creating it later is reported as a change.
 */
final class TreeWatcher
{
    /** @var array<string, string> file => "mtime:size" */
    private array $snapshot;

    /**
     * @param list<string> $paths files and directories the build reads
     */
    public function __construct(private readonly array $paths)
    {
        $this->snapshot = $this->scan();
    }

    /**
     * Files that appeared, disappeared or changed since the previous poll.
     *
     * The snapshot is updated when something changed, so a second poll without edits
     * returns an empty list.
     *
     * @return list<string> absolute paths (a watched file option keeps the given form)
     */
    public function poll(): array
    {
        $current = $this->scan();
        $changed = [];

        foreach ($current as $file => $signature) {
            if (($this->snapshot[$file] ?? null) !== $signature) {
                $changed[] = $file;
            }
        }

        foreach (array_keys(array_diff_key($this->snapshot, $current)) as $file) {
            $changed[] = $file;
        }

        if ($changed === []) {
            return [];
        }

        sort($changed, SORT_STRING);
        $this->snapshot = $current;

        return $changed;
    }

    /**
     * @return array<string, string>
     */
    private function scan(): array
    {
        $this->resetStatCache();

        $snapshot = [];

        foreach ($this->paths as $path) {
            if (is_file($path)) {
                $this->add($snapshot, $path);

                continue;
            }

            if (!is_dir($path)) {
                continue;
            }

            /** @var SplFileInfo $entry */
            foreach (new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS),
                RecursiveIteratorIterator::LEAVES_ONLY,
                RecursiveIteratorIterator::CATCH_GET_CHILD,
            ) as $entry) {
                if (!$entry->isFile()) {
                    continue;
                }

                $this->add($snapshot, $entry->getPathname());
            }
        }

        ksort($snapshot, SORT_STRING);

        return $snapshot;
    }

    /**
     * PHP caches stat() results (including the realpath cache used by is_file() and
     * is_dir()) for the whole request, and the dev server is one long request: without
     * this reset a poll would keep seeing the tree of the first snapshot.
     */
    private function resetStatCache(): void
    {
        clearstatcache(true);
    }

    /**
     * @param array<string, string> $snapshot
     */
    private function add(array &$snapshot, string $file): void
    {
        $stat = @stat($file);

        if ($stat === false) {
            return;
        }

        $snapshot[$file] = $stat['mtime'] . ':' . $stat['size'];
    }
}
