<?php

declare(strict_types=1);

namespace ForkGen\Config;

use ForkGen\Exceptions\ForkGenException;
use ForkGen\Hook\Hooks;
use ForkGen\Log\LogLevel;
use ForkGen\Support\Path;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Site configuration loaded from a PHP file that returns an array.
 *
 * The 0.2 config holds machine paths and build settings only (docs/spec.md, section 2):
 * content_dir, templates_dir and output_dir are required; routes_file defaults to
 * "routes.yaml" next to the config file; assets_dir and env are optional. The 0.3
 * incremental build adds "incremental" (default false) and "cache_dir" (default "var"
 * next to the config file). The 0.4 link addressing adds "base_path" (default "/", the
 * URL prefix of a build deployed below the domain root) and "url_style" (default
 * "absolute"; section 22.3). The name of "assets_dir" is a URL segment too: the directory
 * lands in "<output>/<basename>/" (section 10.3) and "site.assets_url" points at it, so
 * the name is checked like a "base_path" segment (section 22.4). The 0.9 language versions
 * add "languages" (section 27.2): the first code is the default language, which keeps the
 * URLs it had, every other code prefixes the URL of its version.
 *
 * Relative paths are resolved against the directory of the config file, so a site
 * directory can be moved without changes. Unknown keys are rejected: a typo must not
 * be ignored silently. Directory locations are checked, because the output directory
 * must never overlap the sources (--clean would delete them).
 *
 * The 1.1 config chain splits the file: "extends" names the parent file of the same
 * directory and a child wins over its parent key by key (section 2). Every file of a
 * chain lives in one directory, so "relative to the config directory" means the same
 * thing in all of them.
 *
 * The 1.2 mockups add "mockups_dir" (section 29.2): the directory "forkgen mockups"
 * compiles into templates of templates_dir. The key is optional and its existence is not
 * checked here: "build" never reads the mockups, so a missing or forgotten mockups
 * directory must not break it. Only the type and the location invariants are checked, so
 * the failure belongs to the "mockups" command.
 *
 * The 1.4 logging adds "log" (section 31.3): the stderr threshold "level" (default
 * "report") and the files of "files", each with an explicit list of the levels it receives.
 * A log file may not be inside output_dir: --clean must never delete a log and the site
 * must never serve one. A child config that sets "log" replaces the whole key of its
 * parent, like every other key of the chain (section 2).
 *
 * The 2.0 release adds "hooks" (section 36.2) and "data_dir" (section 37.2). "hooks" is a
 * map of hook name => path of a ".php" file that returns an anonymous function; the names
 * are the closed set of Hook\Hooks::NAMES, a child config replaces the whole map. The file
 * itself is required at the start of a build (HookLoader), so the config checks only the
 * name, the string and the extension; a hook file must not be inside output_dir, for the
 * same reason as a log file. "data_dir" is an optional directory of data files: it is a
 * source like assets_dir — it must exist, it joins the location invariants and --clean
 * never deletes it.
 */
final class SiteConfig
{
    public const DEFAULT_ROUTES_FILE = 'routes.yaml';

    public const DEFAULT_CACHE_DIR = 'var';

    /** @var list<string> extensions of a config file: a chain can mix both (section 2) */
    public const EXTENSIONS = ['php', 'yaml', 'yml'];

    /** @var list<string> keys allowed in the config file */
    public const KEYS = [
        'extends',
        'content_dir',
        'templates_dir',
        'output_dir',
        'routes_file',
        'assets_dir',
        'mockups_dir',
        'env',
        'incremental',
        'cache_dir',
        'base_path',
        'url_style',
        'sitemap',
        'languages',
        'log',
        'hooks',
        'data_dir',
    ];

