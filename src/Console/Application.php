<?php

declare(strict_types=1);

namespace ForkGen\Console;

use ForkGen\Config\SiteConfig;
use ForkGen\Exceptions\ForkGenException;
use ForkGen\Generate\SiteGenerator;
use Throwable;

/**
 * Minimal CLI: "build" renders the site, "help" prints usage.
 */
final class Application
{
    public const NAME = 'forkgen';

    public const VERSION = '0.1.0-dev';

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
     * @param list<string>  $arguments
     * @param resource      $stdout
     * @param resource      $stderr
     */
    private function build(array $arguments, $stdout, $stderr): int
    {
        try {
            $options = $this->options($arguments);
        } catch (ForkGenException $error) {
            fwrite($stderr, self::NAME . ': ' . $error->getMessage() . PHP_EOL);

            return 2;
        }

        try {
            $config = SiteConfig::fromFile((string) ($options['config'] ?? 'site/config.php'));
            $report = (new SiteGenerator($config))->build($options['clean'] ?? false);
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
            '  ' . self::NAME . ' build [--config=site/config.php] [--clean]',
            '  ' . self::NAME . ' help',
            '  ' . self::NAME . ' --version',
            '',
            'Commands:',
            '  build   renders every page of the site into the output directory',
            '  help    shows this help',
            '',
            'Options:',
            '  --config=PATH  site config file (default: site/config.php)',
            '  --clean        remove the output directory before the build',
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
            $options[$name] = $value;
        }

        foreach (array_keys($options) as $name) {
            if (!in_array($name, ['config', 'clean'], true)) {
                throw new ForkGenException(sprintf('Unknown option "--%s".', $name));
            }
        }

        return $options;
    }
}
