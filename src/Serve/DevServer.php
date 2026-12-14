<?php

declare(strict_types=1);

namespace ForkGen\Serve;

use ForkGen\Config\SiteConfig;
use ForkGen\Generate\BuildReport;
use ForkGen\Generate\SiteGenerator;
use Throwable;

/**
 * Development server of docs/spec.md, section 23.
 *
 * The built-in PHP server serves the output directory as a child process, and the same
 * process rebuilds the site when the sources change: TreeWatcher polls the tree, every
 * change runs a fresh SiteGenerator. A fresh generator matters — template and field caches
 * live in the objects, so a reused one would render the previous template.
 *
 * The incremental build (section 19.3) is forced on regardless of the config: the point of
 * the dev mode is a rebuild of the edited page, not of the whole site. The cache stays the
 * one of section 19.3, so "serve" writes "<cache_dir>/cache.json" even when the config
 * says "incremental: false".
 *
 * The request log of the built-in server goes to a temporary file: proc_open() pipes cannot
 * be read without blocking on Windows (stream_set_blocking() has no effect there), and the
 * log is interesting only when the server dies — then its tail is printed.
 *
 * A failing build never stops the server: the report goes to stdout, the error to stderr,
 * and the loop waits for the next change. Only a broken config at start (the output
 * directory is unknown then) and an unusable port end the process.
 */
final class DevServer
{
    public const HOST = '127.0.0.1';

    public const DEFAULT_PORT = 8000;

    /**
     * Poll interval. Windows cannot watch a tree without extra dependencies, and 250 ms
     * keeps the rebuild latency below the time an editor needs to switch to the browser.
     */
    private const POLL_MICROSECONDS = 250_000;

    /** How many changed paths a single report line names before "and N more". */
    private const MAX_REPORTED_PATHS = 3;

    /** @var resource */
    private $stdout;

    /** @var resource */
    private $stderr;

    /** @var resource|null */
    private $process = null;

    /** Log of the built-in server: request lines and a reason when it cannot start. */
    private ?string $logFile = null;

    /**
     * @param int           $port   port of the built-in server
     * @param string|null   $now    build moment of every rebuild (the "--now" option)
     * @param resource|null $stdout
     * @param resource|null $stderr
     */
    public function __construct(
        private readonly SiteConfig $config,
        private readonly TreeWatcher $watcher,
        private readonly int $port = self::DEFAULT_PORT,
        private readonly ?string $now = null,
        $stdout = null,
        $stderr = null,
    ) {
        $this->stdout = $stdout ?? STDOUT;
        $this->stderr = $stderr ?? STDERR;
    }

    public function __destruct()
    {
        $this->stop();
    }

    /**
     * Builds the site, serves the output directory and rebuilds on changes until the
     * process is interrupted. Returns only when the server cannot be started or stops
     * unexpectedly.
     */
    public function run(): int
    {
        if (!$this->portAvailable()) {
            $this->error(sprintf(
                'Port %d is already in use; pass another one with --port.',
                $this->port,
            ));

            return 1;
        }

        $this->build();

        if (!$this->ensureOutputDirectory()) {
            return 1;
        }

        if (!$this->startServer()) {
            $this->reportServerLog();

            return 1;
        }

        $this->installInterruptHandler();

        $this->report(sprintf(
            'serving %s at http://%s:%d/ (Ctrl+C to stop)',
            $this->config->outputDir,
            self::HOST,
            $this->port,
        ));

        while (true) {
            if ($this->serverStopped()) {
                $this->reportServerLog();
                $this->error('The PHP built-in server stopped.');

                return 1;
            }

            $this->tick();

            usleep(self::POLL_MICROSECONDS);
        }
    }

    /**
     * One poll of the loop: rebuilds the site when the watched tree changed. Returns
     * whether a rebuild ran.
     */
    public function tick(): bool
    {
        $changed = $this->watcher->poll();

        if ($changed === []) {
            return false;
        }

        $this->report('changed: ' . $this->changedPaths($changed));
        $this->build();

        return true;
    }

    /**
     * Incremental build of the whole site. A broken config, schema or route throws, and a
     * failed page lands in the report; both are printed and neither ends the loop.
     */
    public function build(): ?BuildReport
    {
        try {
            $report = (new SiteGenerator($this->config))->build(incremental: true, now: $this->now);
        } catch (Throwable $error) {
            $this->error($error->getMessage());

            return null;
        }

        $this->report($report->summary());

        return $report;
    }

