<?php

declare(strict_types=1);

namespace ForkGen\Generate;

use ForkGen\Content\DivCache;
use ForkGen\Exceptions\ForkGenException;
use ForkGen\Log\Logger;

/**
 * Cache of the incremental build (docs/spec.md, sections 19.3 and 25.2).
 *
 * The cache is one JSON file in the cache directory: the format version, the fingerprint of
 * every page that was written to the output directory, and the fenced div names of every
 * markdown field of the content tree. HTML is not stored: a page is reused only while its
 * file is still in the output directory, so the cache can never resurrect a page that
 * --clean removed.
 *
 * The "divs" section is a cache of diagnostics only (section 25.2): it lets validation skip
 * the parse of unchanged markdown and cannot change the output. Both sections keep format
 * version 1, because raising it would throw away the page keys for a cache that only saves
 * reading: an older file without "divs" reads as an empty section, and page keys stay valid.
 *
 * A missing, unreadable or foreign cache is an empty cache, not an error — the build just
 * renders everything. With the logger of section 31.2 a broken or foreign file is a
 * "warning" record: the build goes on, but the author is not left wondering why every page
 * was rebuilt. Writing is atomic (a temporary file in the same directory, then a rename),
 * so an interrupted build cannot leave a truncated cache behind.
 */
final class BuildCache implements DivCache
{
    public const FILE = 'cache.json';

    /**
     * Format version; raising it invalidates the cache of older builds.
     */
    public const VERSION = 1;

    /** @var array<string, true> $checked div cache keys validation asked for in this build */
    private array $checked = [];

    /**
     * @param array<string, string>                                            $keys       page path => fingerprint
     * @param array<string, array{size: int, mtime: int, names: list<string>}> $divs       file path => div names
     * @param array<string, string>                                            $loaded     keys of the file the cache was loaded from
     * @param array<string, array{size: int, mtime: int, names: list<string>}> $loadedDivs divs of the file the cache was loaded from
     */
    private function __construct(
        private readonly string $directory,
        private array $keys,
        private array $divs,
        private readonly array $loaded,
        private readonly array $loadedDivs,
    ) {}

    public static function load(string $directory, ?Logger $logger = null): self
    {
        $keys = [];
        $divs = [];
        $file = self::file($directory);
        $json = is_file($file) ? file_get_contents($file) : false;

        if ($json !== false) {
            /** @var mixed $data */
            $data = json_decode($json, true);

            if (!is_array($data)) {
                $logger?->warning(sprintf('Ignoring cache "%s": it is not valid JSON.', $file));
            } elseif (($data['version'] ?? null) !== self::VERSION) {
                $logger?->warning(sprintf('Ignoring cache "%s": unknown version.', $file));
            } elseif (!is_array($data['pages'] ?? null)) {
                $logger?->warning(sprintf('Ignoring cache "%s": it has no page list.', $file));
            } else {
                foreach ($data['pages'] as $path => $key) {
                    if (is_string($path) && is_string($key)) {
                        $keys[$path] = $key;
                    }
                }

                // The section is optional: a cache of 0.3-0.6 has no "divs" and reads as empty.
                $divs = self::entries($data['divs'] ?? null);
            }
        }

        return new self($directory, $keys, $divs, $keys, $divs);
    }

    public function key(string $pagePath): ?string
    {
        return $this->keys[$pagePath] ?? null;
    }

    /**
     * True when the page was written from exactly this content and its file is still in
     * the output directory (section 19.3).
     */
    public function isFresh(string $pagePath, string $key, string $outputFile): bool
    {
        return $this->key($pagePath) === $key && is_file($outputFile);
    }

    /**
     * Div names of an unchanged markdown file (docs/spec.md, section 25.2). A hit leaves the
     * entry in place for keepDivs(); a miss keeps an outdated entry only until the loader
     * replaces it with remember(), so a build that fails before that point writes nothing.
     *
     * @return list<string>|null
     */
    public function names(string $key, int $size, int $mtime): ?array
    {
        $this->checked[$key] = true;
        $entry = $this->divs[$key] ?? null;

        return $entry !== null && $entry['size'] === $size && $entry['mtime'] === $mtime
            ? $entry['names']
            : null;
    }

