<?php

declare(strict_types=1);

namespace ForkGen\Generate;

use ForkGen\Render\BlockRenderException;
use Throwable;

/**
 * Result of a single build: what was written, what failed, which directories no route
 * matched, warnings and how long it took (docs/spec.md, section 12.2).
 *
 * Failures are keyed by the page path (not by the fork key), so the report points at a
 * URL. A block failure carries its own place — block number, name, repeater item, role,
 * include chain and source — and BuildReport::sources maps the page to its content
 * directory for the errors that have no block context.
 */
final class BuildReport
{
    /**
     * @param list<string>             $written  page paths written to the output directory
     * @param array<string, Throwable> $failures page path => original render error
     * @param array<string, string>    $sources  page path => content directory of every page
     * @param list<string>             $skipped  URL paths of directories no route matched
     * @param list<string>             $warnings non-fatal build warnings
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
            $lines[] = $this->failure($path, $error);
        }

        if ($this->skipped !== []) {
            $lines[] = 'skipped:';

            foreach ($this->skipped as $path) {
                $lines[] = '  ' . $path . ' (no route)';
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
