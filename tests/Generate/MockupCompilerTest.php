<?php

declare(strict_types=1);

namespace ForkGen\Tests\Generate;

use ForkGen\Config\SiteConfig;
use ForkGen\Exceptions\ForkGenException;
use ForkGen\Generate\MockupCompiler;
use ForkGen\Log\LogLevel;
use ForkGen\Log\Logger;
use ForkGen\Tests\Support\TempDirectory;
use PHPUnit\Framework\TestCase;

/**
 * Compiler of docs/spec.md, sections 29.5–29.7: the one-to-one mapping of regions to
 * templates, the ownership of "<templates_dir>/<mockup>/", the three modes of the command
 * and the difference report of "--check".
 */
final class MockupCompilerTest extends TestCase
{
    use TempDirectory;

    protected function tearDown(): void
    {
        $this->cleanupTemporaryDirectory();
    }

    public function testCompilesRegionsIntoOneToOneTemplates(): void
    {
        $this->mockupsDir();
        $this->directory('site/templates');
        $this->write('site/mockups/home.html', implode("\n", [
            '<!doctype html>',
            '<!-- #region hero -->',
            '<section class="hero">',
            '  <h1>{{ title|text }}</h1>',
            '</section>',
            '<!-- #endregion hero -->',
            '<!-- #region posts -->',
            '<ul>{{ include "partials/post-item" }}</ul>',
            '<!-- #endregion posts -->',
        ]));

        $report = $this->compiler()->compile($this->path('site/mockups'));

        self::assertSame(1, $report->mockupCount);
        self::assertSame(2, $report->regionCount);
        self::assertSame(['hero', 'posts'], $this->names($report->created));
        self::assertSame([], $report->updated);
        self::assertSame([], $report->unchanged);
        self::assertSame([], $report->notices);
        self::assertFalse($report->hasDifferences());
        self::assertSame(
            'Compiled 2 region(s) from 1 mockup(s) into "' . $this->path('site/templates')
                . '" (created: 2, updated: 0, unchanged: 0).',
            $report->summary(LogLevel::Short),
        );

        $messages = $report->messages();

        self::assertSame([LogLevel::Short, LogLevel::Report], array_column($messages, 'level'));
        self::assertSame(
            'created:' . PHP_EOL
                . '  ' . $this->path('site/templates/home/hero.html') . PHP_EOL
                . '  ' . $this->path('site/templates/home/posts.html'),
            $messages[1]['message'],
        );

        // the markers go away with their lines, the indentation of the body stays
        self::assertSame(
            "<section class=\"hero\">\n  <h1>{{ title|text }}</h1>\n</section>\n",
            $this->read('site/templates/home/hero.html'),
        );
        self::assertSame(
            "<ul>{{ include \"partials/post-item\" }}</ul>\n",
            $this->read('site/templates/home/posts.html'),
        );
    }

    public function testSecondCompileIsUnchanged(): void
    {
        $this->mockupsDir();
        $this->directory('site/templates');
        $this->write('site/mockups/home.html', "<!-- #region hero -->\n<h1>A</h1>\n<!-- #endregion hero -->\n");

        $this->compiler()->compile($this->path('site/mockups'));
        $report = $this->compiler()->compile($this->path('site/mockups'));

        self::assertSame([], $report->created);
        self::assertSame([], $report->updated);
        self::assertSame([$this->path('site/templates/home/hero.html')], $report->unchanged);
        self::assertStringContainsString('(created: 0, updated: 0, unchanged: 1)', $report->summary());

        // The "unchanged:" block of section 31.2 is "info": the default threshold shows only
        // the summary line, "info" adds the block.
        self::assertSame(
            'Compiled 1 region(s) from 1 mockup(s) into "' . $this->path('site/templates')
                . '" (created: 0, updated: 0, unchanged: 1).' . PHP_EOL
                . 'unchanged:' . PHP_EOL . '  ' . $this->path('site/templates/home/hero.html'),
            $report->summary(LogLevel::Info),
        );
    }