    /**
     * @param list<string> $env       names of environment variables exposed as env.NAME
     * @param bool         $incremental reuse pages whose content key did not change;
     *                                 cache_dir is resolved by fromFile() and falls back
     *                                 to "var" next to routes_file when built by hand
     * @param string       $basePath   URL prefix of the site ("/" or "/my-site/"), the
     *                                 value behind site.base_path (section 22.3)
     * @param UrlStyle     $urlStyle   link form written into HTML (section 22.3)
     * @param bool         $sitemap    write "<output_dir>/sitemap.xml" (section 24.3)
     * @param list<string> $languages  codes of the language versions, the first one is the
     *                                 default language without a URL prefix (section 27.2)
     * @param string|null  $mockupsDir directory of the mockups of "forkgen mockups"
     *                                 (section 29.2); null when the key is absent, so a site
     *                                 that does not use mockups keeps its config unchanged
     * @param LogLevel     $logLevel   stderr threshold of section 31.3, "report" by default
     * @param array<string, list<LogLevel>> $logFiles log file path => levels it receives
     *                                 ("log.files" of section 31.3), resolved against the
     *                                 config directory
     * @param string|null  $dataDir    directory of data files (section 37.2); null when the
     *                                 key is absent
     * @param array<string, string> $hooks hook name => absolute path of its ".php" file
     *                                 (section 36.2); empty without hooks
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
        public readonly string $basePath = '/',
        public readonly UrlStyle $urlStyle = UrlStyle::Absolute,
        public readonly bool $sitemap = false,
        public readonly array $languages = [],
        public readonly ?string $mockupsDir = null,
        public readonly LogLevel $logLevel = LogLevel::Report,
        public readonly array $logFiles = [],
        public readonly ?string $dataDir = null,
        public readonly array $hooks = [],
    ) {}

    /**
     * Code of the default language: the first of "languages", null without languages
     * (section 27.2). Its version lives at the URLs of section 24, every other version
     * below "/<code>/".
     */
    public function defaultLanguage(): ?string
    {
        return $this->languages[0] ?? null;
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

    /**
     * Name of the assets directory as it appears in a URL: "static" for "site/static",
     * the segment "site.assets_url" points at (docs/spec.md, sections 10.3 and 22.4).
     * null when "assets_dir" is not set. fromFile() accepts only URL-safe names, so the
     * copy of section 10.3 and the link always agree.
     */
    public function assetsUrlName(): ?string
    {
        if ($this->assetsDir === null) {
            return null;
        }

        return self::directoryName($this->assetsDir);
    }

    /**
     * @param array<string, string>      $overrides settings of the CLI that win over the whole
     *                                              chain of "extends" (section 13); they are
     *                                              applied before the validation, so every rule
     *                                              is checked once, on the merged data
     * @param (callable(string): void)|null $debug receives the debug records of section 31.2
     *                                              about the files of the chain: the config is
     *                                              read before the logger knows its threshold,
     *                                              so the caller collects the lines and writes
     *                                              them once the logger is built
     */
    public static function fromFile(string $file, array $overrides = [], ?callable $debug = null): self
    {
        if (!is_file($file)) {
            throw new ForkGenException(sprintf('Site config file "%s" was not found.', $file));
        }

        $baseDir = dirname((string) (realpath($file) ?: $file));

        /** @var list<string> $errors */
        $errors = [];

        $data = self::loadFile($file, $baseDir, [self::fileName($file)], $errors, $debug);

        if ($overrides !== []) {
            $data = array_replace($data, $overrides);
        }

        $contentDir = self::requiredPath($data, 'content_dir', $file, $baseDir, $errors);
        $templatesDir = self::requiredPath($data, 'templates_dir', $file, $baseDir, $errors);
        $outputDir = self::requiredPath($data, 'output_dir', $file, $baseDir, $errors);

        $routesFile = self::optionalPath($data, 'routes_file', $file, $baseDir, $errors)
            ?? self::resolve($baseDir, self::DEFAULT_ROUTES_FILE);
        $assetsDir = self::optionalPath($data, 'assets_dir', $file, $baseDir, $errors);
        $mockupsDir = self::optionalPath($data, 'mockups_dir', $file, $baseDir, $errors);
        $dataDir = self::optionalPath($data, 'data_dir', $file, $baseDir, $errors);

        if ($assetsDir !== null) {
            self::checkAssetsName($assetsDir, $errors);
        }

        $cacheDir = self::optionalPath($data, 'cache_dir', $file, $baseDir, $errors)
            ?? self::resolve($baseDir, self::DEFAULT_CACHE_DIR);
        $env = self::envList($data, $file, $errors);
        $incremental = self::flag($data, 'incremental', $file, $errors);
        $basePath = self::basePath($data, $file, $errors);
        $urlStyle = self::urlStyle($data, $file, $errors);
        $sitemap = self::flag($data, 'sitemap', $file, $errors);
        $languages = self::languages($data, $file, $errors);
        [$logLevel, $logFiles] = self::log($data, $file, $baseDir, $errors);
        $hooks = self::hooks($data, $file, $baseDir, $errors);

        if ($urlStyle !== UrlStyle::Absolute && $basePath !== '/') {
            $errors[] = '"base_path" requires "url_style: absolute" ("relative" and "file" build links from the current page).';
        }

        self::requireDirectory($contentDir, $errors);
        self::requireDirectory($templatesDir, $errors);
        self::requireDirectory($assetsDir, $errors);
        self::requireDirectory($dataDir, $errors);

        if ($contentDir !== null && $templatesDir !== null && $outputDir !== null) {
            self::checkLocations($contentDir, $templatesDir, $assetsDir, $mockupsDir, $dataDir, $outputDir, $cacheDir, $logFiles, $hooks, $errors);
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
            basePath: $basePath,
            urlStyle: $urlStyle,
            sitemap: $sitemap,
            languages: $languages,
            mockupsDir: $mockupsDir,
            logLevel: $logLevel,
            logFiles: $logFiles,
            dataDir: $dataDir,
            hooks: $hooks,
        );
    }

    /**
     * Reads the config file and its chain of "extends" (docs/spec.md, section 2) and
     * returns the merged settings: a parent is loaded first, then the keys of the child
     * replace the keys of the parent ("array_replace"), so a list is replaced as a whole
     * rather than appended. Unknown keys are rejected per file, so the message names the
     * file that holds the typo; the chain itself may only use file names of the config
     * directory, which keeps one base directory for every file of it.
     *
     * @param list<string> $visited file names of the chain above this file, for the cycle message
     * @param list<string> $errors
     * @param (callable(string): void)|null $debug
     *
     * @return array<mixed>
     */
    private static function loadFile(
        string $file,
        string $baseDir,
        array $visited,
        array &$errors,
        ?callable $debug = null,
    ): array {
        $data = self::readFile($file);

        if ($debug !== null) {
            $debug(sprintf('config: read "%s"', $file));
        }

        foreach (array_keys($data) as $key) {
            if (!in_array($key, self::KEYS, true)) {
                $errors[] = sprintf('Unknown config key "%s" in "%s".', $key, $file);
            }
        }

        if (!array_key_exists('extends', $data)) {
            return $data;
        }

        $name = self::extendsName($data['extends'], $file, $errors);
        unset($data['extends']);

        if ($name === null) {
            return $data;
        }

        if ($debug !== null) {
            $debug(sprintf('config: extends "%s"', $name));
        }

        $parentFile = $baseDir . DIRECTORY_SEPARATOR . $name;

        if (!is_file($parentFile)) {
            throw new ForkGenException(sprintf('Site config file "%s" was not found.', $parentFile));
        }

        // The chain is checked by the name on disk: on a case-insensitive file system
        // "Config.php" and "config.php" are one file, and a cycle must not hang the build.
        $parentName = self::fileName($parentFile);

        if (in_array($parentName, $visited, true)) {
            $errors[] = sprintf('Circular "extends" chain: %s -> %s.', implode(' -> ', $visited), $parentName);

            return $data;
        }

        $parent = self::loadFile($parentFile, $baseDir, [...$visited, $parentName], $errors, $debug);

        return array_replace($parent, $data);
    }

    /**
     * One file of the chain: the settings it returns. The format follows the extension, so a
     * chain can mix a PHP file and a YAML file (section 2). A file that returns no map, or a
     * list instead of one, is a broken config rather than a typo inside it, so it stops the
     * loading at once.
     *
     * @return array<mixed>
     */
    private static function readFile(string $file): array
    {
        $extension = self::extension($file);

        if (!in_array($extension, self::EXTENSIONS, true)) {
            throw new ForkGenException(sprintf(
                'Site config "%s" must be a .php, .yaml or .yml file.',
                $file,
            ));
        }

        /** @var mixed $data */
        $data = $extension === 'php' ? require $file : self::parseYaml($file);

        if (!is_array($data) || ($data !== [] && array_is_list($data))) {
            throw new ForkGenException(sprintf('Site config "%s" must be a map of settings.', $file));
        }

        return $data;
    }

    /**
     * Settings of a YAML config. Strict booleans of YAML 1.2 are exactly what the flags of
     * section 2 want: "yes" and "on" stay strings, so they cannot switch the cache on
     * silently. A broken file names its path, like a broken routes file.
     *
     * @return mixed
     */
    private static function parseYaml(string $file): mixed
    {
        try {
            return Yaml::parseFile($file);
        } catch (ParseException $error) {
            throw new ForkGenException(sprintf('Cannot parse "%s": %s', $file, $error->getMessage()));
        }
    }

    /**
     * "extends": the parent file of the chain (docs/spec.md, section 2). Only a file name
     * of the config directory is allowed: a chain spread over several directories would
     * make "relative to the config file" ambiguous, and a parent outside the directory
     * could not be found from it. The format is free: a PHP file and a YAML file can be
     * chained in either order.
     *
     * @param list<string> $errors
     */
    private static function extendsName(mixed $value, string $file, array &$errors): ?string
    {
        if (!is_string($value) || trim($value) === '') {
            $errors[] = sprintf('Site config "%s" requires a non-empty string "extends".', $file);

            return null;
        }

        $name = trim($value);

        if (str_contains($name, '/') || str_contains($name, '\\')) {
            $errors[] = sprintf('Invalid "extends" "%s": use a file name in the config directory, not a path.', $name);

            return null;
        }

        if (!in_array(self::extension($name), self::EXTENSIONS, true)) {
            $errors[] = sprintf(
                'Invalid "extends" "%s": only ".php", ".yaml" and ".yml" files are allowed.',
                $name,
            );

            return null;
        }

        return $name;
    }

    /**
     * Name of a config file without the directory: the names of a chain of "extends" are
     * file names of one directory, and the cycle message shows them as they are on disk.
     */
    private static function fileName(string $file): string
    {
        return basename(str_replace('\\', '/', (string) (realpath($file) ?: $file)));
    }

    /**
     * Extension of a file name in lower case: "" without one, so "base" and "base." are
     * rejected like "base.txt".
     */
    private static function extension(string $name): string
    {
        return strtolower(pathinfo($name, PATHINFO_EXTENSION));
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
     * "languages": codes of the language versions (docs/spec.md, section 27.2). The first
     * code is the default language and keeps the URLs of section 24; every other code is
     * the first segment of the URL of its version, so a code is checked like a directory
     * name of section 3.1. Upper case is rejected instead of being folded: "EN" and "en"
     * would be one directory on a case-insensitive file system and two URLs elsewhere.
     *
     * @param array<mixed> $data
     * @param list<string> $errors
     *
     * @return list<string>
     */
    private static function languages(array $data, string $file, array &$errors): array
    {
        if (!array_key_exists('languages', $data)) {
            return [];
        }

        $value = $data['languages'];

        if (!is_array($value) || !array_is_list($value) || $value === []) {
            $errors[] = sprintf(
                'Site config "%s" requires a non-empty list of language codes "languages", or no "languages" at all.',
                $file,
            );

            return [];
        }

        $codes = [];

        foreach ($value as $code) {
            if (!is_string($code) || preg_match('/^[a-z]{2,8}(-[a-z0-9]{1,8})*$/', $code) !== 1) {
                $errors[] = sprintf(
                    'Invalid language code %s in "%s": use lowercase letters like "en" or "pt-br".',
                    is_string($code) ? '"' . $code . '"' : get_debug_type($code),
                    $file,
                );

                continue;
            }

            if (in_array($code, $codes, true)) {
                $errors[] = sprintf('Duplicate language "%s" in "%s".', $code, $file);

                continue;
            }

            $codes[] = $code;
        }

        return $codes;
    }

    /**
     * "log" of docs/spec.md, section 31.3: the stderr threshold "level" and the files of
     * "files", path => explicit list of the levels the file receives. The block is
     * optional; the threshold of a config without it is "report". An unknown level or an
     * unknown key of the block is an error, not a silent fallback: a typo in a log level
     * must not switch the thresholds unnoticed. Paths are resolved against the config
     * directory like every other path of section 2.
     *
     * @param array<mixed> $data
     * @param list<string> $errors
     *
     * @return array{LogLevel, array<string, list<LogLevel>>}
     */
    private static function log(array $data, string $file, string $baseDir, array &$errors): array
    {
        if (!array_key_exists('log', $data)) {
            return [LogLevel::Report, []];
        }

        $value = $data['log'];

        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            $errors[] = sprintf('Site config "%s" requires a map "log".', $file);

            return [LogLevel::Report, []];
        }

        foreach (array_keys($value) as $key) {
            if (!in_array($key, ['level', 'files'], true)) {
                $errors[] = sprintf('Unknown config key "log.%s" in "%s".', $key, $file);
            }
        }

        return [self::logLevel($value, $file, $errors), self::logFiles($value, $file, $baseDir, $errors)];
    }

    /**
     * @param array<mixed> $log
     * @param list<string> $errors
     */
    private static function logLevel(array $log, string $file, array &$errors): LogLevel
    {
        if (!array_key_exists('level', $log)) {
            return LogLevel::Report;
        }

        $value = $log['level'];

        if (!is_string($value)) {
            $errors[] = sprintf('Site config "%s" requires a string "log.level".', $file);

            return LogLevel::Report;
        }

        $level = LogLevel::tryFrom($value);

        if ($level === null) {
            $errors[] = sprintf('Unknown "log.level" "%s" (known: %s).', $value, LogLevel::known());

            return LogLevel::Report;
        }

        return $level;
    }

    /**
     * Files of "log.files": a map of path => list of levels. The levels are explicit, not a
     * threshold: "error" and "warning" in one file is a list of two names. A file listed
     * twice under two spellings of one path gets the union of their levels.
     *
     * @param array<mixed> $log
     * @param list<string> $errors
     *
     * @return array<string, list<LogLevel>>
     */
    private static function logFiles(array $log, string $file, string $baseDir, array &$errors): array
    {
        if (!array_key_exists('files', $log)) {
            return [];
        }

        $value = $log['files'];

        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            $errors[] = sprintf('Site config "%s" requires a map "log.files" with a list of levels per file.', $file);

            return [];
        }

        $files = [];

        foreach ($value as $path => $levels) {
            if (!is_string($path) || trim($path) === '') {
                $errors[] = sprintf('Site config "%s" requires a non-empty string path in "log.files".', $file);

                continue;
            }

            $parsed = self::logFileLevels($levels, $path, $file, $errors);

            if ($parsed === []) {
                continue;
            }

            $resolved = self::resolve($baseDir, trim($path));
            $files[$resolved] ??= [];

            foreach ($parsed as $level) {
                if (!in_array($level, $files[$resolved], true)) {
                    $files[$resolved][] = $level;
                }
            }
        }

        return $files;
    }

