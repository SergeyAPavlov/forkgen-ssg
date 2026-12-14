<?php

declare(strict_types=1);

namespace ForkGen\Tests\Docs;

use ForkGen\Tests\Support\TempDirectory;
use PHPUnit\Framework\TestCase;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Links of the published documentation: every relative link and image in a tracked Markdown
 * file must resolve to a path with the exact same name case (GitHub is case sensitive, Windows
 * is not) and every anchor must match a heading of the target file the way GitHub slugs it.
 */
final class MarkdownLinksTest extends TestCase
{
    use TempDirectory;

    /**
     * Directories that never hold repository documentation; they are skipped only when the list
     * of files cannot be taken from git (a checkout without ".git", e.g. a release archive).
     */
    private const SKIPPED_DIRECTORIES = [
        '.git',
        '.idea',
        '.phpstan.cache',
        '.phpunit.cache',
        '.vscode',
        'build',
        'node_modules',
        'vendor',
    ];

    protected function tearDown(): void
    {
        $this->cleanupTemporaryDirectory();
    }

    public function testDocumentationOfTheRepositoryIsScanned(): void
    {
        $files = $this->markdownFiles($this->repositoryRoot());

        foreach ([
            'README.md',
            'README.ru.md',
            'CONTRIBUTING.md',
            'docs/spec.md',
            'docs/user-guide.md',
            'docs/developer-guide.ru.md',
        ] as $expected) {
            self::assertContains($expected, $files);
        }
    }

    public function testRelativeLinksPointAtExistingFilesWithExactCase(): void
    {
        $root = $this->repositoryRoot();

        self::assertSame([], $this->pathProblems($root, $this->markdownFiles($root)));
    }

    public function testAnchorsPointAtExistingHeadings(): void
    {
        $root = $this->repositoryRoot();

        self::assertSame([], $this->anchorProblems($root, $this->markdownFiles($root)));
    }

    public function testCaseMismatchIsReported(): void
    {
        $this->write('docs/guide.md', "# Guide\n");
        $this->write('README.md', "See [the guide](docs/Guide.md).\n");

        self::assertSame(
            ['README.md:1: "docs/Guide.md" differs only in case from "docs/guide.md"'],
            $this->pathProblems($this->temporaryDirectory(), ['README.md', 'docs/guide.md']),
        );
    }

    public function testMissingFileIsReported(): void
    {
        $this->write('README.md', "See [the guide](docs/guide.md).\n");

        self::assertSame(
            ['README.md:1: "docs/guide.md" does not exist'],
            $this->pathProblems($this->temporaryDirectory(), ['README.md']),
        );
    }

    public function testTargetsOutsideTheRepositoryAreReported(): void
    {
        $this->write('docs/guide.md', "[absolute](/README.md)\n\n[outside](../../outside.md)\n");

        self::assertSame(
            [
                'docs/guide.md:1: "/README.md" must be relative to the file',
                'docs/guide.md:3: "../../outside.md" points outside the repository',
            ],
            $this->pathProblems($this->temporaryDirectory(), ['docs/guide.md']),
        );
    }

    public function testLinksInCodeBlocksAndCodeSpansAreSkipped(): void
    {
        $markdown = <<<'MD'
            Example: `[guide](missing.md)` and `![cover](missing.jpg)`.

            ```markdown
            [guide](also-missing.md)
            ```
            MD;
        $this->write('docs/guide.md', $markdown . "\n");

        self::assertSame([], $this->pathProblems($this->temporaryDirectory(), ['docs/guide.md']));
    }

    public function testExternalLinksAreIgnored(): void
    {
        $this->write('README.md', "[site](https://example.test/x.md) [mail](mailto:dev@example.test)\n");

        self::assertSame([], $this->pathProblems($this->temporaryDirectory(), ['README.md']));
    }

    public function testImageInsideALinkIsCheckedToo(): void
    {
        $this->write('README.md', "[![badge](badge.svg)](LICENSE)\n");

        self::assertSame(
            [
                'README.md:1: "badge.svg" does not exist',
                'README.md:1: "LICENSE" does not exist',
            ],
            $this->pathProblems($this->temporaryDirectory(), ['README.md']),
        );
    }

