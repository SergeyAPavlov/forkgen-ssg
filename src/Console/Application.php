<?php

declare(strict_types=1);

namespace ForkGen\Console;

use ForkGen\Config\SiteConfig;
use ForkGen\Exceptions\ForkGenException;
use ForkGen\Generate\SiteGenerator;
use Throwable;

/**
 * Minimal CLI: "build" renders the site, "help" prints usage.
 *
 * Exit codes of docs/spec.md, section 13: 0 — everything is built, 1 — config, schema or
 * build error, 2 — CLI error (unknown command or option, unexpected argument, a broken
 * "--now" value). The report goes to stdout, errors go to stderr with the "forkgen: "
 * prefix.
 */
final class Application
{
    public const NAME = 'forkgen';

    public const VERSION = '0.3.0';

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
            'help', '--help', '-h' => $this->help($stdout),
            '--version', '-V' => $this->version($stdout),
            default => $this->unknown($argv[1] ?? '', $stdout, $stderr),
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
     * @param resource $stdout
     */
    private function help($stdout): int
    {
        fwrite($stdout, implode(PHP_EOL, [
            self::NAME . ' ' . self::VERSION . ' — static site generator on top of fork-join',
            '',
            'Usage:',
            '  ' . self::NAME . ' build [--config=site/config.php] [--clean] [--now=ISO-8601]',
            '  ' . self::NAME . ' help',
            '  ' . self::NAME . ' --version',
            '',
            'Commands:',
            '  build   renders every page of the site into the output directory',
            '  help    shows this help',
            '',
            'Options:',
            '  --config=PATH  site config file (default: site/config.php)',
            '  --clean        remove the output directory and the build cache before the build',
            '  --now=VALUE    build moment for reproducible output, e.g. 2026-01-01T00:00:00Z',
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
     * @param list<string> $arguments
     *
     * @return array<string, string|bool>
     */
    private function options(array $arguments): array
    {
        $options = [];

        foreach ($arguments as $argument) {
            if (!str_starts_with($argument, '--')) {
                throw new ForkGenException(sprintf('Unexpected argument "%s".', $argument));
            }

            [$name, $value] = array_pad(explode('=', substr($argument, 2), 2), 2, true);

            if (!in_array($name, [...self::FLAGS, ...self::VALUES], true)) {
                throw new ForkGenException(sprintf('Unknown option "--%s".', $name));
            }

            if (in_array($name, self::FLAGS, true) && $value !== true) {
                throw new ForkGenException(sprintf('Option "--%s" does not take a value.', $name));
            }

            if (in_array($name, self::VALUES, true) && ($value === true || trim($value) === '')) {
                throw new ForkGenException(sprintf('Option "--%s" requires a value.', $name));
            }

            $options[$name] = $value;
        }

        return $options;
    }
}