    /**
     * @param list<string> $errors
     *
     * @return list<LogLevel>
     */
    private static function logFileLevels(mixed $levels, string $path, string $file, array &$errors): array
    {
        if (!is_array($levels) || !array_is_list($levels) || $levels === []) {
            $errors[] = sprintf(
                'Site config "%s" requires a non-empty list of levels for "log.files" entry "%s".',
                $file,
                $path,
            );

            return [];
        }

        $parsed = [];

        foreach ($levels as $level) {
            if (!is_string($level)) {
                $errors[] = sprintf(
                    'Site config "%s" requires a string level in "log.files" entry "%s".',
                    $file,
                    $path,
                );

                continue;
            }

            $parsedLevel = LogLevel::tryFrom($level);

            if ($parsedLevel === null) {
                $errors[] = sprintf(
                    'Unknown log level "%s" for "%s" (known: %s).',
                    $level,
                    $path,
                    LogLevel::known(),
                );

                continue;
            }

            if (!in_array($parsedLevel, $parsed, true)) {
                $parsed[] = $parsedLevel;
            }
        }

        return $parsed;
    }

    /**
     * "hooks" of docs/spec.md, section 36.2: hook name => path of a ".php" file that returns
     * an anonymous function. The names are the closed set of Hook\Hooks::NAMES; an unknown
     * name is an error, not an ignored key. The file is required at the start of a build, so
     * the config checks only what can be checked without loading code: the name, a non-empty
     * string and the ".php" extension. Paths are resolved against the config directory like
     * every other path of section 2, and a child config replaces the whole map (section 2).
     *
     * @param array<mixed> $data
     * @param list<string> $errors
     *
     * @return array<string, string>
     */
    private static function hooks(array $data, string $file, string $baseDir, array &$errors): array
    {
        if (!array_key_exists('hooks', $data)) {
            return [];
        }

        $value = $data['hooks'];

        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            $errors[] = sprintf('Site config "%s" requires a map "hooks".', $file);

            return [];
        }

