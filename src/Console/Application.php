<?php

declare(strict_types=1);

namespace ForkGen\Console;

use ForkGen\Config\SiteConfig;
use ForkGen\Config\UrlStyle;
use ForkGen\Exceptions\ForkGenException;
use ForkGen\Generate\MockupCompiler;
use ForkGen\Generate\SiteGenerator;
use ForkGen\Log\LogLevel;
use ForkGen\Log\Logger;
use ForkGen\Serve\DevServer;
use ForkGen\Serve\TreeWatcher;
use ForkGen\Support\Path;
use Throwable;

/**
 * Minimal CLI: "build" renders the site, "serve" runs the development server (section 23),
 * "mockups" compiles the mockups into block templates (section 29), "help" prints usage.
 *
 * Exit codes of docs/spec.md, section 13: 0 — everything is built, 1 — config, schema or
 * build error (and mockup drift for "mockups --check", section 29.6), 2 — CLI error
 * (unknown command or option, unexpected argument, a broken "--now", "--port" or "--log"
 * value, an unconfigured mockups directory).
 *
 * The 1.4 logging (section 31) puts every record of the run, the reports included, on
 * stderr through a Logger; stdout carries only "help" and "--version". The threshold is
 * "log.level" of the config, overridden by "--log=LEVEL", and records above the threshold
 * go to the log files of "log.files". The threshold never changes an exit code: a build
 * that fails returns 1 even when a high threshold hid its error.
 */
final class Application
{
    public const NAME = 'forkgen';

    public const VERSION = '2.0.0';

    private const FLAGS = ['clean', 'no-incremental'];

    private const VALUES = ['config', 'now', 'output-dir', 'base-path', 'url-style', 'log'];

    /**
     * @param list<string>  $argv
     * @param resource|null $stdout
     * @param resource|null $stderr
     */
    public function run(array $argv, $stdout = null, $stderr = null): int
    {
        $stdout ??= STDOUT;
        $stderr ??= STDERR;

        return match ($argv[1] ?? 'help') {
            'build' => $this->build(array_slice($argv, 2), $stdout, $stderr),
            'serve' => $this->serve(array_slice($argv, 2), $stdout, $stderr),
            'mockups' => $this->mockups(array_slice($argv, 2), $stdout, $stderr),
            'help', '--help', '-h' => $this->help($stdout),
            '--version', '-V' => $this->version($stdout),
            default => $this->unknown($argv[1], $stdout, $stderr),
        };
    }

    /**
     * @param list<string> $arguments
     * @param resource     $stdout
     * @param resource     $stderr
     */
    private function build(array $arguments, $stdout, $stderr): int
    {
        /** @var list<string> $debug records collected until the logger knows its threshold */
        $debug = [];
        $level = null;

        try {
            $options = $this->options($arguments);
            $level = self::logLevel($options['log'] ?? null);
            $now = $options['now'] ?? null;

            if (is_string($now)) {
                $now = SiteGenerator::normalizeNow($now);
            }

            $overrides = self::overrides($options);
            $debug[] = 'options: ' . self::describeOptions($options);
        } catch (ForkGenException $error) {
            (new Logger($stderr, $level ?? LogLevel::Report))->error($error->getMessage());

            return 2;
        }

        try {
            // The config is read before the logger exists: the threshold and the log files
            // live in the config itself, so the debug lines are collected and replayed.
            $config = SiteConfig::fromFile(
                (string) ($options['config'] ?? 'site/config.php'),
                $overrides,
                static function (string $line) use (&$debug): void {
                    $debug[] = $line;
                },
            );
        } catch (Throwable $error) {
            (new Logger($stderr, $level ?? LogLevel::Report))->error($error->getMessage());

            return 1;
        }

        $logger = new Logger($stderr, $level ?? $config->logLevel, $config->logFiles);

        foreach ($debug as $line) {
            $logger->debug($line);
        }

        try {
            $report = (new SiteGenerator($config, logger: $logger))->build(
                clean: ($options['clean'] ?? false) === true,
                now: is_string($now) ? $now : null,
                incremental: ($options['no-incremental'] ?? false) === true ? false : null,
            );
        } catch (Throwable $error) {
            $logger->error($error->getMessage());

            return 1;
        }

        $logger->records($report->messages());

        return $report->hasFailures() ? 1 : 0;
    }