    /**
     * @param list<string> $names names in order of appearance
     */
    public function remember(string $key, int $size, int $mtime, array $names): void
    {
        $this->checked[$key] = true;
        $this->divs[$key] = ['size' => $size, 'mtime' => $mtime, 'names' => $names];
    }

    /**
     * Drops the entries of files this build did not validate: a deleted or renamed markdown
     * file must not keep its record, or the section would grow forever (section 25.2).
     */
    public function keepDivs(): void
    {
        $this->divs = array_intersect_key($this->divs, $this->checked);
        ksort($this->divs, SORT_STRING);
    }

    /**
     * Replaces the cache with the pages of this build: a page that is gone or failed loses
     * its entry, so the next build renders it again (section 19.3).
     *
     * @param array<string, string> $keys page path => fingerprint
     */
    public function keep(array $keys): void
    {
        $this->keys = $keys;
    }

    /**
     * Writes the cache when it changed; the directory is created on demand.
     */
    public function save(): void
    {
        // The section is written in a stable order, so an unchanged cache is not rewritten.
        ksort($this->divs, SORT_STRING);

        if ($this->keys === $this->loaded && $this->divs === $this->loadedDivs) {
            return;
        }

        $data = ['version' => self::VERSION, 'pages' => $this->keys];

        // An empty section is left out: a build that checked no markdown file keeps the file
        // of 0.3 without a "divs" key.
        if ($this->divs !== []) {
            $data['divs'] = $this->divs;
        }

        $json = json_encode(
            $data,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );

        if ($json === false) {
            throw new ForkGenException(sprintf(
                'Cannot encode the build cache of "%s".',
                $this->directory,
            ));
        }

        if (!is_dir($this->directory) && !mkdir($this->directory, 0777, true) && !is_dir($this->directory)) {
            throw new ForkGenException(sprintf('Cannot create the cache directory "%s".', $this->directory));
        }

        $file = self::file($this->directory);
        $temporary = $file . '.' . getmypid() . '.tmp';

        if (file_put_contents($temporary, $json, LOCK_EX) === false) {
            throw new ForkGenException(sprintf('Cannot write the temporary build cache "%s".', $temporary));
        }

        if (!rename($temporary, $file)) {
            // Windows cannot always replace an existing file in one step.
            @unlink($file);

            if (!rename($temporary, $file)) {
                @unlink($temporary);

                throw new ForkGenException(sprintf('Cannot write the build cache "%s".', $file));
            }
        }
    }

    /**
     * Removes the cache file; --clean calls it before the build (section 19.3).
     */
    public static function clear(string $directory): void
    {
        $file = self::file($directory);

        if (is_file($file) && !unlink($file)) {
            throw new ForkGenException(sprintf('Cannot remove the build cache "%s".', $file));
        }
    }

    /**
     * Reads the "divs" section of section 25.2. A malformed entry is dropped, not fatal: the
     * file is then parsed again, which is what an empty cache would do anyway.
     *
     * @return array<string, array{size: int, mtime: int, names: list<string>}>
     */
    private static function entries(mixed $divs): array
    {
        if (!is_array($divs)) {
            return [];
        }

        $entries = [];

        foreach ($divs as $key => $entry) {
            if (!is_string($key) || !is_array($entry)) {
                continue;
            }

            $size = $entry['size'] ?? null;
            $mtime = $entry['mtime'] ?? null;
            $names = $entry['names'] ?? null;

            if (!is_int($size) || !is_int($mtime) || !is_array($names) || !array_is_list($names)) {
                continue;
            }

            /** @var list<string> $clean */
            $clean = [];

            foreach ($names as $name) {
                if (!is_string($name)) {
                    continue 2;
                }

                $clean[] = $name;
            }

            $entries[$key] = ['size' => $size, 'mtime' => $mtime, 'names' => $clean];
        }

        ksort($entries, SORT_STRING);

        return $entries;
    }

    private static function file(string $directory): string
    {
        return rtrim($directory, '/\\') . DIRECTORY_SEPARATOR . self::FILE;
    }
}
