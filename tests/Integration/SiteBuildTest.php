<?php

declare(strict_types=1);

namespace ForkGen\Tests\Integration;

use ForkGen\Config\SiteConfig;
use ForkGen\Console\Application;
use ForkGen\Exceptions\ForkGenException;
use ForkGen\Generate\SiteGenerator;
use ForkGen\Tests\Support\FixtureDirectory;
use PHPUnit\Framework\TestCase;

/**
 * End-to-end builds on the fixture sites ("tests/Fixtures/demo" is the site of
 * docs/spec.md, section 15, "tests/Fixtures/failing" adds the deliberately broken cases):
 * page count, output order, assets, skipped and warning sections, and validation errors
 * that stop the build before anything is written.
 */
final class SiteBuildTest extends TestCase
{
    use FixtureDirectory;

    protected function tearDown(): void
    {
        $this->cleanupTemporaryDirectory();
    }

    public function testDemoSiteBuildsEveryPageIncludingPagination(): void
    {
        $report = (new SiteGenerator($this->demoConfig()))->build();

        self::assertFalse($report->hasFailures());
        self::assertSame(10, $report->pageCount);
        self::assertSame(
            [
                '/',
                '/about/',
                '/blog/',
                '/blog/page/2/',
                '/blog/page/3/',
                '/blog/bye/',
                '/blog/collections/',
                '/blog/fork-keys/',
                '/blog/hello/',
                '/blog/pagination/',
            ],
            $report->written
        );
        // one fork per page plus a child fork per include: page/post include head (which
        // includes nav) and foot — 7 pages × 3; post-list adds pager — 3 blog pages × 4
        self::assertSame(43, $report->forkCount);
        self::assertSame([], $report->skipped);
        self::assertSame([], $report->warnings);

        $home = $this->read('site/build/index.html');

        self::assertStringContainsString('<!doctype html>', $home);
        self::assertStringContainsString('<title>ForkGen demo — ForkGen demo</title>', $home);
        self::assertStringContainsString('<h1>ForkGen demo</h1>', $home);
        self::assertStringContainsString('<nav class="site-nav">', $home);
        self::assertStringContainsString('href="/about/"', $home);
        self::assertStringContainsString('</body>', $home);
        self::assertStringContainsString('</html>', $home);
        self::assertStringContainsString('<div class="note">', $this->read('site/build/blog/hello/index.html'));
        self::assertStringContainsString('cover.jpg', $this->read('site/build/blog/hello/index.html'));

        $first = $this->read('site/build/blog/index.html');

        self::assertLessThan(
            (int) strpos($first, '/blog/collections/'),
            (int) strpos($first, '/blog/hello/')
        );
        self::assertStringNotContainsString('/blog/bye/', $first);
        self::assertStringContainsString('<span class="pages">1 / 3</span>', $first);
        self::assertStringContainsString('href="/blog/page/2/"', $first);

        $second = $this->read('site/build/blog/page/2/index.html');

        self::assertStringContainsString('/blog/pagination/', $second);
        self::assertStringContainsString('href="/blog/"', $second);
        self::assertStringContainsString('href="/blog/page/3/"', $second);

        $third = $this->read('site/build/blog/page/3/index.html');

        self::assertStringContainsString('/blog/bye/', $third);
        self::assertStringContainsString('<span class="pages">3 / 3</span>', $third);

        self::assertFileExists($this->path('site/build/blog/hello/cover.jpg'));
        self::assertSame(
            $this->read('site/static/css/site.css'),
            $this->read('site/build/static/css/site.css')
        );
        self::assertDirectoryDoesNotExist($this->path('site/build/_drafts'));
        self::assertStringNotContainsString('skipped:', $report->summary());
        self::assertStringNotContainsString('warnings:', $report->summary());
    }

