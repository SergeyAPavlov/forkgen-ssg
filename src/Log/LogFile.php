<?php

declare(strict_types=1);

namespace ForkGen\Log;

use ForkGen\Exceptions\ForkGenException;

/**
 * One log file of "log.files" (docs/spec.md, section 31.3): the path of the file and the
 * explicit list of levels it receives. A file is not a second threshold: it gets exactly
 * the levels it lists, so "error" and "warning" can go to a file while "debug" goes to
 * another.
 *
 * Every line of a record carries its own "YYYY-MM-DD HH:MM:SS [level] " prefix (variant A of
 * section 31.4): a record of several lines is one block of the report, and grep finds any
 * line of it by level. The blocks keep their own indentation, which is part of the message
 * text. Time is local time, like the "[HH:MM:SS] " mark of the dev server.
 *
 * The file is opened for the write and closed again: a build that finishes releases its
 * logs, so nothing holds a lock on them afterwards. A failed write is ignored: a full disk
 * or a removed file must not stop a build.
 */
final class LogFile
{
    /**
     * @param list<LogLevel> $levels
     */
    private function __construct(
        private readonly string $path,
        private readonly array $levels,
    ) {}

    /**
     * Checks the file once, so a broken location is reported before the build starts: the
     * directory is created like the cache directory of section 19.3 (a configured log
     * location is the author's decision, not an error of the build), and the file itself
     * must open for appending. The directory must already be left by the location checks of
     * section 2.
     *
     * @param list<LogLevel> $levels
     *
     * @throws ForkGenException when the directory or the file cannot be opened
     */
    public static function append(string $path, array $levels): self
    {
        $directory = dirname($path);

        if (!is_dir($directory) && !@mkdir($directory, 0777, true) && !is_dir($directory)) {
            throw new ForkGenException(sprintf('Cannot create the directory of log file "%s".', $path));
        }

        $handle = @fopen($path, 'ab');

        if ($handle === false) {
            throw new ForkGenException(sprintf('Cannot open log file "%s".', $path));
        }

        fclose($handle);

        return new self($path, $levels);
    }

    /**
     * Writes one record when the file lists its level; a record of several lines becomes
     * one prefixed line per line, so the timestamp and the level repeat on every line.
     */
    public function write(LogLevel $level, string $message): void
    {
        if (!in_array($level, $this->levels, true)) {
            return;
        }

        $handle = @fopen($this->path, 'ab');

        if ($handle === false) {
            return;
        }

        $stamp = date('Y-m-d H:i:s');
        $lines = preg_split('/\r\n|\n|\r/', $message);

        $record = '';

        foreach ($lines === false ? [$message] : $lines as $line) {
            $record .= $stamp . ' [' . $level->value . '] ' . $line . PHP_EOL;
        }

        @fwrite($handle, $record);
        fclose($handle);
    }
}