    /**
     * Development server of docs/spec.md, section 23: builds the site, serves the output
     * directory and rebuilds on change. A broken config ends here (the output directory is
     * unknown), a broken schema or page does not — the server keeps running.
     *
     * @param list<string> $arguments
     * @param resource     $stdout
     * @param resource     $stderr
     */
    private function serve(array $arguments, $stdout, $stderr): int
    {
        /** @var list<string> $debug records collected until the logger knows its threshold */
        $debug = [];
        $level = null;

        try {
            // "--clean" wipes the cache the dev server exists for, so it is not an option
            // of "serve" at all; "output-dir" and "url-style" change what is served, so they
            // are allowed, while "--base-path" and "--no-incremental" are build only.
            $options = $this->options(
                $arguments,
                flags: [],
                values: ['config', 'now', 'port', 'output-dir', 'url-style', 'log'],
            );
            $level = self::logLevel($options['log'] ?? null);
            $now = $options['now'] ?? null;

            if (is_string($now)) {
                $now = SiteGenerator::normalizeNow($now);
            }

            $port = self::port($options['port'] ?? null);
            $overrides = self::overrides($options);
            $debug[] = 'options: ' . self::describeOptions($options);
        } catch (ForkGenException $error) {
            (new Logger($stderr, $level ?? LogLevel::Report))->error($error->getMessage());

            return 2;
        }

        try {
            $config = SiteConfig::fromFile(
                (string) ($options['config'] ?? 'site/config.php'),
                $overrides,
                static function (string $line) use (&$debug): void {
                    $debug[] = $line;
                },
            );
        } catch (Throwable $error) {
            (new Logger($stderr, $level ?? LogLevel::Report))->error($error->getMessage());

            return 1;
        }

        // The clock of section 23.3: "[HH:MM:SS] " before every record that is not an error.
        $logger = new Logger($stderr, $level ?? $config->logLevel, $config->logFiles, true);

        foreach ($debug as $line) {
            $logger->debug($line);
        }

        return (new DevServer(
            $config,
            new TreeWatcher(self::watchedPaths($config)),
            $logger,
            $port,
            is_string($now) ? $now : null,
        ))->run();
    }

    /**
     * Mockups of docs/spec.md, section 29: compiles the regions of "mockups_dir" into
     * templates of "templates_dir". It is a separate command because it writes into the
     * source tree — the decision of the author, not a side effect of a build that runs on a
     * host (section 29.6).
     *
     * "--check" compares instead of writing, "--dry-run" prints the plan without writing,
     * and both are questions of their own, so they do not combine. A site without
     * "mockups_dir" and without "--mockups-dir" is a CLI error: there is nothing configured
     * to compile, while an absent directory of a configured path is a data error.
     *
     * @param list<string> $arguments
     * @param resource     $stdout
     * @param resource     $stderr
     */
    private function mockups(array $arguments, $stdout, $stderr): int
    {
        /** @var list<string> $debug records collected until the logger knows its threshold */
        $debug = [];
        $level = null;

        try {
            $options = $this->options(
                $arguments,
                flags: ['check', 'dry-run', 'force'],
                values: ['config', 'mockups-dir', 'log'],
            );

            $level = self::logLevel($options['log'] ?? null);
            $check = ($options['check'] ?? false) === true;
            $dryRun = ($options['dry-run'] ?? false) === true;

            if ($check && $dryRun) {
                throw new ForkGenException('Options "--check" and "--dry-run" cannot be used together.');
            }

            // "--mockups-dir" describes the run, not the config file: like "--output-dir" it
            // is resolved against the current directory (section 29.2).
            $overrides = isset($options['mockups-dir']) && is_string($options['mockups-dir'])
                ? ['mockups_dir' => self::fromWorkingDirectory($options['mockups-dir'])]
                : [];
            $debug[] = 'options: ' . self::describeOptions($options);
        } catch (ForkGenException $error) {
            (new Logger($stderr, $level ?? LogLevel::Report))->error($error->getMessage());

            return 2;
        }

        try {
            $config = SiteConfig::fromFile(
                (string) ($options['config'] ?? 'site/config.php'),
                $overrides,
                static function (string $line) use (&$debug): void {
                    $debug[] = $line;
                },
            );
        } catch (Throwable $error) {
            (new Logger($stderr, $level ?? LogLevel::Report))->error($error->getMessage());

            return 1;
        }

        $logger = new Logger($stderr, $level ?? $config->logLevel, $config->logFiles);

        foreach ($debug as $line) {
            $logger->debug($line);
        }

        $directory = $config->mockupsDir;

        if ($directory === null) {
            $logger->error('Mockups directory is not configured: set "mockups_dir" in the config or pass --mockups-dir.');

            return 2;
        }

        $compiler = new MockupCompiler($config, $logger);
        $force = ($options['force'] ?? false) === true;

        try {
            $report = $check
                ? $compiler->check($directory, $force)
                : $compiler->compile($directory, $dryRun, $force);
        } catch (Throwable $error) {
            $logger->error($error->getMessage());

            return 1;
        }

        $logger->records($report->messages());

        return $report->hasDifferences() ? 1 : 0;
    }

