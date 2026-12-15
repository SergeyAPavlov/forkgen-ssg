<?php

declare(strict_types=1);

namespace ForkGen\Log;

/**
 * Levels of the logging model of docs/spec.md, section 31.2, in the order of the scale:
 * debug, info, report, short, notice, warning, error, fail. A record is printed when its
 * level is the threshold or a more severe one, so "report" (the default) shows the summary
 * line of "short" and the errors of "error", but not the "info" details.
 *
 * The names are the values of "log.level", "log.files" and the "--log" option, so the enum
 * is string-backed and LogLevel::tryFrom() parses a config or CLI value.
 */
enum LogLevel: string
{
    case Debug = 'debug';
    case Info = 'info';
    case Report = 'report';
    case Short = 'short';
    case Notice = 'notice';
    case Warning = 'warning';
    case Error = 'error';
    case Fail = 'fail';

    /**
     * Position in the scale: debug is 0, fail is 7.
     */
    public function rank(): int
    {
        return match ($this) {
            self::Debug => 0,
            self::Info => 1,
            self::Report => 2,
            self::Short => 3,
            self::Notice => 4,
            self::Warning => 5,
            self::Error => 6,
            self::Fail => 7,
        };
    }

    /**
     * Whether a record of this level passes the threshold: the record is printed when its
     * level is the threshold or a more severe one.
     */
    public function atLeast(self $threshold): bool
    {
        return $this->rank() >= $threshold->rank();
    }

    /**
     * @return list<string>
     */
    public static function names(): array
    {
        return array_map(static fn(self $level): string => $level->value, self::cases());
    }

    /**
     * The list of known levels as the messages of section 12.3 show it.
     */
    public static function known(): string
    {
        return implode(', ', self::names());
    }
}