        $hooks = [];

        foreach ($value as $name => $path) {
            if (!is_string($name) || !in_array($name, Hooks::NAMES, true)) {
                $errors[] = sprintf(
                    'Unknown hook "%s" in "%s" (known: %s).',
                    (string) $name,
                    $file,
                    implode(', ', Hooks::NAMES),
                );

                continue;
            }

            if (!is_string($path) || trim($path) === '') {
                $errors[] = sprintf(
                    'Site config "%s" requires a non-empty string path for hook "%s".',
                    $file,
                    $name,
                );

                continue;
            }

            $path = trim($path);

            if (self::extension($path) !== 'php') {
                $errors[] = sprintf(
                    'Invalid hook "%s" "%s": only ".php" files are allowed.',
                    $name,
                    $path,
                );

                continue;
            }

            $hooks[$name] = self::resolve($baseDir, $path);
        }

        return $hooks;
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
     * "base_path": URL prefix of a build deployed below the domain root (docs/spec.md,
     * sections 2 and 22.3). The value is normalized to "/my-site/": slashes are added,
     * "/" stays the site root. ".." would escape the prefix, "//" would turn the link
     * into a protocol-relative one, and characters outside the URL-safe set are rejected
     * instead of being percent-encoded silently.
     *
     * @param array<mixed> $data
     * @param list<string> $errors
     */
    private static function basePath(array $data, string $file, array &$errors): string
    {
        if (!array_key_exists('base_path', $data)) {
            return '/';
        }

        $value = $data['base_path'];

        if (!is_string($value) || trim($value) === '') {
            $errors[] = sprintf(
                'Site config "%s" requires a non-empty string "base_path"; use "/" for the site root.',
                $file,
            );

            return '/';
        }

        $path = trim($value);
        $problem = self::basePathProblem($path);

        if ($problem !== null) {
            $errors[] = sprintf('Invalid "base_path" "%s": %s.', $path, $problem);

            return '/';
        }

        return self::normalizeBasePath($path);
    }