    /**
     * @param resource $stdout
     */
    private function help($stdout): int
    {
        fwrite($stdout, implode(PHP_EOL, [
            self::NAME . ' ' . self::VERSION . ' — static site generator on top of fork-join',
            '',
            'Usage:',
            '  ' . self::NAME . ' build [--config=site/config.php] [--clean] [--no-incremental] [--log=LEVEL]',
            '          [--output-dir=DIR] [--base-path=PATH] [--url-style=STYLE] [--now=ISO-8601]',
            '  ' . self::NAME . ' serve [--config=site/config.php] [--port=8000] [--log=LEVEL] [--output-dir=DIR]',
            '          [--url-style=STYLE] [--now=ISO-8601]',
            '  ' . self::NAME . ' mockups [--config=site/config.php] [--check] [--dry-run] [--force] [--log=LEVEL]',
            '          [--mockups-dir=DIR]',
            '  ' . self::NAME . ' help',
            '  ' . self::NAME . ' --version',
            '',
            'Commands:',
            '  build   renders every page of the site into the output directory',
            '  serve   builds the site, serves the output directory and rebuilds on change',
            '  mockups compiles the regions of the mockups into block templates',
            '  help    shows this help',
            '',
            'Options:',
            '  --config=PATH      site config file (default: site/config.php)',
            '  --clean            remove the output directory and the build cache before the build',
            '                     (build only)',
            '  --no-incremental   rebuild every page, keeping the cache file for a later build',
            '                     (build only)',
            '  --output-dir=DIR   output directory, overrides "output_dir"; relative to the current',
            '                     directory, not to the config file (build and serve)',
            '  --base-path=PATH   URL prefix of the site, overrides "base_path" (build only)',
            '  --url-style=STYLE  absolute | relative | file, overrides "url_style" (build and serve)',
            '  --now=VALUE        build moment for reproducible output, e.g. 2026-01-01T00:00:00Z',
            '  --log=LEVEL        stderr threshold: debug, info, report, short, notice, warning, error',
            '                     or fail; overrides "log.level" (build, serve and mockups)',
            '  --port=N           port of the development server, 1-65535 (default: 8000, serve only)',
            '  --mockups-dir=DIR  mockups directory, overrides "mockups_dir"; relative to the',
            '                     current directory (mockups only)',
            '  --check            compare the templates with the mockups, write nothing (mockups only)',
            '  --dry-run          print what the compiler would write, write nothing (mockups only)',
            '  --force            write next to files no region of a mockup produces (mockups only)',
            '  --version, -V      shows the version',
            '',
        ]));

        return 0;
    }

    /**
     * @param resource $stdout
     */
    private function version($stdout): int
    {
        fwrite($stdout, self::NAME . ' ' . self::VERSION . PHP_EOL);

        return 0;
    }

    /**
     * @param resource $stdout
     * @param resource $stderr
     */
    private function unknown(string $command, $stdout, $stderr): int
    {
        (new Logger($stderr))->error(sprintf('unknown command "%s".', $command));
        $this->help($stdout);

        return 2;
    }

    /**
     * Flags must not take a value, value options must have one, unknown names are
     * rejected: a typo in "--now" must not silently fall back to the current time.
     *
     * Every command passes its own option sets, so "build --port" and "serve --clean" are
     * CLI errors rather than silently ignored options.
     *
     * @param list<string> $arguments
     * @param list<string> $flags
     * @param list<string> $values
     *
     * @return array<string, string|bool>
     */
    private function options(array $arguments, array $flags = self::FLAGS, array $values = self::VALUES): array
    {
        $options = [];

        foreach ($arguments as $argument) {
            if (!str_starts_with($argument, '--')) {
                throw new ForkGenException(sprintf('Unexpected argument "%s".', $argument));
            }

            [$name, $value] = array_pad(explode('=', substr($argument, 2), 2), 2, true);

            if (!in_array($name, [...$flags, ...$values], true)) {
                throw new ForkGenException(sprintf('Unknown option "--%s".', $name));
            }

            if (in_array($name, $flags, true) && $value !== true) {
                throw new ForkGenException(sprintf('Option "--%s" does not take a value.', $name));
            }

            if (in_array($name, $values, true) && ($value === true || trim($value) === '')) {
                throw new ForkGenException(sprintf('Option "--%s" requires a value.', $name));
            }

            $options[$name] = $value;
        }

        return $options;
    }

    /**
     * "--port" of docs/spec.md, section 23.1: an integer from 1 to 65535, 8000 by default.
     *
     * @throws ForkGenException when the value is not a port number
     */
    private static function port(string|bool|null $value): int
    {
        if ($value === null) {
            return DevServer::DEFAULT_PORT;
        }

        if (!is_string($value) || preg_match('/^\d{1,5}$/', $value) !== 1) {
            throw new ForkGenException(sprintf(
                'Invalid --port value "%s", expected an integer from 1 to 65535.',
                is_string($value) ? $value : '',
            ));
        }

        $port = (int) $value;

        if ($port < 1 || $port > 65535) {
            throw new ForkGenException(sprintf(
                'Invalid --port value "%s", expected an integer from 1 to 65535.',
                $value,
            ));
        }

        return $port;
    }

