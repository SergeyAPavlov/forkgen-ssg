<?php

declare(strict_types=1);

namespace ForkGen\Generate;

use ForkGen\Exceptions\ForkGenException;

/**
 * Cache of the incremental build (docs/spec.md, section 19.3).
 *
 * The cache is one JSON file in the cache directory: the format version and the
 * fingerprint of every page that was written to the output directory. HTML is not stored:
 * a page is reused only while its file is still in the output directory, so the cache can
 * never resurrect a page that --clean removed.
 *
 * A missing, unreadable or foreign cache is an empty cache, not an error — the build just
 * renders everything. Writing is atomic (a temporary file in the same directory, then a
 * rename), so an interrupted build cannot leave a truncated cache behind.
 */
final class BuildCache
{
    public const FILE = 'cache.json';

    /**
     * Format version; raising it invalidates the cache of older builds.
     */
    public const VERSION = 1;

    /**
     * @param array<string, string> $keys   page path => fingerprint
     * @param array<string, string> $loaded keys of the file the cache was loaded from
     */
    private function __construct(
        private readonly string $directory,
        private array $keys,
        private readonly array $loaded,
    ) {
    }

    public static function load(string $directory): self
    {
        $keys = [];
        $file = self::file($directory);
        $json = is_file($file) ? file_get_contents($file) : false;

        if ($json !== false) {
            /** @var mixed $data */
            $data = json_decode($json, true);

            if (is_array($data)
                && ($data['version'] ?? null) === self::VERSION
                && is_array($data['pages'] ?? null)
            ) {
                foreach ($data['pages'] as $path => $key) {
                    if (is_string($path) && is_string($key)) {
                        $keys[$path] = $key;
                    }
                }
            }
        }

        return new self($directory, $keys, $keys);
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
        if ($this->keys === $this->loaded) {
            return;
        }

        $json = json_encode(
            ['version' => self::VERSION, 'pages' => $this->keys],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );

        if ($json === false) {
            throw new ForkGenException(sprintf(
                'Cannot encode the build cache of "%s".',
                $this->directory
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

    private static function file(string $directory): string
    {
        return rtrim($directory, '/\\') . DIRECTORY_SEPARATOR . self::FILE;
    }
}
