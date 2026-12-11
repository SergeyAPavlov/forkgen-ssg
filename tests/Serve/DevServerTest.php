<?php

declare(strict_types=1);

namespace ForkGen\Tests\Serve;

use ForkGen\Config\SiteConfig;
use ForkGen\Generate\BuildReport;
use ForkGen\Serve\DevServer;
use ForkGen\Serve\TreeWatcher;
use ForkGen\Tests\Support\FixtureDirectory;
use PHPUnit\Framework\TestCase;

/**
 * Development loop of docs/spec.md, section 23.3: the incremental build is on even when
 * the config says otherwise, a changed file rebuilds the site, and a failing build keeps
 * the loop alive. The built-in server itself is not started here: the process and the port
 * are the environment, not the logic.
 */
final class DevServerTest extends TestCase
{
    use FixtureDirectory;

    /** @var resource */
    private $stdout;

    /** @var resource */
    private $stderr;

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

        $output = $this->stdoutContents();

        self::assertStringContainsString('changed: ', $output);
        self::assertStringContainsString('title.md', $output);
        self::assertStringContainsString('reused: 10)', $output);
        self::assertStringContainsString(
            '<h1>Hello again</h1>',
            (string) file_get_contents($this->path('site/build/blog/hello/index.html'))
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
            'requires a non-empty list "routes"',
            $this->errors()
        );

        $this->write('site/routes.yaml', $routes . "\n# fixed\n");

        self::assertTrue($server->tick());
        self::assertStringContainsString('Built 18 of 18 page(s)', $this->stdoutContents());
        self::assertStringContainsString('reused: 0)', $this->stdoutContents());
    }

    private function server(): DevServer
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

        $this->stdout = fopen('php://memory', 'w+');
        $this->stderr = fopen('php://memory', 'w+');

        self::assertIsResource($this->stdout);
        self::assertIsResource($this->stderr);

        return new DevServer(
            SiteConfig::fromFile($this->path('site/config.php')),
            new TreeWatcher($this->watchedPaths()),
            stdout: $this->stdout,
            stderr: $this->stderr,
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
            $this->path('site/config.php'),
        ];
    }

    private function stdoutContents(): string
    {
        rewind($this->stdout);

        return (string) stream_get_contents($this->stdout);
    }

    private function errors(): string
    {
        rewind($this->stderr);

        return (string) stream_get_contents($this->stderr);
    }
}