    /**
     * "--log" of docs/spec.md, section 31.3: the stderr threshold of the run. The value is
     * checked before the config is loaded, so a typo in the option is a CLI error (code 2)
     * rather than a config error; the option overrides "log.level" and nothing else, so the
     * log files keep their explicit level lists.
     *
     * @throws ForkGenException when the value is not a known level
     */
    private static function logLevel(string|bool|null $value): ?LogLevel
    {
        if (!is_string($value)) {
            return null;
        }

        $level = LogLevel::tryFrom($value);

        if ($level === null) {
            throw new ForkGenException(sprintf(
                'Invalid --log value "%s", expected one of: %s.',
                $value,
                LogLevel::known(),
            ));
        }

        return $level;
    }

    /**
     * Options of the run as one debug record of section 31.2: "clean, config=site/config.php".
     * Sorted by name, so the record does not depend on the order of the command line.
     *
     * @param array<string, string|bool> $options
     */
    private static function describeOptions(array $options): string
    {
        if ($options === []) {
            return '(none)';
        }

        ksort($options, SORT_STRING);

        $parts = [];

        foreach ($options as $name => $value) {
            $parts[] = is_string($value) ? sprintf('%s=%s', $name, $value) : $name;
        }

        return implode(', ', $parts);
    }

    /**
     * Settings of the CLI that win over the config file and its chain of "extends"
     * (docs/spec.md, section 13). The set is closed and each command passes its own option
     * sets: a generic "--set" would let a typo reach the config silently, and a value the
     * CLI accepts must be exactly a value the config accepts.
     *
     * @param array<string, string|bool> $options
     *
     * @return array<string, string>
     *
     * @throws ForkGenException when a value cannot be a setting at all
     */
    private static function overrides(array $options): array
    {
        $overrides = [];

        if (isset($options['output-dir']) && is_string($options['output-dir'])) {
            $overrides['output_dir'] = self::fromWorkingDirectory($options['output-dir']);
        }

        if (isset($options['base-path']) && is_string($options['base-path'])) {
            $path = $options['base-path'];
            $problem = SiteConfig::basePathProblem($path);

            if ($problem !== null) {
                throw new ForkGenException(sprintf('Invalid --base-path value "%s": %s.', $path, $problem));
            }

            $overrides['base_path'] = $path;
        }

        if (isset($options['url-style']) && is_string($options['url-style'])) {
            $style = $options['url-style'];

            if (UrlStyle::tryFrom($style) === null) {
                throw new ForkGenException(sprintf(
                    'Invalid --url-style value "%s", expected absolute, relative or file.',
                    $style,
                ));
            }

            $overrides['url_style'] = $style;
        }

        return $overrides;
    }

    /**
     * "--output-dir" is relative to the current directory, while a path inside the config
     * file is relative to that file (section 2). The value becomes absolute here, before it
     * reaches the config, so the same command names the same tree from any directory.
     */
    private static function fromWorkingDirectory(string $path): string
    {
        return Path::isAbsolute($path)
            ? $path
            : (string) getcwd() . DIRECTORY_SEPARATOR . $path;
    }

    /**
     * Files and directories the build reads, so the dev server rebuilds on any change of
     * docs/spec.md, section 23.2. The output and the cache directories are never watched:
     * the build writes them, and section 2 keeps them out of the sources. The config file
     * is not watched either: DevServer holds a ready SiteConfig, so a rebuilt page would
     * still use the old settings; a changed config needs a restarted serve.
     *
     * The data directory (section 37) is watched like the content tree: editing a data file
     * changes the fingerprint. The hook files of section 36 are watched as files: every
     * rebuild loads them again (HookLoader requires the file), so editing an existing hook
     * works in "serve" without a restart — the new hash is a change of every page for the
     * hooks that write into a page, while the hooks without a hash ("after_build" of section
     * 37 and "asset" of section 38) are picked up because the file itself is watched. A new
     * hook name is a change of the "hooks" map of the config, which is not watched.
     *
     * @return list<string>
     */
    public static function watchedPaths(SiteConfig $config): array
    {
        $paths = [$config->contentDir, $config->templatesDir, $config->routesFile];

        if ($config->assetsDir !== null) {
            $paths[] = $config->assetsDir;
        }

        if ($config->dataDir !== null) {
            $paths[] = $config->dataDir;
        }

        foreach ($config->hooks as $file) {
            $paths[] = $file;
        }

        return $paths;
    }
}
