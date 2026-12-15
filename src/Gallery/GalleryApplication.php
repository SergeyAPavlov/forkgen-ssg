<?php

declare(strict_types=1);

namespace ForkGen\Gallery;

use ForkGen\Console\Application;
use ForkGen\Exceptions\ForkGenException;

/**
 * CLI of the gallery loader (docs/spec.md, section 34): "import" writes the pictures of a
 * plan into a content directory, "check" validates the plan and prints what would be written,
 * "exif" prints the tags of a picture. The set of options is closed, like in "bin/forkgen".
 *
 * Output of the commands (the summary, the list of files, the routes.yaml snippet, the tags)
 * goes to stdout; errors go to stderr with the "forkgen-gallery: " prefix. Exit codes: 0 —
 * done, 1 — plan or import error, 2 — CLI error.
 */
final class GalleryApplication
{
    public const NAME = 'forkgen-gallery';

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
            'import' => $this->import(array_slice($argv, 2), $stdout, $stderr),
            'check' => $this->check(array_slice($argv, 2), $stdout, $stderr),
            'exif' => $this->exif(array_slice($argv, 2), $stdout, $stderr),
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
    private function import(array $arguments, $stdout, $stderr): int
    {
        try {
            [$options, $positional] = $this->options($arguments, ['dry-run', 'force'], ['driver']);
            $plan = $this->planFile($positional);
            $driver = $this->driverName($options['driver'] ?? null);
        } catch (ForkGenException $error) {
            return $this->cliError($error, $stderr);
        }

        return $this->runImport(
            $plan,
            $driver,
            ($options['force'] ?? false) === true,
            ($options['dry-run'] ?? false) === true,
            $stdout,
            $stderr,
        );
    }

    /**
     * @param list<string> $arguments
     * @param resource     $stdout
     * @param resource     $stderr
     */
    private function check(array $arguments, $stdout, $stderr): int
    {
        try {
            [$options, $positional] = $this->options($arguments, [], ['driver']);
            $plan = $this->planFile($positional);
            $driver = $this->driverName($options['driver'] ?? null);
        } catch (ForkGenException $error) {
            return $this->cliError($error, $stderr);
        }

        return $this->runImport($plan, $driver, false, true, $stdout, $stderr);
    }

    /**
     * @param resource $stdout
     * @param resource $stderr
     */
    private function runImport(string $planFile, string $driverName, bool $force, bool $dryRun, $stdout, $stderr): int
    {
        try {
            $plan = PlanLoader::load($planFile);
            $driver = DriverFactory::create($driverName);
            $report = (new GalleryImporter($driver))->import($plan, $force, $dryRun);
        } catch (ForkGenException $error) {
            fwrite($stderr, self::NAME . ': ' . $error->getMessage() . PHP_EOL);

            return 1;
        }

        foreach ($report->lines() as $line) {
            fwrite($stdout, $line . PHP_EOL);
        }

        return 0;
    }

    /**
     * @param list<string> $arguments
     * @param resource     $stdout
     * @param resource     $stderr
     */
    private function exif(array $arguments, $stdout, $stderr): int
    {
        try {
            [, $positional] = $this->options($arguments, [], []);

            if (count($positional) !== 1) {
                throw new ForkGenException('Command "exif" takes exactly one file.');
            }

            $file = $positional[0];
        } catch (ForkGenException $error) {
            return $this->cliError($error, $stderr);
        }

        try {
            if (!is_file($file)) {
                throw new ForkGenException(sprintf('File "%s" does not exist.', $file));
            }

            $tags = Exif::read($file);
        } catch (ForkGenException $error) {
            fwrite($stderr, self::NAME . ': ' . $error->getMessage() . PHP_EOL);

            return 1;
        }

        if ($tags === []) {
            fwrite($stdout, 'No EXIF tags.' . PHP_EOL);

            return 0;
        }

        ksort($tags, SORT_STRING);

        foreach ($tags as $tag => $value) {
            fwrite($stdout, $tag . ': ' . $value . PHP_EOL);
        }

        return 0;
    }