    /**
     * Why "base_path" is not a valid URL prefix, null when it is (docs/spec.md, sections 2
     * and 22.3). The config message wraps the reason, and "--base-path" of section 13 checks
     * its value by the same rule, so the CLI and the config cannot disagree.
     */
    public static function basePathProblem(string $path): ?string
    {
        $path = trim($path);

        if (str_contains($path, '\\')) {
            return 'use "/" as the separator';
        }

        if (preg_match('#//#', $path) === 1) {
            return '"//" is not allowed';
        }

        foreach (explode('/', trim($path, '/')) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            if ($segment === '..') {
                return '".." is not allowed';
            }

            if (preg_match('/^[a-z0-9_.~-]+$/', $segment) !== 1) {
                return sprintf(
                    'only lowercase letters, digits, "-", "_", "." and "~" are allowed in "%s"',
                    $segment,
                );
            }
        }

        return null;
    }

    /**
     * Normalized form of a valid prefix of section 2: slashes are added, "/" stays the root.
     */
    private static function normalizeBasePath(string $path): string
    {
        $segments = [];

        foreach (explode('/', trim($path, '/')) as $segment) {
            if ($segment !== '' && $segment !== '.') {
                $segments[] = $segment;
            }
        }

        return $segments === [] ? '/' : '/' . implode('/', $segments) . '/';
    }

