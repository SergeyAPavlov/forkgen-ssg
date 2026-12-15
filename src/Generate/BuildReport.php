<?php

declare(strict_types=1);

namespace ForkGen\Generate;

use ForkGen\Log\LogLevel;
use ForkGen\Render\BlockRenderException;
use Throwable;

/**
 * Result of a single build: what was written, what failed, which pages were skipped and
 * why, notices and how long it took (docs/spec.md, sections 12.2 and 31.2).
 *
 * Failures are keyed by the page path (not by the fork key), so the report points at a
 * URL. A block failure carries its own place — block number, name, repeater item, role,
 * include chain and source — and BuildReport::sources maps the page to its content
 * directory for the errors that have no block context.
 *
 * Skipped pages carry a reason: "no route" for a directory no route matched, and, with
 * the incremental build (section 19.3), "unchanged" for a page served from the cache and
 * "uses now" for a page that is rebuilt every time because its render reads the build
 * moment. Notices are the non-fatal gaps of the content tree and the schema ("route
 * \"/shop/**\" matched nothing"): they are printed in the "notices:" block and do not
 * change the exit code.
 *
 * The 1.4 logging (section 31.2) splits the report into records: the summary line is
 * "short", every failed page is an "error" record of its own, the "written:" block is
 * "report", the "skipped:" block is "info" and the "notices:" block is "notice". A block
 * is one record, so a threshold never cuts it in the middle.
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
     * @param list<string>             $notices  non-fatal build notices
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
        public readonly array $notices = [],
        public readonly ?int $reused = null,
    ) {}

    public function hasFailures(): bool
    {
        return $this->failures !== [];
    }

    /**
     * The report as records with their levels (section 31.2), in the order of the output:
     * the summary, the failed pages, then the "written:", "skipped:" and "notices:" blocks.
     *
     * @return list<array{level: LogLevel, message: string}>
     */
    public function messages(): array
    {
        $messages = [[
            'level' => LogLevel::Short,
            'message' => sprintf(
                'Built %d of %d page(s) in %.3f s (forks: %d%s).',
                count($this->written),
                $this->pageCount,
                $this->seconds,
                $this->forkCount,
                $this->reused === null ? '' : sprintf(', reused: %d', $this->reused),
            ),
        ]];

        foreach ($this->failures as $path => $error) {
            $messages[] = ['level' => LogLevel::Error, 'message' => $this->failure($path, $error)];
        }

        if ($this->written !== []) {
            $messages[] = [
                'level' => LogLevel::Report,
                'message' => $this->block('written:', $this->written, $this->sources),
            ];
        }

        if ($this->skipped !== []) {
            $lines = ['skipped:'];

            foreach ($this->skipped as $path => $reason) {
                $lines[] = sprintf('  %s (%s)', $path, $reason);
            }

            $messages[] = ['level' => LogLevel::Info, 'message' => implode(PHP_EOL, $lines)];
        }

        if ($this->notices !== []) {
            $messages[] = ['level' => LogLevel::Notice, 'message' => $this->block('notices:', $this->notices)];
        }

        return $messages;
    }

    /**
     * The report as one text at a threshold: the records that pass it, in order, separated
     * by the line break of the platform. The default "report" of section 31.2 shows the
     * summary, the written pages and the failures; "debug" shows the whole report.
     */
    public function summary(LogLevel $threshold = LogLevel::Report): string
    {
        $lines = [];

        foreach ($this->messages() as $message) {
            if ($message['level']->atLeast($threshold)) {
                $lines[] = $message['message'];
            }
        }

        return implode(PHP_EOL, $lines);
    }

    /**
     * A block of the report: the header and one "  item (source)" line per item. The source
     * is printed only when known, like the source of a failed page.
     *
     * @param list<string>          $items
     * @param array<string, string> $sources
     */
    private function block(string $header, array $items, array $sources = []): string
    {
        $lines = [$header];

        foreach ($items as $item) {
            $source = $sources[$item] ?? null;
            $lines[] = $source === null ? '  ' . $item : sprintf('  %s (%s)', $item, $source);
        }

        return implode(PHP_EOL, $lines);
    }

    /**
     * A failed page is one record of its own, so the "forkgen: " prefix of the stream stands
     * before its first line instead of indenting the list under a shared header.
     */
    private function failure(string $path, Throwable $error): string
    {
        $line = 'failed ' . $path;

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