    public function testAnchorMatchesGitHubSlugOfTheHeading(): void
    {
        $markdown = <<<'MD'
            # Руководство

            ## `url_style` и `base_path`

            ## SEO-файлы

            See [modes](#url_style-и-base_path) and [SEO files](#seo-файлы).
            MD;
        $this->write('docs/guide.md', $markdown . "\n");

        self::assertSame([], $this->anchorProblems($this->temporaryDirectory(), ['docs/guide.md']));
    }

    public function testRepeatedHeadingGetsASuffix(): void
    {
        $markdown = <<<'MD'
            ## Example

            ## Example

            See [the second one](#example-1).
            MD;
        $this->write('docs/guide.md', $markdown . "\n");

        self::assertSame([], $this->anchorProblems($this->temporaryDirectory(), ['docs/guide.md']));
    }

    public function testMissingAnchorIsReported(): void
    {
        $this->write('docs/guide.md', "# Guide\n\nSee [there](#there).\n");

        self::assertSame(
            ['docs/guide.md:3: anchor "#there" is not found in "docs/guide.md"'],
            $this->anchorProblems($this->temporaryDirectory(), ['docs/guide.md']),
        );
    }

    public function testAnchorOfAnotherFileIsCheckedInThatFile(): void
    {
        $this->write('spec.md', "# Spec\n\n## Present\n");
        $this->write('docs/guide.md', "See [the spec](../spec.md#missing).\n");

        self::assertSame(
            ['docs/guide.md:1: anchor "#missing" is not found in "spec.md"'],
            $this->anchorProblems($this->temporaryDirectory(), ['docs/guide.md', 'spec.md']),
        );
    }

    private function repositoryRoot(): string
    {
        return dirname(__DIR__, 2);
    }

    /**
     * Markdown files of the repository: the tracked ones when git is available (local notes in
     * .gitignore are left out), otherwise a walk over the working tree.
     *
     * @return list<string>
     */
    private function markdownFiles(string $root): array
    {
        $files = file_exists($root . DIRECTORY_SEPARATOR . '.git') ? $this->trackedFiles($root) : [];

        if ($files === []) {
            $files = $this->walkedFiles($root);
        }

        sort($files);

        return $files;
    }

    /**
     * Markdown files known to git; an empty list when git is missing or fails.
     *
     * @return list<string>
     */
    private function trackedFiles(string $root): array
    {
        $process = proc_open(
            ['git', '-C', $root, 'ls-files', '-z', '--', '*.md'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );

        if (!is_resource($process)) {
            return [];
        }

        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        if (proc_close($process) !== 0) {
            return [];
        }

        return array_values(array_filter(
            explode("\0", $output),
            static fn(string $file): bool => $file !== '',
        ));
    }

    /**
     * @return list<string>
     */
    private function walkedFiles(string $root): array
    {
        $directory = new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS);
        $filter = new RecursiveCallbackFilterIterator(
            $directory,
            static function (SplFileInfo $entry): bool {
                if ($entry->isDir()) {
                    return !in_array($entry->getFilename(), self::SKIPPED_DIRECTORIES, true);
                }

                return $entry->getExtension() === 'md';
            },
        );

        $files = [];

        /** @var SplFileInfo $entry */
        foreach (new RecursiveIteratorIterator($filter) as $entry) {
            $files[] = str_replace(
                DIRECTORY_SEPARATOR,
                '/',
                substr($entry->getPathname(), strlen($root) + 1),
            );
        }

        return $files;
    }

    /**
     * Problems of the relative links (not anchors) of the given files.
     *
     * @param list<string> $files
     *
     * @return list<string>
     */
    private function pathProblems(string $root, array $files): array
    {
        $problems = [];

        foreach ($files as $file) {
            foreach ($this->relativeLinks($this->read($root, $file)) as [$line, $target]) {
                [$path] = $this->splitTarget($target);

                if ($path === '') {
                    continue;
                }

                if (str_starts_with($path, '/')) {
                    $problems[] = sprintf('%s:%d: "%s" must be relative to the file', $file, $line, $path);

                    continue;
                }

                $relative = $this->resolveRelative($file, rawurldecode($path));

                if ($relative === null) {
                    $problems[] = sprintf('%s:%d: "%s" points outside the repository', $file, $line, $path);

                    continue;
                }

                if ($this->resolvePath($root, $relative, true) !== null) {
                    continue;
                }

                $folded = $this->resolvePath($root, $relative, false);

                $problems[] = $folded === null
                    ? sprintf('%s:%d: "%s" does not exist', $file, $line, $path)
                    : sprintf('%s:%d: "%s" differs only in case from "%s"', $file, $line, $path, $folded);
            }
        }

        return $problems;
    }

    /**
     * Problems of the anchors of the given files: "#name" or "file.md#name" must match a
     * heading of the Markdown file it points to.
     *
     * @param list<string> $files
     *
     * @return list<string>
     */
    private function anchorProblems(string $root, array $files): array
    {
        $problems = [];
        $anchors = [];

        foreach ($files as $file) {
            foreach ($this->relativeLinks($this->read($root, $file)) as [$line, $target]) {
                [$path, $anchor] = $this->splitTarget($target);

                if ($anchor === '') {
                    continue;
                }

                $targetFile = $file;

                if ($path !== '') {
                    if (str_starts_with($path, '/')) {
                        continue;
                    }

                    $relative = $this->resolveRelative($file, rawurldecode($path));

                    if ($relative === null) {
                        continue;
                    }

                    $resolved = $this->resolvePath($root, $relative, true);

                    if ($resolved === null) {
                        continue;
                    }

                    $targetFile = $resolved;
                }

                if (!str_ends_with($targetFile, '.md')) {
                    continue;
                }

                $anchors[$targetFile] ??= $this->anchors($this->read($root, $targetFile));

                if (!in_array(rawurldecode($anchor), $anchors[$targetFile], true)) {
                    $problems[] = sprintf(
                        '%s:%d: anchor "#%s" is not found in "%s"',
                        $file,
                        $line,
                        $anchor,
                        $targetFile,
                    );
                }
            }
        }

        return $problems;
    }

    private function read(string $root, string $file): string
    {
        $contents = file_get_contents(
            $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $file),
        );

        return $contents === false ? '' : $contents;
    }

    /**
     * Relative targets of the links and images of a Markdown file with their line numbers;
     * links in fenced code blocks and code spans are skipped, external links are ignored.
     * Matching "](" rather than the whole "[text](" also catches the outer target of
     * "[![image](image.svg)](target)".
     *
     * @return list<array{int, string}>
     */
    private function relativeLinks(string $markdown): array
    {
        $links = [];

        foreach ($this->linesOutsideFences($markdown) as [$line, $text]) {
            $clean = (string) preg_replace('/(`+)([^`].*?)\1/', '', $text);

            preg_match_all('/\]\(([^)\n]+)\)/', $clean, $matches);

            foreach ($matches[1] as $raw) {
                $target = $this->linkTarget($raw);

                if ($target === '' || $this->isExternal($target)) {
                    continue;
                }

                $links[] = [$line, $target];
            }
        }

        return $links;
    }

    /**
     * Target of a link: parentheses may carry a title after the target and may wrap it in
     * angle brackets.
     */
    private function linkTarget(string $raw): string
    {
        $raw = trim($raw);

        if (str_starts_with($raw, '<')) {
            $end = strpos($raw, '>');

            return $end === false ? $raw : substr($raw, 1, $end - 1);
        }

        $parts = preg_split('/\s+/', $raw);

        return $parts === false ? '' : $parts[0];
    }

    private function isExternal(string $target): bool
    {
        return preg_match('/^[a-z][a-z0-9+.-]*:/i', $target) === 1 || str_starts_with($target, '//');
    }

    /**
     * Splits a target into the file path and the anchor; a query string is dropped.
     *
     * @return array{string, string}
     */
    private function splitTarget(string $target): array
    {
        [$path, $anchor] = array_pad(explode('#', $target, 2), 2, '');
        $path = explode('?', $path, 2)[0];

        return [$path, $anchor];
    }

    /**
     * Resolves a link path against the directory of the linking file; returns the normalized
     * path relative to the repository root, or null when ".." climbs above the root.
     */
    private function resolveRelative(string $file, string $path): ?string
    {
        $directory = dirname($file);
        $segments = $directory === '.' ? [] : explode('/', $directory);

        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            if ($segment === '..') {
                if ($segments === []) {
                    return null;
                }

                array_pop($segments);

                continue;
            }

            $segments[] = $segment;
        }

        return implode('/', $segments);
    }

