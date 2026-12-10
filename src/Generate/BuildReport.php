<?php

declare(strict_types=1);

namespace ForkGen\Generate;

use Throwable;

/**
 * Result of a single build: what was written, what failed and how long it took.
 *
 * Failures are keyed by the page path (not by the fork key), so the report points
 * at a URL, and BuildReport::sources maps it to the file that produced the page.
 */
final class BuildReport
{
    /**
     * @param list<string>             $written  page paths written to the output directory
     * @param array<string, Throwable> $failures page path => original render error
     * @param array<string, string>    $sources  page path => source file of every page
     */
    public function __construct(
        public readonly int $pageCount,
        public readonly array $written,
        public readonly array $failures,
        public readonly float $seconds,
        public readonly int $forkCount,
        public readonly array $sources = [],
    ) {
    }

    public function hasFailures(): bool
    {
        return $this->failures !== [];
    }

    public function summary(): string
    {
        $lines = [sprintf(
            'Built %d of %d page(s) in %.3f s (forks: %d).',
            count($this->written),
            $this->pageCount,
            $this->seconds,
            $this->forkCount
        )];

        foreach ($this->failures as $path => $error) {
            $source = $this->sources[$path] ?? null;

            $lines[] = sprintf(
                '  failed %s%s: %s',
                $path,
                $source === null ? '' : ' (' . $source . ')',
                $error->getMessage()
            );
        }

        return implode(PHP_EOL, $lines);
    }
}
