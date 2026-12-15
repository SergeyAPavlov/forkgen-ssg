<?php

declare(strict_types=1);

namespace ForkGen\Generate;

use ForkGen\Config\SiteConfig;
use ForkGen\Content\Mockup;
use ForkGen\Exceptions\ForkGenException;
use ForkGen\Log\Logger;
use ForkGen\Render\TemplateScanner;

/**
 * Compiles the mockups of "mockups_dir" into block templates of "templates_dir"
 * (docs/spec.md, sections 29.3–29.7).
 *
 * The mapping is one to one and needs no manifest: the region "hero" of "home.html" becomes
 * "<templates_dir>/home/hero.html", the template name "home/hero" (section 29.5). The
 * directory "<templates_dir>/<mockup>/" belongs to the compiler, so a file no region of the
 * mockup produces stops the run instead of being overwritten, and "--force" allows writing
 * next to it but never deletes anything (section 29.5).
 *
 * Three modes share one plan: a compile writes the templates, "--dry-run" prints the counts
 * of the same plan and "--check" answers whether "templates_dir" corresponds to the mockups.
 * The plan is built by mockup file name and region order, so the report and the writes are
 * reproducible (section 29.6). A compile compares bytes rather than timestamps, so the cache
 * and "--now" play no part in it.
 *
 * Only "--check" looks at the placeholders of existing files: the body of the region is
 * copied as written, and whether a placeholder knows its field depends on the content and
 * the routes, so names are left to the build (section 29.7). A broken placeholder, though,
 * is a typo in the template and fails the check.
 *
 * The logger of section 31.2 is optional and only receives "debug" records: which mockup
 * was parsed into how many regions and which template was written. It plays no part in the
 * result, so a compiler without a logger is silent.
 */
final class MockupCompiler
{
    public function __construct(
        private readonly SiteConfig $config,
        private readonly ?Logger $logger = null,
    ) {}

    /**
     * Writes the templates of the mockups; with "--dry-run" only reports what it would do.
     * Nothing is written when a mockup is broken or when a directory of a mockup holds a
     * file no region produces and "--force" is absent (section 29.6).
     *
     * @throws ForkGenException with every markup error, stray files or a failed write
     */
    public function compile(string $mockupsDir, bool $dryRun = false, bool $force = false): MockupReport
    {
        [$mockups, $warnings] = $this->mockups($mockupsDir);
        $plan = $this->plan($mockups);

        $this->refuseStrayFiles($mockups, $force);

        $created = [];
        $updated = [];
        $unchanged = [];

        foreach ($plan as $item) {
            if (!is_file($item['file'])) {
                $created[] = $item['file'];
            } elseif ($this->contents($item['file']) !== $item['body']) {
                $updated[] = $item['file'];
            } else {
                $unchanged[] = $item['file'];

                continue;
            }

            if (!$dryRun) {
                $this->write($item['file'], $item['body']);
            }
        }

        return new MockupReport(
            mockupCount: count($mockups),
            regionCount: count($plan),
            templatesDir: $this->config->templatesDir,
            created: $created,
            updated: $updated,
            unchanged: $unchanged,
            notices: $warnings,
            dryRun: $dryRun,
        );
    }

