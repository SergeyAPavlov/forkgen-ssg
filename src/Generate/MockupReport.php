<?php

declare(strict_types=1);

namespace ForkGen\Generate;

use ForkGen\Log\LogLevel;

/**
 * Result of one run of the mockup compiler (docs/spec.md, sections 29.6 and 29.7).
 *
 * The report counts what the compiler did, or what it would do with "--dry-run", and, in
 * the "--check" mode, lists the differences between the mockups and "templates_dir": a
 * missing template, a template whose bytes differ from its region and an unexpected file in
 * the directory of a mockup. The list is ordered by mockup file name, then by region, so the
 * output is reproducible (section 29.6).
 *
 * Notices are the legal gaps of section 29.3 — a mockup without regions, an empty region,
 * a mockups directory with no mockup — and are printed as a "notices:" block, like the
 * build report of section 12.2.
 *
 * The 1.4 logging (section 31.2) splits the report into records: the summary line is
 * "short", every difference of "--check" is an "error" record of its own, the "created:"
 * and "updated:" blocks are "report", the "unchanged:" block is "info" and the "notices:"
 * block is "notice". A block is one record, so a threshold never cuts it in the middle.
 */
final class MockupReport
{
    /**
     * @param list<string> $created   template files written, or that would be written
     * @param list<string> $updated   template files rewritten, or that would be rewritten
     * @param list<string> $unchanged template files whose bytes already match their region
     * @param list<array{file: string, region: string, mockup: string}> $missing
     *                                "--check": expected template files that do not exist
     * @param list<array{file: string, region: string, mockup: string}> $differs
     *                                "--check": template files whose bytes differ from the region
     * @param list<array{file: string, mockup: string}> $unexpected
     *                                "--check": files in a mockup directory no region produces
     * @param list<string> $notices   non-fatal gaps of section 29.3
     */
    public function __construct(
        public readonly int $mockupCount,
        public readonly int $regionCount,
        public readonly string $templatesDir,
        public readonly array $created = [],
        public readonly array $updated = [],
        public readonly array $unchanged = [],
        public readonly array $missing = [],
        public readonly array $differs = [],
        public readonly array $unexpected = [],
        public readonly array $notices = [],
        public readonly bool $dryRun = false,
        public readonly bool $check = false,
    ) {}

    /**
     * Whether "templates_dir" corresponds to the mockups (section 29.7): only "--check"
     * reports differences, so a compile or a dry run never fails on them.
     */
    public function hasDifferences(): bool
    {
        return $this->missing !== [] || $this->differs !== [] || $this->unexpected !== [];
    }

    /**
     * The report as records with their levels (section 31.2), in the order of the output:
     * the summary, the differences of "--check", then the "created:"/"updated:",
     * "unchanged:" and "notices:" blocks.
     *
     * @return list<array{level: LogLevel, message: string}>
     */
    public function messages(): array
    {
        $messages = [[
            'level' => LogLevel::Short,
            'message' => $this->check
                ? sprintf(
                    'Checked %d region(s) from %d mockup(s) in "%s": %s.',
                    $this->regionCount,
                    $this->mockupCount,
                    $this->templatesDir,
                    $this->hasDifferences()
                        ? sprintf('%d difference(s)', count($this->missing) + count($this->differs) + count($this->unexpected))
                        : 'no differences',
                )
                : sprintf(
                    '%s %d region(s) from %d mockup(s) into "%s" (created: %d, updated: %d, unchanged: %d).',
                    $this->dryRun ? 'Would compile' : 'Compiled',
                    $this->regionCount,
                    $this->mockupCount,
                    $this->templatesDir,
                    count($this->created),
                    count($this->updated),
                    count($this->unchanged),
                ),
        ]];

        foreach ($this->missing as $difference) {
            $messages[] = ['level' => LogLevel::Error, 'message' => sprintf(
                'missing "%s" (region "%s" of "%s")',
                $difference['file'],
                $difference['region'],
                $difference['mockup'],
            )];
        }

        foreach ($this->differs as $difference) {
            $messages[] = ['level' => LogLevel::Error, 'message' => sprintf(
                'differs "%s" (region "%s" of "%s")',
                $difference['file'],
                $difference['region'],
                $difference['mockup'],
            )];
        }

        foreach ($this->unexpected as $difference) {
            $messages[] = ['level' => LogLevel::Error, 'message' => sprintf(
                'unexpected "%s" (no region of "%s" produces it)',
                $difference['file'],
                $difference['mockup'],
            )];
        }

        if ($this->created !== []) {
            $messages[] = ['level' => LogLevel::Report, 'message' => self::block('created:', $this->created)];
        }

        if ($this->updated !== []) {
            $messages[] = ['level' => LogLevel::Report, 'message' => self::block('updated:', $this->updated)];
        }

        if ($this->unchanged !== []) {
            $messages[] = ['level' => LogLevel::Info, 'message' => self::block('unchanged:', $this->unchanged)];
        }

        if ($this->notices !== []) {
            $messages[] = ['level' => LogLevel::Notice, 'message' => self::block('notices:', $this->notices)];
        }

        return $messages;
    }

    /**
     * The report as one text at a threshold: the records that pass it, in order, separated
     * by the line break of the platform. The default "report" of section 31.2 shows the
     * summary, the written templates and the differences of "--check".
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
     * @param list<string> $items
     */
    private static function block(string $header, array $items): string
    {
        $lines = [$header];

        foreach ($items as $item) {
            $lines[] = '  ' . $item;
        }

        return implode(PHP_EOL, $lines);
    }
}
