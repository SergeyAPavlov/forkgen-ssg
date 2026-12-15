<?php

declare(strict_types=1);

namespace ForkGen\Tests\Log;

use ForkGen\Log\LogLevel;
use PHPUnit\Framework\TestCase;

/**
 * The scale of docs/spec.md, section 31.2: debug, info, report, short, notice, warning,
 * error, fail — a record is printed when its level is the threshold or a more severe one.
 */
final class LogLevelTest extends TestCase
{
    public function testTheScaleRunsFromDebugToFail(): void
    {
        self::assertSame(
            'debug, info, report, short, notice, warning, error, fail',
            LogLevel::known(),
        );
        self::assertSame(
            ['debug', 'info', 'report', 'short', 'notice', 'warning', 'error', 'fail'],
            LogLevel::names(),
        );

        foreach (LogLevel::cases() as $level) {
            self::assertSame($level, LogLevel::tryFrom($level->value), $level->value);
        }

        self::assertNull(LogLevel::tryFrom('verbos'));
    }

    public function testRankGrowsWithSeverity(): void
    {
        $cases = LogLevel::cases();

        for ($i = 0; $i < count($cases); $i++) {
            self::assertSame($i, $cases[$i]->rank(), $cases[$i]->value);

            for ($j = 0; $j < count($cases); $j++) {
                self::assertSame(
                    $i >= $j,
                    $cases[$i]->atLeast($cases[$j]),
                    sprintf('%s at threshold %s', $cases[$i]->value, $cases[$j]->value),
                );
            }
        }
    }

    public function testTheDefaultReportThresholdShowsTheSummaryAndTheErrors(): void
    {
        $threshold = LogLevel::Report;

        self::assertFalse(LogLevel::Debug->atLeast($threshold));
        self::assertFalse(LogLevel::Info->atLeast($threshold));
        self::assertTrue(LogLevel::Short->atLeast($threshold));
        self::assertTrue(LogLevel::Notice->atLeast($threshold));
        self::assertTrue(LogLevel::Error->atLeast($threshold));
        self::assertTrue(LogLevel::Fail->atLeast($threshold));
    }
}
