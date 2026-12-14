<?php

declare(strict_types=1);

namespace ForkGen\Generate;

/**
 * Result of one run of the mockup compiler (docs/spec.md, sections 29.6 and 29.7).
 *
 * The report counts what the compiler did, or what it would do with "--dry-run", and, in
 * the "--check" mode, lists the differences between the mockups and "templates_dir": a
 * missing template, a template whose bytes differ from its region and an unexpected file in
 * the directory of a mockup. The list is ordered by mockup file name, then by region, so the
 * output is reproducible (section 29.6).
 *
 * Warnings are the legal gaps of section 29.3 — a mockup without regions, an empty region,
 * a mockups directory with no mockup — and are printed as a "warnings:" block, like the
 * build report of section 12.2.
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
     * @param list<string> $warnings  non-fatal gaps of section 29.3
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
        public readonly array $warnings = [],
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

    public function summary(): string
    {
        if ($this->check) {
            $lines = [sprintf(
                'Checked %d region(s) from %d mockup(s) in "%s": %s.',
                $this->regionCount,
                $this->mockupCount,
                $this->templatesDir,
                $this->hasDifferences()
                    ? sprintf('%d difference(s)', count($this->missing) + count($this->differs) + count($this->unexpected))
                    : 'no differences',
            )];

            foreach ($this->missing as $difference) {
                $lines[] = sprintf(
                    '  missing "%s" (region "%s" of "%s")',
                    $difference['file'],
                    $difference['region'],
                    $difference['mockup'],
                );
            }

            foreach ($this->differs as $difference) {
                $lines[] = sprintf(
                    '  differs "%s" (region "%s" of "%s")',
                    $difference['file'],
                    $difference['region'],
                    $difference['mockup'],
                );
            }

            foreach ($this->unexpected as $difference) {
                $lines[] = sprintf(
                    '  unexpected "%s" (no region of "%s" produces it)',
                    $difference['file'],
                    $difference['mockup'],
                );
            }
        } else {
            $lines = [sprintf(
                '%s %d region(s) from %d mockup(s) into "%s" (created: %d, updated: %d, unchanged: %d).',
                $this->dryRun ? 'Would compile' : 'Compiled',
                $this->regionCount,
                $this->mockupCount,
                $this->templatesDir,
                count($this->created),
                count($this->updated),
                count($this->unchanged),
            )];
        }

        if ($this->warnings !== []) {
            $lines[] = 'warnings:';

            foreach ($this->warnings as $warning) {
                $lines[] = '  ' . $warning;
            }
        }

        return implode(PHP_EOL, $lines);
    }
}
