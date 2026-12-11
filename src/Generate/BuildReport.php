<?php

declare(strict_types=1);

namespace ForkGen\Generate;

use ForkGen\Render\BlockRenderException;
use Throwable;

/**
 * Result of a single build: what was written, what failed, which pages were skipped and
 * why, warnings and how long it took (docs/spec.md, section 12.2).
 *
 * Failures are keyed by the page path (not by the fork key), so the report points at a
 * URL. A block failure carries its own place — block number, name, repeater item, role,
 * include chain and source — and BuildReport::sources maps the page to its content
 * directory for the errors that have no block context.
 *
 * Skipped pages carry a reason: "no route" for a directory no route matched, and, with
 * the incremental build (section 19.3), "unchanged" for a page served from the cache and
 * "uses now" for a page that is rebuilt every time because its render reads the build
 * moment.
 */
final class BuildReport
{
    public const SKIP_NO_ROUTE = 'no route';

    public const SKIP_UNCHANGED = 'unchanged';

    public const SKIP_USES_NOW = 'uses now';

    /**
     * @param list<string>             $written  page paths written to the output directory
     * @param array<string, Throwable> $failures page path => original render error
     * @param array<string, string>    $sources  page path => content directory of every page
     * @param array<string, string>    $skipped  path => reason ("no route", "unchanged", "uses now")
     * @param list<string>             $warnings non-fatal build warnings
     * @param int|null                 $reused   pages reused from the cache; null when the build is not incremental
     */
    public function __construct(
        public readonly int $pageCount,
        public readonly array $written,
        public readonly array $failures,
        public readonly float $seconds,
        public readonly int $forkCount,
        public readonly array $sources = [],
        public readonly array $skipped = [],
        public readonly array $warnings = [],
        public readonly ?int $reused = null,
    ) {
    }

    public function hasFailures(): bool
    {
        return $this->failures !== [];
    }

    public function summary(): string
    {
        $lines = [sprintf(
            'Built %d of %d page(s) in %.3f s (forks: %d%s).',
            count($this->written),
            $this->pageCount,
            $this->seconds,
            $this->forkCount,
            $this->reused === null ? '' : sprintf(', reused: %d', $this->reused)
        )];

        foreach ($this->failures as $path => $error) {
            $lines[] = $this->failure($path, $error);
        }

        if ($this->skipped !== []) {
            $lines[] = 'skipped:';

            foreach ($this->skipped as $path => $reason) {
                $lines[] = sprintf('  %s (%s)', $path, $reason);
            }
        }

        if ($this->warnings !== []) {
            $lines[] = 'warnings:';

            foreach ($this->warnings as $warning) {
                $lines[] = '  ' . $warning;
            }
        }

        return implode(PHP_EOL, $lines);
    }

    private function failure(string $path, Throwable $error): string
    {
        $line = '  failed ' . $path;

        if ($error instanceof BlockRenderException) {
            $line .= sprintf(' block #%d "%s"', $error->blockNumber, $error->blockName);

            if ($error->itemPath !== null) {
                $line .= sprintf(' item "%s"', $error->itemPath);
            }

            if ($error->role !== null) {
                $line .= ' ' . $error->role;
            }

            if ($error->includeChain !== []) {
                $line .= sprintf(' include "%s"', implode(' → ', $error->includeChain));
            }
        }

        $source = $error instanceof BlockRenderException
            ? $error->source
            : ($this->sources[$path] ?? null);

        if ($source !== null) {
            $line .= ' (' . $source . ')';
        }

        return $line . ': ' . $error->getMessage();
    }
}