    public function testChangedRegionIsUpdated(): void
    {
        $this->mockupsDir();
        $this->directory('site/templates');
        $this->write('site/mockups/home.html', "<!-- #region hero -->\n<h1>A</h1>\n<!-- #endregion hero -->\n");
        $this->compiler()->compile($this->path('site/mockups'));

        $this->write('site/mockups/home.html', "<!-- #region hero -->\n<h1>B</h1>\n<!-- #endregion hero -->\n");

        $report = $this->compiler()->compile($this->path('site/mockups'));

        self::assertSame([$this->path('site/templates/home/hero.html')], $report->updated);
        self::assertSame("<h1>B</h1>\n", $this->read('site/templates/home/hero.html'));
    }

    public function testStrayFileRefusesToCompile(): void
    {
        $this->mockupsDir();
        $this->write('site/templates/home/hand-made.html', 'partial');
        $this->write('site/mockups/home.html', "<!-- #region hero -->\n<h1>A</h1>\n<!-- #endregion hero -->\n");

        try {
            $this->compiler()->compile($this->path('site/mockups'));

            self::fail('A file no region produces must stop the compiler.');
        } catch (ForkGenException $error) {
            self::assertSame(
                sprintf(
                    'Stray file "%s" in "%s": no region of "home" produces it (pass --force to write anyway).',
                    $this->path('site/templates/home/hand-made.html'),
                    $this->path('site/templates/home'),
                ),
                $error->getMessage(),
            );
        }

        self::assertFileDoesNotExist($this->path('site/templates/home/hero.html'));
        self::assertSame('partial', $this->read('site/templates/home/hand-made.html'));
    }

    public function testForceWritesNextToStrayFileButDoesNotDeleteIt(): void
    {
        $this->mockupsDir();
        $this->write('site/templates/home/hand-made.html', 'partial');
        $this->write('site/mockups/home.html', "<!-- #region hero -->\n<h1>A</h1>\n<!-- #endregion hero -->\n");

        $report = $this->compiler()->compile($this->path('site/mockups'), force: true);

        self::assertCount(1, $report->created);
        self::assertSame("<h1>A</h1>\n", $this->read('site/templates/home/hero.html'));
        self::assertSame('partial', $this->read('site/templates/home/hand-made.html'));
    }

    public function testMarkupErrorsStopTheCompilerAndWriteNothing(): void
    {
        $this->mockupsDir();
        $this->write('site/mockups/home.html', "<!-- #region hero -->\n<h1>A</h1>\n");

        try {
            $this->compiler()->compile($this->path('site/mockups'));

            self::fail('A broken mockup must stop the compiler.');
        } catch (ForkGenException $error) {
            self::assertSame(
                sprintf('Unclosed region "hero" in "%s" (line 1).', $this->path('site/mockups/home.html')),
                $error->getMessage(),
            );
        }

        self::assertDirectoryDoesNotExist($this->path('site/templates'));
    }

    public function testMissingMockupsDirectoryIsReported(): void
    {
        $this->directory('site/templates');

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage(sprintf('Mockups directory "%s" does not exist.', $this->path('site/mockups')));

        $this->compiler()->compile($this->path('site/mockups'));
    }

    public function testNoMockupsIsAWarning(): void
    {
        $this->mockupsDir();
        $this->directory('site/templates');

        $report = $this->compiler()->compile($this->path('site/mockups'));

        self::assertSame(0, $report->mockupCount);
        self::assertSame(0, $report->regionCount);
        self::assertSame(['no mockups in "' . $this->path('site/mockups') . '"'], $report->notices);
        self::assertStringContainsString('notices:' . PHP_EOL . '  no mockups in', $report->summary());
    }

    /**
     * Drafts ("_wip.html"), other files and subdirectories are not mockups (section 29.3):
     * the directory is read one level deep and only "*.html" names count.
     */
    public function testIgnoresDraftsOtherFilesAndSubdirectories(): void
    {
        $this->mockupsDir();
        $this->write('site/mockups/_wip.html', "<!-- #region hero -->\nbroken\n");
        $this->write('site/mockups/README.md', 'notes');
        $this->write('site/mockups/drafts/old.html', "<!-- #region hero -->\nbroken\n");
        $this->write('site/mockups/home.html', "<!-- #region hero -->\n<h1>A</h1>\n<!-- #endregion hero -->\n");

        $report = $this->compiler()->compile($this->path('site/mockups'));

        self::assertSame(1, $report->mockupCount);
        self::assertSame(['hero'], $this->names($report->created));
        self::assertSame("<h1>A</h1>\n", $this->read('site/templates/home/hero.html'));
    }