    public function testBrokenPageFailsOnlyItselfAndReportHasSections(): void
    {
        $config = $this->demoConfig(failing: true);

        $report = (new SiteGenerator($config))->build();
        $summary = $report->summary();

        self::assertTrue($report->hasFailures());
        self::assertSame(11, $report->pageCount);
        self::assertCount(10, $report->written);
        self::assertSame(['/notes/'], $report->skipped);
        self::assertSame(['route "/promo/**" matched nothing'], $report->warnings);
        self::assertStringContainsString(
            'failed /broken/ block #2 "body" (content/broken/body.md): Undefined field "body"',
            $summary
        );
        self::assertStringContainsString('skipped:' . PHP_EOL . '  /notes/ (no route)', $summary);
        self::assertStringContainsString('warnings:' . PHP_EOL . '  route "/promo/**" matched nothing', $summary);

        self::assertFileDoesNotExist($this->path('site/build/broken/index.html'));
        self::assertFileExists($this->path('site/build/blog/index.html'));
        self::assertFileExists($this->path('site/build/blog/hello/index.html'));
        self::assertDirectoryDoesNotExist($this->path('site/build/notes'));
    }

    public function testValidationErrorStopsTheBuildBeforeOutput(): void
    {
        $config = $this->demoConfig();
        $this->write('site/routes.yaml', <<<'YAML'
            routes:
              - path: /
                blocks:
                  - { name: head, template: site-head, templete: page }
            YAML);

        try {
            (new SiteGenerator($config))->build();

            self::fail('A schema error must stop the build.');
        } catch (ForkGenException $error) {
            self::assertStringContainsString(
                'Unknown key "templete" in block "head" of route "/".',
                $error->getMessage()
            );
        }

        self::assertDirectoryDoesNotExist($this->path('site/build'));
    }

    public function testForkKeyCollisionStopsTheBuild(): void
    {
        $config = $this->demoConfig();
        $this->write('site/routes.yaml', <<<'YAML'
            routes:
              - path: /**
                blocks:
                  - { name: title }
            YAML);
        $this->write('site/content/blog-hello/title.md', "# Collision\n");

        try {
            (new SiteGenerator($config))->build();

            self::fail('Fork key collisions must stop the build.');
        } catch (ForkGenException $error) {
            self::assertStringContainsString('share the fork key "blog-hello"', $error->getMessage());
        }

        self::assertDirectoryDoesNotExist($this->path('site/build'));
    }

    public function testAssetThatOverwritesAPageOutputIsRejected(): void
    {
        $config = $this->demoConfig();
        $this->write('site/routes.yaml', <<<'YAML'
            routes:
              - path: /**
                blocks:
                  - { name: title }
            YAML);
        $this->write('site/content/static/title.md', "# Static\n");
        $this->write('site/static/index.html', 'asset');

        try {
            (new SiteGenerator($config))->build();

            self::fail('An asset must not overwrite a page.');
        } catch (ForkGenException $error) {
            self::assertStringContainsString(
                'Output collision: "static/index.html"',
                $error->getMessage()
            );
        }
    }

    public function testCliBuildsTheDemoSite(): void
    {
        $this->demoConfig();

        $stdout = fopen('php://memory', 'w+');
        $stderr = fopen('php://memory', 'w+');

        self::assertIsResource($stdout);
        self::assertIsResource($stderr);

        $exitCode = (new Application())->run(
            ['forkgen', 'build', '--config=' . $this->path('site/config.php'), '--clean'],
            $stdout,
            $stderr
        );

        rewind($stdout);
        rewind($stderr);

        self::assertSame('', (string) stream_get_contents($stderr));
        self::assertSame(0, $exitCode);
        self::assertStringContainsString('Built 10 of 10 page(s)', (string) stream_get_contents($stdout));
        self::assertFileExists($this->path('site/build/index.html'));
    }

    /**
     * Copies the demo fixture into "site" and optionally layers the broken cases on top.
     */
    private function demoConfig(bool $failing = false): SiteConfig
    {
        $this->copyFixture('demo', $this->path('site'));

        if ($failing) {
            $this->copyFixture('failing', $this->path('site'));
        }

        return SiteConfig::fromFile($this->path('site/config.php'));
    }

    /**
     * Reads a file of the temporary directory: "site/build/index.html" or "site/static/...".
     */
    private function read(string $relative): string
    {
        $file = $this->path($relative);

        self::assertFileExists($file);

        return (string) file_get_contents($file);
    }
}