    /**
     * Walks a repository-relative path through the directory entries and returns it in the
     * on-disk case, or null when a segment is missing. With $exactCase every segment must match
     * exactly: GitHub is case sensitive, Windows silently accepts a wrong case.
     */
    private function resolvePath(string $root, string $relative, bool $exactCase): ?string
    {
        if ($relative === '') {
            return '';
        }

        $current = $root;
        $walked = [];

        foreach (explode('/', $relative) as $segment) {
            $entries = scandir($current);

            if ($entries === false) {
                return null;
            }

            $found = $this->findEntry($entries, $segment, $exactCase);

            if ($found === null) {
                return null;
            }

            $walked[] = $found;
            $current .= DIRECTORY_SEPARATOR . $found;
        }

        return implode('/', $walked);
    }

    /**
     * @param array<int, string> $entries
     */
    private function findEntry(array $entries, string $segment, bool $exactCase): ?string
    {
        $needle = $exactCase ? $segment : mb_strtolower($segment, 'UTF-8');

        foreach ($entries as $entry) {
            $candidate = $exactCase ? $entry : mb_strtolower($entry, 'UTF-8');

            if ($candidate === $needle) {
                return $entry;
            }
        }

        return null;
    }

    /**
     * Lines that are not a part of a fenced code block, with their 1-based numbers.
     *
     * @return list<array{int, string}>
     */
    private function linesOutsideFences(string $markdown): array
    {
        $lines = [];
        $fence = '';
        $split = preg_split('/\R/', $markdown);

        foreach ($split === false ? [] : $split as $index => $line) {
            if (preg_match('/^\s{0,3}(`{3,}|~{3,})/', $line, $match) === 1) {
                $marker = $match[1][0];

                if ($fence === '') {
                    $fence = $marker;
                } elseif ($marker === $fence) {
                    $fence = '';
                }

                continue;
            }

            if ($fence === '') {
                $lines[] = [$index + 1, $line];
            }
        }

        return $lines;
    }

    /**
     * Anchors of the headings of a Markdown file the way GitHub makes them: markdown links keep
     * their text, punctuation is dropped, the text is lower-cased and spaces become hyphens;
     * a repeated heading gets "-1", "-2" and so on.
     *
     * @return list<string>
     */
    private function anchors(string $markdown): array
    {
        $anchors = [];
        $repeats = [];

        foreach ($this->linesOutsideFences($markdown) as [, $line]) {
            if (preg_match('/^\s{0,3}#{1,6}\s+(.+?)(?:\s+#+)?\s*$/', $line, $match) !== 1) {
                continue;
            }

            $slug = $this->slug($match[1]);
            $repeat = $repeats[$slug] ?? 0;
            $anchors[] = $repeat === 0 ? $slug : $slug . '-' . $repeat;
            $repeats[$slug] = $repeat + 1;
        }

        return $anchors;
    }

    private function slug(string $heading): string
    {
        $text = (string) preg_replace('/!?\[([^\]]*)\]\([^)]*\)/', '$1', $heading);
        $lower = mb_strtolower($text, 'UTF-8');
        $clean = (string) preg_replace('/[^\p{L}\p{M}\p{N}_\- ]+/u', '', $lower);

        return str_replace(' ', '-', trim($clean));
    }
}
