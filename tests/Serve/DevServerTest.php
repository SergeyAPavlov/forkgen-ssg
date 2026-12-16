<?php

declare(strict_types=1);

namespace ForkGen\Tests\Serve;

use ForkGen\Config\SiteConfig;
use ForkGen\Console\Application;
use ForkGen\Generate\BuildReport;
use ForkGen\Log\LogLevel;
use ForkGen\Log\Logger;
use ForkGen\Serve\DevServer;
use ForkGen\Serve\TreeWatcher;
use ForkGen\Tests\Support\FixtureDirectory;
use PHPUnit\Framework\TestCase;

/**
 * Development loop of docs/spec.md, sections 23.3 and 31.2: the incremental build is on even
 * when the config says otherwise, a changed file rebuilds the site, a failing build keeps
 * the loop alive, and the threshold of the logger applies to the rebuild report. The
 * built-in server itself is not started here: the process and the port are the environment,
 * not the logic.
 */
final class DevServerTest extends TestCase
{
    use FixtureDirectory;

    /** @var resource */
    private $stream;

    protected function tearDown(): void
    {
        $this->cleanupTemporaryDirectory();
    }

    public function testTheFirstBuildIsIncrementalAndTickRebuildsOnlyTheEdit(): void
    {
        $server = $this->server();

        $first = $server->build();

        self::assertInstanceOf(BuildReport::class, $first);
        self::assertCount(18, $first->written);
        self::assertSame(0, $first->reused);
        // "serve" forces the incremental build, so the cache appears although the config of
        // the fixture does not enable it (section 23.3).
        self::assertFileExists($this->path('site/var/cache.json'));

        $this->write('site/content/blog/hello/title.md', "# Hello again\n");

        self::assertTrue($server->tick());
        self::assertFalse($server->tick());

        $output = $this->streamContents();

        self::assertStringContainsString('changed: ', $output);
        self::assertStringContainsString('title.md', $output);
        self::assertStringContainsString('reused: 10)', $output);
        self::assertStringContainsString(
            '<h1>Hello again</h1>',
            (string) file_get_contents($this->path('site/build/blog/hello/index.html')),
        );
    }

    public function testAFailingBuildIsPrintedAndTheLoopKeepsRunning(): void
    {
        $server = $this->server();

        self::assertNotNull($server->build());

        $routes = (string) file_get_contents($this->path('site/routes.yaml'));
        $this->write('site/routes.yaml', "routes: []\n");

        self::assertNull($server->build());
        self::assertStringContainsString(
            'forkgen: Schema "',
            $this->streamContents(),
        );
        self::assertStringContainsString('requires a non-empty list "routes"', $this->streamContents());

        $this->write('site/routes.yaml', $routes . "\n# fixed\n");

        self::assertTrue($server->tick());
        self::assertStringContainsString('Built 18 of 18 page(s)', $this->streamContents());
        self::assertStringContainsString('reused: 0)', $this->streamContents());
    }

    /**
     * Every record of the server that is not an error carries the "[HH:MM:SS] " mark of
     * section 23.3, and the errors keep the "forkgen: " prefix without a mark.
     */
    public function testTheClockMarksTheRecordsAndTheErrorsKeepTheirPrefix(): void
    {
        $server = $this->server();

        self::assertNotNull($server->build());
        self::assertMatchesRegularExpression('/^\[\d{2}:\d{2}:\d{2}\] Built 18 of 18 page\(s\)/m', $this->streamContents());

        $this->write('site/routes.yaml', "routes: []\n");
        self::assertNull($server->build());

        $output = $this->streamContents();

        self::assertStringContainsString('forkgen: Schema "', $output);
        self::assertDoesNotMatchRegularExpression('/^\[\d{2}:\d{2}:\d{2}\] forkgen: /m', $output);
    }

    /**
     * The threshold of section 31.2 filters the rebuild report like any other report: the
     * default "report" hides the "skipped:" block of a rebuild that reused the whole site,
     * "info" brings the "(unchanged)" lines back.
     */
    public function testTheThresholdAppliesToTheRebuildReport(): void
    {
        $server = $this->server();

        self::assertNotNull($server->build());
        self::assertNotNull($server->build());

        $output = $this->streamContents();

        self::assertStringContainsString('Built 0 of 18 page(s)', $output);
        self::assertStringContainsString('reused: 18)', $output);
        self::assertStringNotContainsString('(unchanged)', $output);
        self::assertStringNotContainsString('skipped:', $output);

        $this->cleanupTemporaryDirectory();

        $server = $this->server(LogLevel::Info);

        self::assertNotNull($server->build());
        self::assertNotNull($server->build());

        self::assertStringContainsString('(unchanged)', $this->streamContents());
    }