    public function testOrderFollowsTheMockupFileNameAndTheRegionOrder(): void
    {
        $this->mockupsDir();
        $this->write('site/mockups/blog.html', "<!-- #region item -->\n<i>B</i>\n<!-- #endregion item -->\n");
        $this->write('site/mockups/home.html', implode("\n", [
            '<!-- #region posts -->',
            '<p>P</p>',
            '<!-- #endregion posts -->',
            '<!-- #region hero -->',
            '<p>H</p>',
            '<!-- #endregion hero -->',
        ]));

        $report = $this->compiler()->compile($this->path('site/mockups'));

        self::assertSame(
            [
                $this->path('site/templates/blog/item.html'),
                $this->path('site/templates/home/posts.html'),
                $this->path('site/templates/home/hero.html'),
            ],
            $report->created,
        );
    }

    public function testEmptyRegionIsAWarningAndWritesAnEmptyTemplate(): void
    {
        $this->mockupsDir();
        $this->write('site/mockups/home.html', "<!-- #region hero -->\n<!-- #endregion hero -->\n");

        $report = $this->compiler()->compile($this->path('site/mockups'));

        self::assertSame(['region "hero" of "home" is empty'], $report->notices);
        self::assertSame('', $this->read('site/templates/home/hero.html'));
    }

    public function testDryRunWritesNothing(): void
    {
        $this->mockupsDir();
        $this->write('site/mockups/home.html', "<!-- #region hero -->\n<h1>A</h1>\n<!-- #endregion hero -->\n");

        $report = $this->compiler()->compile($this->path('site/mockups'), dryRun: true);

        self::assertTrue($report->dryRun);
        self::assertCount(1, $report->created);
        self::assertStringContainsString(
            'Would compile 1 region(s) from 1 mockup(s) into "' . $this->path('site/templates')
                . '" (created: 1, updated: 0, unchanged: 0).',
            $report->summary(),
        );
        self::assertDirectoryDoesNotExist($this->path('site/templates'));
    }

    /**
     * "--check" of section 29.7: a compiled tree has no differences, so the mode is a
     * pre-commit and CI gate.
     */
    public function testCheckPassesOnACompiledTree(): void
    {
        $this->mockupsDir();
        $this->write('site/mockups/home.html', "<!-- #region hero -->\n<h1>A</h1>\n<!-- #endregion hero -->\n");
        $this->compiler()->compile($this->path('site/mockups'));

        $report = $this->compiler()->check($this->path('site/mockups'));

        self::assertTrue($report->check);
        self::assertFalse($report->hasDifferences());
        self::assertSame(
            'Checked 1 region(s) from 1 mockup(s) in "' . $this->path('site/templates') . '": no differences.',
            $report->summary(),
        );
    }

    public function testCheckReportsMissingAndDifferingTemplates(): void
    {
        $this->mockupsDir();
        $this->write('site/mockups/home.html', implode("\n", [
            '<!-- #region hero -->',
            '<h1>A</h1>',
            '<!-- #endregion hero -->',
            '<!-- #region posts -->',
            '<p>P</p>',
            '<!-- #endregion posts -->',
        ]));
        $this->compiler()->compile($this->path('site/mockups'));

        $this->write('site/templates/home/posts.html', "hand-edited\n");
        unlink($this->path('site/templates/home/hero.html'));

        $report = $this->compiler()->check($this->path('site/mockups'));

        self::assertTrue($report->hasDifferences());
        self::assertSame(
            [[
                'file' => $this->path('site/templates/home/hero.html'),
                'region' => 'hero',
                'mockup' => $this->path('site/mockups/home.html'),
            ]],
            $report->missing,
        );
        self::assertSame(
            [[
                'file' => $this->path('site/templates/home/posts.html'),
                'region' => 'posts',
                'mockup' => $this->path('site/mockups/home.html'),
            ]],
            $report->differs,
        );

        $summary = $report->summary();

        self::assertStringContainsString(
            'Checked 2 region(s) from 1 mockup(s) in "' . $this->path('site/templates') . '": 2 difference(s).',
            $summary,
        );
        self::assertStringContainsString(
            sprintf(
                'missing "%s" (region "hero" of "%s")',
                $this->path('site/templates/home/hero.html'),
                $this->path('site/mockups/home.html'),
            ),
            $summary,
        );
        self::assertStringContainsString(
            sprintf(
                'differs "%s" (region "posts" of "%s")',
                $this->path('site/templates/home/posts.html'),
                $this->path('site/mockups/home.html'),
            ),
            $summary,
        );

        // Every difference is its own "error" record: the summary line is "short", so an
        // "error" threshold already drops it and keeps the differences.
        self::assertSame(
            implode(PHP_EOL, [
                sprintf(
                    'missing "%s" (region "hero" of "%s")',
                    $this->path('site/templates/home/hero.html'),
                    $this->path('site/mockups/home.html'),
                ),
                sprintf(
                    'differs "%s" (region "posts" of "%s")',
                    $this->path('site/templates/home/posts.html'),
                    $this->path('site/mockups/home.html'),
                ),
            ]),
            $report->summary(LogLevel::Error),
        );
    }