    /**
     * Compares "templates_dir" with the mockups (section 29.7): markup errors and broken
     * placeholders stop the run, while a missing template, a template of other bytes and an
     * unexpected file are reported as differences of the report.
     *
     * @throws ForkGenException with every markup error or broken placeholder
     */
    public function check(string $mockupsDir, bool $force = false): MockupReport
    {
        [$mockups, $warnings] = $this->mockups($mockupsDir);
        $plan = $this->plan($mockups);

        $missing = [];
        $differs = [];
        $unexpected = [];
        $errors = [];

        foreach ($plan as $item) {
            $difference = [
                'file' => $item['file'],
                'region' => $item['region'],
                'mockup' => $item['mockup']->file,
            ];

            if (!is_file($item['file'])) {
                $missing[] = $difference;

                continue;
            }

            if ($this->contents($item['file']) !== $item['body']) {
                $differs[] = $difference;
            }
        }

        foreach ($mockups as $mockup) {
            $directory = $this->targetDir($mockup);
            $expected = $this->expectedTemplates($mockup);

            foreach ($this->htmlFiles($directory) as $file) {
                // Without "--force" a stray template is a difference: it looks like a
                // working template but disappears at the first compile (section 29.7).
                if (!in_array(basename($file), $expected, true) && !$force) {
                    $unexpected[] = ['file' => $file, 'mockup' => $mockup->file];
                }

                $problem = TemplateScanner::syntaxProblem($this->contents($file), $file);

                if ($problem !== null) {
                    $errors[] = $problem;
                }
            }
        }

        if ($errors !== []) {
            throw new ForkGenException(implode(PHP_EOL, $errors));
        }

        return new MockupReport(
            mockupCount: count($mockups),
            regionCount: count($plan),
            templatesDir: $this->config->templatesDir,
            missing: $missing,
            differs: $differs,
            unexpected: $unexpected,
            notices: $warnings,
            check: true,
        );
    }

    /**
     * Reads the mockups of the directory in the deterministic order of section 29.6: file
     * names sorted, no subdirectories, no files of another extension. Files whose name
     * starts with "_" are drafts and are skipped, like hidden files.
     *
     * @return array{list<Mockup>, list<string>} mockups and their warnings
     *
     * @throws ForkGenException when the directory does not exist or a mockup is broken
     */
    private function mockups(string $directory): array
    {
        if (!is_dir($directory)) {
            throw new ForkGenException(sprintf('Mockups directory "%s" does not exist.', $directory));
        }

        $entries = scandir($directory);

        if ($entries === false) {
            throw new ForkGenException(sprintf('Cannot read directory "%s".', $directory));
        }

        sort($entries, SORT_STRING);

        $mockups = [];
        $errors = [];
        $warnings = [];

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || str_starts_with($entry, '.') || str_starts_with($entry, '_')) {
                continue;
            }

            if (pathinfo($entry, PATHINFO_EXTENSION) !== 'html') {
                continue;
            }

            $file = $directory . DIRECTORY_SEPARATOR . $entry;

            if (!is_file($file)) {
                continue;
            }

            $mockup = Mockup::fromFile($file);

            $this->logger?->debug(sprintf('mockup %s: %d region(s)', $file, count($mockup->regions)));

