<?php

declare(strict_types=1);

namespace ForkGen\Log;

use ForkGen\Exceptions\ForkGenException;

/**
 * Output of the logging model of docs/spec.md, section 31: one stream (stderr) with a
 * threshold and the log files of "log.files" with their explicit level lists.
 *
 * A record is one level plus a text of one or more lines, for example the whole "written:"
 * block of a build report. The threshold applies to the record as a whole, so a block is
 * never cut in the middle: the reports prepare records, the logger decides which of them the
 * stream and the files see.
 *
 * The stream keeps the text it had before the levels: the raw message for debug, info,
 * report, short and notice, "forkgen: " before the first line of warning, error and fail,
 * and, in the dev server ("serve"), "[HH:MM:SS] " before the first line of the other
 * levels. Continuation lines stay as written — the logger never rewrites a message.
 */
final class Logger
{
    /** Prefix of the console messages that report a problem, same as Application::NAME. */
    public const PREFIX = 'forkgen: ';

    /** @var resource */
    private $stream;

    /** @var list<LogFile> */
    private array $files = [];

    /**
     * @param resource                      $stream stderr of the CLI or the test stream
     * @param array<string, list<LogLevel>> $files  log file path => levels it receives
     * @param bool                          $clock  "[HH:MM:SS] " before the records of the
     *                                              dev server (section 23.3)
     */
    public function __construct(
        $stream,
        private readonly LogLevel $threshold = LogLevel::Report,
        array $files = [],
        private readonly bool $clock = false,
    ) {
        $this->stream = $stream;

        // A log file that cannot be opened is a warning, not a stop: the build keeps its
        // stderr and a broken log location must not cost the pages (section 31.3).
        foreach ($files as $path => $levels) {
            try {
                $this->files[] = LogFile::append($path, $levels);
            } catch (ForkGenException $error) {
                $this->warning($error->getMessage());
            }
        }
    }

    /**
     * Logger of a build that has none: records are discarded, so a hook (section 36) always
     * receives a Logger and an API user of SiteGenerator never needs a stream of its own.
     */
    public static function silent(): self
    {
        $stream = fopen('php://memory', 'r+');

        if ($stream === false) {
            throw new ForkGenException('Cannot open the memory stream of the silent logger.');
        }

        return new self($stream, LogLevel::Fail);
    }

    public function debug(string $message): void
    {
        $this->log(LogLevel::Debug, $message);
    }

    public function info(string $message): void
    {
        $this->log(LogLevel::Info, $message);
    }

    public function report(string $message): void
    {
        $this->log(LogLevel::Report, $message);
    }

    public function short(string $message): void
    {
        $this->log(LogLevel::Short, $message);
    }

    public function notice(string $message): void
    {
        $this->log(LogLevel::Notice, $message);
    }

    public function warning(string $message): void
    {
        $this->log(LogLevel::Warning, $message);
    }

    public function error(string $message): void
    {
        $this->log(LogLevel::Error, $message);
    }

    public function fail(string $message): void
    {
        $this->log(LogLevel::Fail, $message);
    }

    /**
     * Writes a record to the stream when it passes the threshold and to every log file that
     * lists its level.
     */
    public function log(LogLevel $level, string $message): void
    {
        if ($level->atLeast($this->threshold)) {
            fwrite($this->stream, $this->streamText($level, $message));
        }

        foreach ($this->files as $file) {
            $file->write($level, $message);
        }
    }

    /**
     * Writes the records of a report (BuildReport, MockupReport) in their order.
     *
     * @param list<array{level: LogLevel, message: string}> $records
     */
    public function records(array $records): void
    {
        foreach ($records as $record) {
            $this->log($record['level'], $record['message']);
        }
    }

    /**
     * Record as the stream shows it: one prefix before the first line of the message, the
     * rest as written, one trailing line break.
     */
    private function streamText(LogLevel $level, string $message): string
    {
        $prefix = match (true) {
            $level === LogLevel::Warning, $level === LogLevel::Error, $level === LogLevel::Fail => self::PREFIX,
            $this->clock => '[' . date('H:i:s') . '] ',
            default => '',
        };

        return $prefix . $message . PHP_EOL;
    }
}
