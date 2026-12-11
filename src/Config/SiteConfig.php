<?php

declare(strict_types=1);

namespace ForkGen\Config;

use ForkGen\Exceptions\ForkGenException;

/**
 * Site configuration loaded from a PHP file that returns an array.
 *
 * The 0.2 config holds machine paths and build settings only (docs/spec.md, section 2):
 * content_dir, templates_dir and output_dir are required; routes_file defaults to
 * "routes.yaml" next to the config file; assets_dir and env are optional. The 0.3
 * incremental build adds "incremental" (default false) and "cache_dir" (default "var"
 * next to the config file).
 *
 * Relative paths are resolved against the directory of the config file, so a site
 * directory can be moved without changes. Unknown keys are rejected: a typo must not
 * be ignored silently. Directory locations are checked, because the output directory
 * must never overlap the sources (--clean would delete them).
 */
final class SiteConfig
{
    public const DEFAULT_ROUTES_FILE = 'routes.yaml';

    public const DEFAULT_CACHE_DIR = 'var';

    /** @var list<string> keys allowed in the config file */
    public const KEYS = [
        'content_dir',
        'templates_dir',
        'output_dir',
        'routes_file',
        'assets_dir',
        'env',
        'incremental',
        'cache_dir',
    ];

    /**
     * @param list<string> $env names of environment variables exposed as env.NAME
     * @param bool         $incremental reuse pages whose content key did not change;
     *                                  cache_dir is resolved by fromFile() and falls back
     *                                  to "var" next to routes_file when built by hand
     */
    public function __construct(
        public readonly string $contentDir,
        public readonly string $templatesDir,
        public readonly string $outputDir,
        public readonly string $routesFile,
        public readonly ?string $assetsDir = null,
        public readonly array $env = [],
        public readonly bool $incremental = false,
        public readonly ?string $cacheDir = null,
    ) {
    }

    /**
     * Cache directory of the incremental build (docs/spec.md, section 19.3): "cache_dir",
     * or "var" next to the config file. fromFile() always resolves it.
     */
    public function cacheDirectory(): string
    {
        return $this->cacheDir !== null && $this->cacheDir !== ''
            ? $this->cacheDir
            : dirname($this->routesFile) . DIRECTORY_SEPARATOR . self::DEFAULT_CACHE_DIR;
    }

    public static function fromFile(string $file): self
    {
        if (!is_file($file)) {
            throw new ForkGenException(sprintf('Site config file "%s" was not found.', $file));
        }

        /** @var mixed $data */
        $data = require $file;

        if (!is_array($data)) {
            throw new ForkGenException(sprintf('Site config "%s" must return an array.', $file));
        }

        $baseDir = dirname((string) (realpath($file) ?: $file));

        /** @var list<string> $errors */
        $errors = [];

        foreach (array_keys($data) as $key) {
            if (!in_array($key, self::KEYS, true)) {
                $errors[] = sprintf('Unknown config key "%s" in "%s".', $key, $file);
            }
        }

        $contentDir = self::requiredPath($data, 'content_dir', $file, $baseDir, $errors);
        $templatesDir = self::requiredPath($data, 'templates_dir', $file, $baseDir, $errors);
        $outputDir = self::requiredPath($data, 'output_dir', $file, $baseDir, $errors);

        $routesFile = self::optionalPath($data, 'routes_file', $file, $baseDir, $errors)
            ?? self::resolve($baseDir, self::DEFAULT_ROUTES_FILE);
        $assetsDir = self::optionalPath($data, 'assets_dir', $file, $baseDir, $errors);
        $cacheDir = self::optionalPath($data, 'cache_dir', $file, $baseDir, $errors)
            ?? self::resolve($baseDir, self::DEFAULT_CACHE_DIR);
        $env = self::envList($data, $file, $errors);
        $incremental = self::flag($data, 'incremental', $file, $errors);

        self::requireDirectory($contentDir, $errors);
        self::requireDirectory($templatesDir, $errors);
        self::requireDirectory($assetsDir, $errors);

        if ($contentDir !== null && $templatesDir !== null && $outputDir !== null) {
            self::checkLocations($contentDir, $templatesDir, $assetsDir, $outputDir, $cacheDir, $errors);
        }

        if ($errors !== []) {
            throw new ForkGenException(implode(PHP_EOL, $errors));
        }

        return new self(
            contentDir: (string) $contentDir,
            templatesDir: (string) $templatesDir,
            outputDir: (string) $outputDir,
            routesFile: $routesFile,
            assetsDir: $assetsDir,
            env: $env,
            incremental: $incremental,
            cacheDir: $cacheDir,
        );
    }

    /**
     * Absolute path of a block template: "post-item" becomes "<templates_dir>/post-item.html".
     * Nested names ("partials/post-item") keep their subdirectories.
     */
    public function templateFile(string $name): string
    {
        return $this->templatesDir
            . DIRECTORY_SEPARATOR
            . str_replace('/', DIRECTORY_SEPARATOR, $name)
            . '.html';
    }