    /**
     * "url_style": the link form written into HTML (docs/spec.md, section 22.3). An
     * unknown value is an error, not a silent fallback to "absolute": a typo must not
     * change the output unnoticed.
     *
     * @param array<mixed> $data
     * @param list<string> $errors
     */
    private static function urlStyle(array $data, string $file, array &$errors): UrlStyle
    {
        if (!array_key_exists('url_style', $data)) {
            return UrlStyle::Absolute;
        }

        $value = $data['url_style'];

        if (!is_string($value)) {
            $errors[] = sprintf('Site config "%s" requires a string "url_style".', $file);

            return UrlStyle::Absolute;
        }

        $style = UrlStyle::tryFrom($value);

        if ($style === null) {
            $errors[] = sprintf('Unknown "url_style" "%s" (known: absolute, relative, file).', $value);

            return UrlStyle::Absolute;
        }

        return $style;
    }

    /**
     * The name of "assets_dir" is the URL segment of section 10.3, so it follows the rule
     * of a "base_path" segment: lowercase letters, digits, "-", "_", ".", "~". "Static"
     * would give a link that differs from the name on a case-sensitive server, and ".."
     * is not a directory name at all (docs/spec.md, sections 10.3 and 22.4).
     *
     * @param list<string> $errors
     */
    private static function checkAssetsName(string $assetsDir, array &$errors): void
    {
        $name = self::directoryName($assetsDir);

        if ($name === '.' || $name === '..' || preg_match('/^[a-z0-9_.~-]+$/', $name) !== 1) {
            $errors[] = sprintf(
                'Invalid "assets_dir" name "%s": only lowercase letters, digits, "-", "_", "." and "~" are allowed in a URL segment.',
                $name,
            );
        }
    }