    public function testCheckReportsUnexpectedTemplate(): void
    {
        $this->mockupsDir();
        $this->write('site/mockups/home.html', "<!-- #region hero -->\n<h1>A</h1>\n<!-- #endregion hero -->\n");
        $this->compiler()->compile($this->path('site/mockups'));
        $this->write('site/templates/home/old.html', 'old');

        $report = $this->compiler()->check($this->path('site/mockups'));

        self::assertSame(
            [['file' => $this->path('site/templates/home/old.html'), 'mockup' => $this->path('site/mockups/home.html')]],
            $report->unexpected,
        );
        self::assertTrue($report->hasDifferences());
        self::assertStringContainsString(
            sprintf(
                'unexpected "%s" (no region of "%s" produces it)',
                $this->path('site/templates/home/old.html'),
                $this->path('site/mockups/home.html'),
            ),
            $report->summary(),
        );

        $forced = $this->compiler()->check($this->path('site/mockups'), force: true);

        self::assertSame([], $forced->unexpected);
        self::assertFalse($forced->hasDifferences());
    }

    /**
     * The placeholder syntax is checked with the rules of the renderer (sections 7.2 and
     * 29.7): names depend on the content, so only a broken placeholder fails the check.
     */
    public function testCheckRejectsABrokenPlaceholder(): void
    {
        $this->mockupsDir();
        $this->write('site/mockups/home.html', "<!-- #region hero -->\n<p>{{ a|raw }}</p>\n<!-- #endregion hero -->\n");
        $this->compiler()->compile($this->path('site/mockups'));

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage(sprintf(
            'Invalid placeholder "{{ a|raw }}" in "%s".',
            $this->path('site/templates/home/hero.html'),
        ));

        $this->compiler()->check($this->path('site/mockups'));
    }

    /**
     * The "|links" filter takes no arguments either, so a mockup with "links(tags)" is a broken
     * placeholder, not a filter with a collection to pick (docs/spec.md, section 30.2).
     */
    public function testCheckRejectsALinksFilterWithAnArgument(): void
    {
        $this->mockupsDir();
        $this->write('site/mockups/home.html', "<!-- #region hero -->\n<p>{{ tags|links(tags) }}</p>\n<!-- #endregion hero -->\n");
        $this->compiler()->compile($this->path('site/mockups'));

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage(sprintf(
            'Invalid placeholder "{{ tags|links(tags) }}" in "%s".',
            $this->path('site/templates/home/hero.html'),
        ));

        $this->compiler()->check($this->path('site/mockups'));
    }

    public function testCheckRejectsAnUnclosedPlaceholder(): void
    {
        $this->mockupsDir();
        $this->write('site/mockups/home.html', "<!-- #region hero -->\n<p>{{ title</p>\n<!-- #endregion hero -->\n");
        $this->compiler()->compile($this->path('site/mockups'));

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage(sprintf(
            'Unclosed placeholder in "%s".',
            $this->path('site/templates/home/hero.html'),
        ));

        $this->compiler()->check($this->path('site/mockups'));
    }