    /**
     * @param resource $stdout
     */
    private function help($stdout): int
    {
        fwrite($stdout, implode(PHP_EOL, [
            self::NAME . ' — gallery loader of ForkGen',
            '',
            'Usage:',
            '  ' . self::NAME . ' import <plan.yaml> [--dry-run] [--force] [--driver=DRIVER]',
            '  ' . self::NAME . ' check <plan.yaml> [--driver=DRIVER]',
            '  ' . self::NAME . ' exif <file>',
            '  ' . self::NAME . ' help',
            '  ' . self::NAME . ' --version',
            '',
            'Commands:',
            '  import PLAN      import pictures into the target directory of the plan',
            '  check PLAN       validate the plan and print the files that would be written',
            '  exif FILE        print the EXIF tags of a picture (to write a plan)',
            '  help             shows this help',
            '  --version, -V    shows the version',
            '',
            'Options:',
            '  --dry-run        print the files, write nothing (import only)',
            '  --force          write into a target directory that is not empty (import only)',
            '  --driver=DRIVER  image driver: auto (default), gd or imagick',
            '',
            'Exit codes: 0 — done, 1 — plan or import error, 2 — CLI error.',
            '',
        ]));

        return 0;
    }

    /**
     * @param resource $stdout
     */
    private function version($stdout): int
    {
        fwrite($stdout, self::NAME . ' ' . Application::VERSION . PHP_EOL);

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
     * @param resource $stderr
     */
    private function cliError(ForkGenException $error, $stderr): int
    {
        fwrite($stderr, self::NAME . ': ' . $error->getMessage() . PHP_EOL);

        return 2;
    }

    /**
     * One plan file as the only positional argument.
     *
     * @param list<string> $positional
     */
    private function planFile(array $positional): string
    {
        if ($positional === []) {
            throw new ForkGenException('Missing plan file.');
        }

        if (count($positional) > 1) {
            throw new ForkGenException(sprintf('Unexpected argument "%s".', $positional[1]));
        }

        return $positional[0];
    }

    private function driverName(string|bool|null $value): string
    {
        if ($value === null) {
            return 'auto';
        }

        if ($value === true) {
            throw new ForkGenException('Option "--driver" requires a value.');
        }

        if (!in_array($value, DriverFactory::KNOWN, true)) {
            throw new ForkGenException(sprintf(
                'Invalid --driver value "%s", expected one of: %s.',
                $value,
                implode(', ', DriverFactory::KNOWN),
            ));
        }

        return $value;
    }

    /**
     * Flags must not take a value, value options must have one, unknown names are rejected.
     * Flags and values are written as "--name" and "--name=value", the rest are positional.
     *
     * @param list<string> $arguments
     * @param list<string> $flags
     * @param list<string> $values
     *
     * @return array{0: array<string, string|bool>, 1: list<string>}
     */
    private function options(array $arguments, array $flags, array $values): array
    {
        $options = [];
        $positional = [];

        foreach ($arguments as $argument) {
            if (!str_starts_with($argument, '--')) {
                $positional[] = $argument;

                continue;
            }

            [$name, $value] = array_pad(explode('=', substr($argument, 2), 2), 2, true);

            if (!in_array($name, [...$flags, ...$values], true)) {
                throw new ForkGenException(sprintf('Unknown option "--%s".', $name));
            }

            if (in_array($name, $flags, true) && $value !== true) {
                throw new ForkGenException(sprintf('Option "--%s" does not take a value.', $name));
            }

            if (in_array($name, $values, true) && (!is_string($value) || trim($value) === '')) {
                throw new ForkGenException(sprintf('Option "--%s" requires a value.', $name));
            }

            $options[$name] = $value;
        }

        return [$options, $positional];
    }
}
