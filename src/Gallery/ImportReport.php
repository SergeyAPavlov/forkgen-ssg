<?php

declare(strict_types=1);

namespace ForkGen\Gallery;

/**
 * Result of a gallery import (docs/spec.md, section 34): the summary, the skipped files with
 * the reason, the list of files (planned or written) and the routes.yaml snippet of the
 * layout.
 */
final class ImportReport
{
    /**
     * @param list<string> $skipped file names skipped by the "skip" regex
     * @param list<string> $files   paths relative to the target directory, sorted
     * @param list<string> $routes  lines of the routes.yaml snippet
     */
    public function __construct(
        public readonly bool $dryRun,
        public readonly string $driver,
        public readonly string $target,
        public readonly int $frames,
        public readonly array $skipped,
        public readonly array $files,
        public readonly array $routes,
    ) {}

    /**
     * Text of the report: the summary, `skipped:`, `written:` (or `would write:` for a dry
     * run) and the routes block.
     *
     * @return list<string>
     */
    public function lines(): array
    {
        $lines = [$this->dryRun
            ? sprintf(
                'Dry run: %d frame(s), %d file(s) would be written to "%s" (driver: %s).',
                $this->frames,
                count($this->files),
                $this->target,
                $this->driver,
            )
            : sprintf(
                'Imported %d frame(s), %d file(s) into "%s" (driver: %s).',
                $this->frames,
                count($this->files),
                $this->target,
                $this->driver,
            )];

        if ($this->skipped !== []) {
            $lines[] = 'skipped:';

            foreach ($this->skipped as $name) {
                $lines[] = '  ' . $name . ' (skip)';
            }
        }

        if ($this->files !== []) {
            $lines[] = $this->dryRun ? 'would write:' : 'written:';

            foreach ($this->files as $file) {
                $lines[] = '  ' . $file;
            }
        }

        $lines[] = 'routes.yaml:';

        foreach ($this->routes as $line) {
            $lines[] = $line;
        }

        return $lines;
    }
}