    public function testCheckAcceptsPlaceholdersItCannotResolve(): void
    {
        $this->mockupsDir();
        $this->write('site/mockups/home.html', implode("\n", [
            '<!-- #region hero -->',
            '<p>{{ title|text }}</p>',
            '<p>{{ tags|links }}</p>',
            '{{ include "partials/nav" }}',
            '<!-- #endregion hero -->',
        ]));
        $this->compiler()->compile($this->path('site/mockups'));

        $report = $this->compiler()->check($this->path('site/mockups'));

        self::assertFalse($report->hasDifferences());
    }

    /**
     * Debug records of section 31.2: a parsed mockup names its regions, a written template
     * names its file; the records of the compiler never pass a threshold above "debug".
     */
    public function testTheLoggerReceivesTheDebugRecordsOfTheCompile(): void
    {
        $this->mockupsDir();
        $this->directory('site/templates');
        $this->write('site/mockups/home.html', "<!-- #region hero -->\n<h1>A</h1>\n<!-- #endregion hero -->\n");

        $debug = $this->stream();
        $report = $this->compiler(new Logger($debug, LogLevel::Debug))->compile($this->path('site/mockups'));

        self::assertSame(['hero'], $this->names($report->created));
        self::assertStringContainsString(
            'mockup ' . $this->path('site/mockups/home.html') . ': 1 region(s)',
            $this->contents($debug),
        );
        self::assertStringContainsString(
            'write ' . $this->path('site/templates/home/hero.html'),
            $this->contents($debug),
        );

        $default = $this->stream();
        $this->write('site/mockups/home.html', "<!-- #region hero -->\n<h1>B</h1>\n<!-- #endregion hero -->\n");
        $this->compiler(new Logger($default, LogLevel::Report))->compile($this->path('site/mockups'));

        self::assertSame('', $this->contents($default));
    }

    /**
     * "--force" writes next to a stray file and never deletes it (section 29.5); the kept
     * file is a "warning" record of section 31.2, so the author sees what stays in
     * "templates_dir" without reading the directory.
     */
    public function testForceKeepsAStrayFileAndReportsAWarning(): void
    {
        $this->mockupsDir();
        $this->directory('site/templates/home');
        $this->write('site/mockups/home.html', "<!-- #region hero -->\n<h1>A</h1>\n<!-- #endregion hero -->\n");
        $this->write('site/templates/home/old.html', 'old');

        $stream = $this->stream();
        $report = $this->compiler(new Logger($stream, LogLevel::Report))
            ->compile($this->path('site/mockups'), force: true);

        self::assertSame(['hero'], $this->names($report->created));
        self::assertStringContainsString(
            sprintf(
                'forkgen: Stray file "%s" in "%s" is kept by --force: no region of "home" produces it.',
                $this->path('site/templates/home/old.html'),
                $this->path('site/templates/home'),
            ),
            $this->contents($stream),
        );
        self::assertSame('old', $this->read('site/templates/home/old.html'));
    }

    private function compiler(?Logger $logger = null): MockupCompiler
    {
        return new MockupCompiler($this->config(), $logger);
    }

    private function config(): SiteConfig
    {
        return new SiteConfig(
            contentDir: $this->path('site/content'),
            templatesDir: $this->path('site/templates'),
            outputDir: $this->path('site/build'),
            routesFile: $this->path('site/routes.yaml'),
            mockupsDir: $this->path('site/mockups'),
        );
    }

    /**
     * @return resource
     */
    private function stream()
    {
        $stream = fopen('php://memory', 'w+');
        self::assertIsResource($stream);

        return $stream;
    }

    /**
     * @param resource $stream
     */
    private function contents($stream): string
    {
        rewind($stream);

        return (string) stream_get_contents($stream);
    }

    /**
     * @param list<string> $files
     *
     * @return list<string>
     */
    private function names(array $files): array
    {
        return array_map(
            static fn(string $file): string => pathinfo($file, PATHINFO_FILENAME),
            $files,
        );
    }

    private function mockupsDir(): string
    {
        return $this->directory('site/mockups');
    }

    private function directory(string $relative): string
    {
        $directory = $this->path($relative);

        if (!is_dir($directory)) {
            mkdir($directory, 0777, true);
        }

        return $directory;
    }

    private function read(string $relative): string
    {
        $file = $this->path($relative);

        self::assertFileExists($file);

        return (string) file_get_contents($file);
    }

    private function path(string $relative): string
    {
        return $this->temporaryDirectory() . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
    }
}