    /**
     * Debug records of the run reach the logger of the server too: the cache decision of
     * every page is part of a rebuild.
     */
    public function testTheDebugThresholdShowsTheCacheDecisionsOfARebuild(): void
    {
        $server = $this->server(LogLevel::Debug);

        self::assertNotNull($server->build());
        self::assertNotNull($server->build());

        self::assertStringContainsString('page /blog/hello/: unchanged, reused', $this->streamContents());
    }

    /**
     * "serve" watches the data directory and the hook files (sections 23.2, 36.8, 37.7 and
     * 38.8): the watcher is built from Application::watchedPaths(), so a hook file and a data
     * file are part of the snapshot. An edited hook is required again by the fresh
     * SiteGenerator of the rebuild and its new hash rebuilds every page; an edited data file
     * does the same, and the "asset" hook has no hash but its file brings the rebuild on its
     * own.
     */
    public function testServeWatchesHookFilesAndTheDataDirectoryAndReloadsAHook(): void
    {
        $this->copyFixture('hooks', $this->path('site'));
        $config = SiteConfig::fromFile($this->path('site/config.php'));
        $stream = fopen('php://memory', 'w+');

        self::assertIsResource($stream);

        $this->stream = $stream;

        $watched = Application::watchedPaths($config);

        self::assertContains($this->path('site/data'), $watched);
        self::assertContains($this->path('site/hooks/field-text.php'), $watched);
        self::assertContains($this->path('site/hooks/asset.php'), $watched);
        self::assertContains($this->path('site/hooks/after-build.php'), $watched);

        $server = new DevServer(
            $config,
            new TreeWatcher($watched),
            new Logger($stream, LogLevel::Report, [], true),
        );
        $first = $server->build();

        self::assertInstanceOf(BuildReport::class, $first);
        self::assertCount(2, $first->written);

        $this->write(
            'site/hooks/field-text.php',
            str_replace("'2026'", "'2027!'", (string) file_get_contents($this->path('site/hooks/field-text.php'))),
        );

        self::assertTrue($server->tick());
        self::assertStringContainsString('Built 2 of 2 page(s)', $this->streamContents());
        self::assertStringContainsString(
            '<p>Made in 2027!</p>',
            (string) file_get_contents($this->path('site/build/index.html')),
        );

        $this->write('site/data/nav/label.txt', "Navigation {{year}} today\n");

        self::assertTrue($server->tick());
        self::assertStringContainsString(
            '<p>Navigation 2027! today</p>',
            (string) file_get_contents($this->path('site/build/index.html')),
        );
        self::assertFalse($server->tick());

        $this->write(
            'site/hooks/asset.php',
            str_replace(
                'file_put_contents($asset->to, trim(',
                "file_put_contents(\$asset->to, 'v2 ' . trim(",
                (string) file_get_contents($this->path('site/hooks/asset.php')),
            ),
        );

        self::assertTrue($server->tick());
        self::assertSame(
            'v2 body { margin: 0; }',
            (string) file_get_contents($this->path('site/build/static/css/site.css')),
        );
    }

    private function server(LogLevel $level = LogLevel::Report): DevServer
    {
        $this->copyFixture('demo', $this->path('site'));
        $this->write('site/config.php', <<<'PHP'
            <?php

            return [
                'content_dir' => __DIR__ . '/content',
                'templates_dir' => __DIR__ . '/templates',
                'output_dir' => __DIR__ . '/build',
                'assets_dir' => __DIR__ . '/static',
                'languages' => ['ru'],
            ];
            PHP);

        $stream = fopen('php://memory', 'w+');

        self::assertIsResource($stream);

        $this->stream = $stream;

        return new DevServer(
            SiteConfig::fromFile($this->path('site/config.php')),
            new TreeWatcher($this->watchedPaths()),
            new Logger($this->stream, $level, [], true),
        );
    }

    /**
     * @return list<string>
     */
    private function watchedPaths(): array
    {
        return [
            $this->path('site/content'),
            $this->path('site/templates'),
            $this->path('site/routes.yaml'),
            $this->path('site/static'),
        ];
    }

    private function streamContents(): string
    {
        rewind($this->stream);

        return (string) stream_get_contents($this->stream);
    }
}