            array_push($errors, ...$mockup->errors);
            array_push($warnings, ...$mockup->warnings);
            $mockups[] = $mockup;
        }

        if ($errors !== []) {
            throw new ForkGenException(implode(PHP_EOL, $errors));
        }

        if ($mockups === []) {
            $warnings[] = sprintf('no mockups in "%s"', $directory);
        }

        return [$mockups, $warnings];
    }

    /**
     * Regions of the mockups in the order of the report: mockup by file name, region by
     * appearance (section 29.6). The file is the one-to-one template of the region.
     *
     * @param list<Mockup> $mockups
     *
     * @return list<array{mockup: Mockup, region: string, file: string, body: string}>
     */
    private function plan(array $mockups): array
    {
        $plan = [];

        foreach ($mockups as $mockup) {
            foreach ($mockup->regions as $region => $body) {
                $plan[] = [
                    'mockup' => $mockup,
                    'region' => $region,
                    'file' => $this->templateFile($mockup, $region),
                    'body' => $body,
                ];
            }
        }

        return $plan;
    }

    /**
     * Template of a region: "<templates_dir>/<mockup>/<region>.html" (section 29.5).
     */
    private function templateFile(Mockup $mockup, string $region): string
    {
        return $this->targetDir($mockup) . DIRECTORY_SEPARATOR . $region . '.html';
    }

    /**
     * Directory owned by the compiler for one mockup.
     */
    private function targetDir(Mockup $mockup): string
    {
        return $this->config->templatesDir . DIRECTORY_SEPARATOR . $mockup->name;
    }

    /**
     * File names of the regions, the only files the directory of a mockup may hold.
     *
     * @return list<string>
     */
    private function expectedTemplates(Mockup $mockup): array
    {
        return array_map(
            static fn(string $region): string => $region . '.html',
            array_keys($mockup->regions),
        );
    }

    /**
     * Files directly inside the directory, sorted by name; subdirectories are not produced
     * by the compiler and hidden files are not templates. An absent directory has no files.
     *
     * @return list<string>
     */
    private function files(string $directory): array
    {
        if (!is_dir($directory)) {
            return [];
        }

        $entries = scandir($directory);

        if ($entries === false) {
            throw new ForkGenException(sprintf('Cannot read directory "%s".', $directory));
        }

        sort($entries, SORT_STRING);

        $files = [];

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || str_starts_with($entry, '.')) {
                continue;
            }

            $file = $directory . DIRECTORY_SEPARATOR . $entry;

            if (is_file($file)) {
                $files[] = $file;
            }
        }

        return $files;
    }

    /**
     * Templates of the directory: the files "--check" and the placeholder scan look at
     * (section 29.7).
     *
     * @return list<string>
     */
    private function htmlFiles(string $directory): array
    {
        return array_values(array_filter(
            $this->files($directory),
            static fn(string $file): bool => pathinfo($file, PATHINFO_EXTENSION) === 'html',
        ));
    }

    /**
     * A file of the directory of a mockup that no region produces (section 29.5): the
     * compiler refuses to run into it, because a partial that happens to sit in a directory
     * of the same name is not a template of the mockup. "--force" writes next to it, the
     * compiler never deletes it.
     *
     * @param list<Mockup> $mockups
     *
     * @throws ForkGenException with every stray file
     */
    private function refuseStrayFiles(array $mockups, bool $force): void
    {
        $strays = $this->strayFiles($mockups);

        if ($force) {
            foreach ($strays as $stray) {
                $this->logger?->warning(sprintf(
                    'Stray file "%s" in "%s" is kept by --force: no region of "%s" produces it.',
                    $stray['file'],
                    $stray['directory'],
                    $stray['mockup'],
                ));
            }

            return;
        }

        $errors = [];

        foreach ($strays as $stray) {
            $errors[] = sprintf(
                'Stray file "%s" in "%s": no region of "%s" produces it (pass --force to write anyway).',
                $stray['file'],
                $stray['directory'],
                $stray['mockup'],
            );
        }

        if ($errors !== []) {
            throw new ForkGenException(implode(PHP_EOL, $errors));
        }
    }

    /**
     * Files of the directories of the mockups that no region produces (section 29.5): a
     * partial that happens to sit in a directory of the same name is not a template of the
     * mockup. The compiler never deletes them; without "--force" they stop the run, with it
     * they are kept and reported as "warning" records of section 31.2.
     *
     * @param list<Mockup> $mockups
     *
     * @return list<array{file: string, directory: string, mockup: string}>
     */
    private function strayFiles(array $mockups): array
    {
        $strays = [];

        foreach ($mockups as $mockup) {
            $directory = $this->targetDir($mockup);
            $expected = $this->expectedTemplates($mockup);

            foreach ($this->files($directory) as $file) {
                if (in_array(basename($file), $expected, true)) {
                    continue;
                }

                $strays[] = ['file' => $file, 'directory' => $directory, 'mockup' => $mockup->name];
            }
        }

        return $strays;
    }

    /**
     * Bytes of a file the compiler compares: a body is always written with "\n", so the
     * comparison does not depend on the line endings of the checked out tree (section 29.4).
     */
    private function contents(string $file): string
    {
        $contents = file_get_contents($file);

        if ($contents === false) {
            throw new ForkGenException(sprintf('Cannot read template "%s".', $file));
        }

        return $contents;
    }

    /**
     * @throws ForkGenException when the directory or the file cannot be created
     */
    private function write(string $file, string $body): void
    {
        $directory = dirname($file);

        if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
            throw new ForkGenException(sprintf('Cannot create directory "%s".', $directory));
        }

        if (@file_put_contents($file, $body) === false) {
            throw new ForkGenException(sprintf('Cannot write template "%s".', $file));
        }

        $this->logger?->debug(sprintf('write %s', $file));
    }
}