    /**
     * Last segment of a path, independent of the separator of the platform: the assets
     * directory is copied to "<output>/<name>/" and linked as "<page.base><name>/".
     */
    private static function directoryName(string $path): string
    {
        $normalized = str_replace('\\', '/', $path);

        return basename(rtrim($normalized, '/'));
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
     * each other, and --clean must never touch the cache or the sources at once. The
     * mockups directory of section 29.2 is a source as well: the compiler writes into
     * templates_dir, so a mockups directory inside it (or equal to it) would compile a
     * mockup into itself.
     *
     * The checks are textual, so they hold for a directory that does not exist yet.
     *
     * A log file of section 31.3 must not be inside output_dir for the same reason: --clean
     * deletes that directory and "serve" serves it, so a log there would be deleted with the
     * build or published with the site. Any other location is the author's choice. A hook file
     * of section 36.2 follows the same rule: --clean would delete the hook of the next build.
     * The data directory of section 37.2 is a source like assets_dir: it joins the
     * invariants, so --clean never touches the data files.
     *
     * @param array<string, list<LogLevel>> $logFiles
     * @param array<string, string>         $hooks
     * @param list<string>                  $errors
     */
    private static function checkLocations(
        string $contentDir,
        string $templatesDir,
        ?string $assetsDir,
        ?string $mockupsDir,
        ?string $dataDir,
        string $outputDir,
        ?string $cacheDir,
        array $logFiles,
        array $hooks,
        array &$errors,
    ): void {
        /** @var array<string, string> $sources */
        $sources = ['content_dir' => $contentDir, 'templates_dir' => $templatesDir];

        if ($assetsDir !== null) {
            $sources['assets_dir'] = $assetsDir;
        }

        if ($mockupsDir !== null) {
            $sources['mockups_dir'] = $mockupsDir;
        }

        if ($dataDir !== null) {
            $sources['data_dir'] = $dataDir;
        }

        foreach ($sources as $key => $directory) {
            if (Path::isInside($directory, $outputDir)) {
                $errors[] = sprintf('output_dir must not be inside %s.', $key);
            }

            if (Path::isInside($outputDir, $directory)) {
                $errors[] = sprintf('%s must not be inside output_dir.', $key);
            }
        }

        $keys = array_keys($sources);
        $count = count($keys);

        for ($i = 0; $i < $count; $i++) {
            for ($j = $i + 1; $j < $count; $j++) {
                $first = $keys[$i];
                $second = $keys[$j];

                if (Path::isInside($sources[$first], $sources[$second])
                    || Path::isInside($sources[$second], $sources[$first])
                ) {
                    $errors[] = sprintf('%s and %s must not be nested.', $first, $second);
                }
            }
        }

        foreach (array_keys($logFiles) as $logFile) {
            if (Path::isInside($outputDir, $logFile)) {
                $errors[] = sprintf('Log file "%s" must not be inside output_dir.', $logFile);
            }
        }

        foreach ($hooks as $hookFile) {
            if (Path::isInside($outputDir, $hookFile)) {
                $errors[] = sprintf('Hook file "%s" must not be inside output_dir.', $hookFile);
            }
        }

        if ($cacheDir === null) {
            return;
        }

        /** @var array<string, string> $locations */
        $locations = ['output_dir' => $outputDir] + $sources;

        foreach ($locations as $key => $directory) {
            if (Path::isInside($directory, $cacheDir)) {
                $errors[] = sprintf('cache_dir must not be inside %s.', $key);
            }

            if (Path::isInside($cacheDir, $directory)) {
                $errors[] = sprintf('%s must not be inside cache_dir.', $key);
            }
        }
    }

    /**
     * Absolute path of a config value: a relative one is resolved against the directory of
     * the entry config file and normalized, so "content_dir: ../content" names the same
     * directory in every message and in the cache. Symlinks stay unresolved: the checks of
     * section 2 compare realpath() themselves.
     */
    private static function resolve(string $baseDir, string $path): string
    {
        return Path::normalize(
            Path::isAbsolute($path)
                ? $path
                : $baseDir . DIRECTORY_SEPARATOR . $path,
        );
    }
}
