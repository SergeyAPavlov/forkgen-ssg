<?php

declare(strict_types=1);

namespace ForkGen\Generate;

use Throwable;

/**
 * Result of a single build: what was written, what failed and how long it took.
 */
final class BuildReport
{
    /**
     * @param list<string>             $written  page paths written to the output directory
     * @param array<string, Throwable> $failures fork key => original render error
     */
    public function __construct(
        public readonly int $pageCount,
        public readonly array $written,
        public readonly array $failures,
        public readonly float $seconds,
        public readonly int $forkCount,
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

        foreach ($this->failures as $key => $error) {
            $lines[] = sprintf('  failed %s: %s', $key, $error->getMessage());
        }

        return implode(PHP_EOL, $lines);
    }
}