    /**
     * Stops the built-in server and removes its log.
     */
    public function stop(): void
    {
        if ($this->process !== null) {
            proc_terminate($this->process);
            proc_close($this->process);
            $this->process = null;
        }

        if ($this->logFile !== null) {
            @unlink($this->logFile);
            $this->logFile = null;
        }
    }

    private function startServer(): bool
    {
        $logFile = tempnam(sys_get_temp_dir(), 'forkgen-serve-');

        if ($logFile === false) {
            $this->error('Cannot create a log file for the PHP built-in server.');

            return false;
        }

        $this->logFile = $logFile;

        $command = [PHP_BINARY, '-S', self::HOST . ':' . $this->port, '-t', $this->config->outputDir];

        // No pipes: stream_set_blocking() does not affect proc_open() pipes on Windows, so
        // reading them in the loop would block the first read until the server exits. The
        // request log goes to a temporary file and is shown only when the server dies.
        $descriptors = [
            0 => ['file', self::nullDevice(), 'r'],
            1 => ['file', self::nullDevice(), 'w'],
            2 => ['file', $logFile, 'a'],
        ];

        $pipes = [];
        $process = proc_open($command, $descriptors, $pipes);

        if (!is_resource($process)) {
            $this->error('Cannot start the PHP built-in server.');

            return false;
        }

        $this->process = $process;

        return true;
    }

    /**
     * The built-in server needs an existing document root, and the first build may have
     * failed before creating the output directory.
     */
    private function ensureOutputDirectory(): bool
    {
        $directory = $this->config->outputDir;

        if (is_dir($directory)) {
            return true;
        }

        if (!mkdir($directory, 0777, true) && !is_dir($directory)) {
            $this->error(sprintf('Cannot create directory "%s".', $directory));

            return false;
        }

        return true;
    }

    private function nullDevice(): string
    {
        return PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    }

    /**
     * Last lines of the server log, printed when the server ends unexpectedly: the request
     * log itself stays out of the rebuild report.
     */
    private function reportServerLog(): void
    {
        if ($this->logFile === null) {
            return;
        }

        $lines = is_file($this->logFile)
            ? file($this->logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)
            : false;

        if ($lines === false) {
            return;
        }

        foreach (array_slice($lines, -10) as $line) {
            fwrite($this->stderr, '  ' . $line . PHP_EOL);
        }
    }

    private function serverStopped(): bool
    {
        if ($this->process === null) {
            return true;
        }

        return !proc_get_status($this->process)['running'];
    }

    /**
     * Windows delivers Ctrl+C to the whole console, but the child is not reaped by the
     * parent's shutdown: the handler stops it explicitly. On POSIX the signal reaches the
     * process group, so both processes end together.
     */
    private function installInterruptHandler(): void
    {
        if (PHP_OS_FAMILY !== 'Windows' || !function_exists('sapi_windows_set_ctrl_handler')) {
            return;
        }

        sapi_windows_set_ctrl_handler(function (int $event): void {
            $this->stop();
            exit(0);
        });
    }

    private function portAvailable(): bool
    {
        $socket = @fsockopen(self::HOST, $this->port, $errorCode, $errorMessage, 0.1);

        if ($socket === false) {
            return true;
        }

        fclose($socket);

        return false;
    }

    /**
     * @param list<string> $paths
     */
    private function changedPaths(array $paths): string
    {
        $shown = array_map(self::display(...), array_slice($paths, 0, self::MAX_REPORTED_PATHS));

        if (count($paths) > self::MAX_REPORTED_PATHS) {
            $shown[] = sprintf('and %d more', count($paths) - self::MAX_REPORTED_PATHS);
        }

        return implode(', ', $shown);
    }

    /**
     * Path as the user typed it where possible: relative to the working directory of the
     * CLI, which is also the base of the default "--config" value.
     */
    private static function display(string $path): string
    {
        $root = str_replace('\\', '/', rtrim((string) getcwd(), '\\/'));
        $normalized = str_replace('\\', '/', $path);

        return $root !== '' && str_starts_with($normalized, $root . '/')
            ? substr($normalized, strlen($root) + 1)
            : $normalized;
    }

    private function report(string $message): void
    {
        fwrite($this->stdout, '[' . date('H:i:s') . '] ' . $message . PHP_EOL);
    }

    private function error(string $message): void
    {
        fwrite($this->stderr, 'forkgen: ' . $message . PHP_EOL);
    }
}
