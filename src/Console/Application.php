<?php

declare(strict_types=1);

namespace ForkGen\Console;

use ForkGen\Config\SiteConfig;
use ForkGen\Exceptions\ForkGenException;
use ForkGen\Generate\SiteGenerator;
use ForkGen\Serve\DevServer;
use ForkGen\Serve\TreeWatcher;
use Throwable;

/**
 * Minimal CLI: "build" renders the site, "serve" runs the development server (section 23),
 * "help" prints usage.
 *
 * Exit codes of docs/spec.md, section 13: 0 — everything is built, 1 — config, schema or
 * build error, 2 — CLI error (unknown command or option, unexpected argument, a broken
 * "--now" or "--port" value). The report goes to stdout, errors go to stderr with the
 * "forkgen: " prefix.
 */
final class Application
{
    public const NAME = 'forkgen';

    public const VERSION = '1.0.0';

    private const FLAGS = ['clean'];

    private const VALUES = ['config', 'now'];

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
        try {
            $options = $this->options($arguments);
            $now = $options['now'] ?? null;

            if (is_string($now)) {
                $now = SiteGenerator::normalizeNow($now);
            }
        } catch (ForkGenException $error) {
            fwrite($stderr, self::NAME . ': ' . $error->getMessage() . PHP_EOL);

            return 2;
        }

        try {
            $config = SiteConfig::fromFile((string) ($options['config'] ?? 'site/config.php'));
            $report = (new SiteGenerator($config))->build(
                clean: ($options['clean'] ?? false) === true,
                now: is_string($now) ? $now : null,
            );
        } catch (Throwable $error) {
            fwrite($stderr, self::NAME . ': ' . $error->getMessage() . PHP_EOL);

            return 1;
        }

        fwrite($stdout, $report->summary() . PHP_EOL);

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
        try {
            // "--clean" wipes the cache the dev server exists for, so it is not an option
            // of "serve" at all.
            $options = $this->options($arguments, flags: [], values: ['config', 'now', 'port']);
            $now = $options['now'] ?? null;

            if (is_string($now)) {
                $now = SiteGenerator::normalizeNow($now);
            }

            $port = self::port($options['port'] ?? null);
        } catch (ForkGenException $error) {
            fwrite($stderr, self::NAME . ': ' . $error->getMessage() . PHP_EOL);

            return 2;
        }

        try {
            $configFile = (string) ($options['config'] ?? 'site/config.php');
            $config = SiteConfig::fromFile($configFile);
        } catch (Throwable $error) {
            fwrite($stderr, self::NAME . ': ' . $error->getMessage() . PHP_EOL);

            return 1;
        }

        return (new DevServer(
            $config,
            new TreeWatcher(self::watchedPaths($config)),
            $port,
            is_string($now) ? $now : null,
            $stdout,
            $stderr,
        ))->run();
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
            '  ' . self::NAME . ' build [--config=site/config.php] [--clean] [--now=ISO-8601]',
            '  ' . self::NAME . ' serve [--config=site/config.php] [--port=8000] [--now=ISO-8601]',
            '  ' . self::NAME . ' help',
            '  ' . self::NAME . ' --version',
            '',
            'Commands:',
            '  build   renders every page of the site into the output directory',
            '  serve   builds the site, serves the output directory and rebuilds on change',
            '  help    shows this help',
            '',
            'Options:',
            '  --config=PATH  site config file (default: site/config.php)',
            '  --clean        remove the output directory and the build cache before the build',
            '                 (build only)',
            '  --now=VALUE    build moment for reproducible output, e.g. 2026-01-01T00:00:00Z',
            '  --port=N       port of the development server, 1-65535 (default: 8000, serve only)',
            '  --version, -V  shows the version',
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
        fwrite($stderr, sprintf('%s: unknown command "%s".', self::NAME, $command) . PHP_EOL);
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
                is_string($value) ? $value : ''
            ));
        }

        $port = (int) $value;

        if ($port < 1 || $port > 65535) {
            throw new ForkGenException(sprintf(
                'Invalid --port value "%s", expected an integer from 1 to 65535.',
                $value
            ));
        }

        return $port;
    }

    /**
     * Files and directories the build reads, so the dev server rebuilds on any change of
     * docs/spec.md, section 23.2. The output and the cache directories are never watched:
     * the build writes them, and section 2 keeps them out of the sources. The config file
     * is not watched either: DevServer holds a ready SiteConfig, so a rebuilt page would
     * still use the old settings; a changed config needs a restarted serve.
     *
     * @return list<string>
     */
    private static function watchedPaths(SiteConfig $config): array
    {
        $paths = [$config->contentDir, $config->templatesDir, $config->routesFile];

        if ($config->assetsDir !== null) {
            $paths[] = $config->assetsDir;
        }

        return $paths;
    }
}