    /**
     * @param array<mixed> $data
     * @param list<string> $errors
     */
    private static function requiredPath(array $data, string $key, string $file, string $baseDir, array &$errors): ?string
    {
        $value = $data[$key] ?? null;

        if (!is_string($value) || trim($value) === '') {
            $errors[] = sprintf('Site config "%s" requires a non-empty string "%s".', $file, $key);

            return null;
        }

        return self::resolve($baseDir, trim($value));
    }

    /**
     * @param array<mixed> $data
     * @param list<string> $errors
     */
    private static function optionalPath(array $data, string $key, string $file, string $baseDir, array &$errors): ?string
    {
        if (!array_key_exists($key, $data)) {
            return null;
        }

        $value = $data[$key];

        if (!is_string($value) || trim($value) === '') {
            $errors[] = sprintf('Site config "%s" requires a non-empty string "%s".', $file, $key);

            return null;
        }

        return self::resolve($baseDir, trim($value));
    }

    /**
     * @param array<mixed> $data
     * @param list<string> $errors
     *
     * @return list<string>
     */
    private static function envList(array $data, string $file, array &$errors): array
    {
        $value = $data['env'] ?? [];

        if (!is_array($value) || !array_is_list($value)) {
            $errors[] = sprintf('Site config "%s" requires a list of strings "env".', $file);

            return [];
        }

        $names = [];

        foreach ($value as $name) {
            if (!is_string($name) || trim($name) === '') {
                $errors[] = sprintf('Site config "%s" requires a list of strings "env".', $file);

                continue;
            }

            $names[] = trim($name);
        }

        return $names;
    }

    /**
     * Strict boolean flag: a value like "true" or 1 must not enable the cache silently.
     *
     * @param array<mixed> $data
     * @param list<string> $errors
     */
    private static function flag(array $data, string $key, string $file, array &$errors): bool
    {
        if (!array_key_exists($key, $data)) {
            return false;
        }

        $value = $data[$key];

        if (!is_bool($value)) {
            $errors[] = sprintf('Site config "%s" requires a boolean "%s".', $file, $key);

            return false;
        }

        return $value;
    }

    /**
     * @param list<string> $errors
     */
    private static function requireDirectory(?string $directory, array &$errors): void
    {
        if ($directory !== null && !is_dir($directory)) {
            $errors[] = sprintf('Directory "%s" does not exist.', $directory);
        }
    }

    /**
     * Location invariants of docs/spec.md, sections 2 and 19.3: the output directory and
     * the cache directory must not overlap the sources, the sources must not be nested in
     * each other, and --clean must never touch the cache or the sources at once.
     *
     * @param list<string> $errors
     */
    private static function checkLocations(
        string $contentDir,
        string $templatesDir,
        ?string $assetsDir,
        string $outputDir,
        ?string $cacheDir,
        array &$errors,
    ): void {
        /** @var array<string, string> $sources */
        $sources = ['content_dir' => $contentDir, 'templates_dir' => $templatesDir];

        if ($assetsDir !== null) {
            $sources['assets_dir'] = $assetsDir;
        }

        foreach ($sources as $key => $directory) {
            if (self::isInside($directory, $outputDir)) {
                $errors[] = sprintf('output_dir must not be inside %s.', $key);
            }

            if (self::isInside($outputDir, $directory)) {
                $errors[] = sprintf('%s must not be inside output_dir.', $key);
            }
        }

        $pairs = [['content_dir', 'templates_dir'], ['content_dir', 'assets_dir'], ['templates_dir', 'assets_dir']];

        foreach ($pairs as [$first, $second]) {
            if (!isset($sources[$first], $sources[$second])) {
                continue;
            }

            if (self::isInside($sources[$first], $sources[$second])
                || self::isInside($sources[$second], $sources[$first])
            ) {
                $errors[] = sprintf('%s and %s must not be nested.', $first, $second);
            }
        }

        if ($cacheDir === null) {
            return;
        }

        /** @var array<string, string> $locations */
        $locations = ['output_dir' => $outputDir] + $sources;

        foreach ($locations as $key => $directory) {
            if (self::isInside($directory, $cacheDir)) {
                $errors[] = sprintf('cache_dir must not be inside %s.', $key);
            }

            if (self::isInside($cacheDir, $directory)) {
                $errors[] = sprintf('%s must not be inside cache_dir.', $key);
            }
        }
    }

    private static function isInside(string $parentPath, string $path): bool
    {
        $parentPath = self::comparablePath($parentPath);
        $path = self::comparablePath($path);

        if ($path === $parentPath) {
            return true;
        }

        return str_starts_with($path, rtrim($parentPath, '/') . '/');
    }

    private static function comparablePath(string $path): string
    {
        $real = realpath($path);

        $path = str_replace('\\', '/', $real !== false ? $real : $path);
        $path = rtrim($path, '/');

        if ($path === '') {
            return '/';
        }

        return DIRECTORY_SEPARATOR === '\\' ? strtolower($path) : $path;
    }

    private static function resolve(string $baseDir, string $path): string
    {
        $isAbsolute = str_starts_with($path, '/')
            || str_starts_with($path, '\\')
            || preg_match('#^[A-Za-z]:[\\\\/]#', $path) === 1;

        return $isAbsolute
            ? $path
            : $baseDir . DIRECTORY_SEPARATOR . $path;
    }
}
