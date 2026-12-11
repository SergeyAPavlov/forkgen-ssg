<?php

declare(strict_types=1);

namespace ForkGen\Tests\Integration;

use ForkGen\Config\SiteConfig;
use ForkGen\Console\Application;
use ForkGen\Exceptions\ForkGenException;
use ForkGen\Generate\BuildReport;
use ForkGen\Generate\SiteGenerator;
use ForkGen\Tests\Support\FixtureDirectory;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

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
        self::assertSame(12, $report->pageCount);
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
                // the two file pages of section 24.1: a feed and the 404 page
                '/feed.xml',
                '/404.html',
            ],
            $report->written
        );
        // one fork per page plus a child fork per include: page/post include head (which
        // includes nav) and foot — 7 pages × 3; post-list adds pager — 3 blog pages × 4;
        // the feed wraps its item template, the 404 page is a page template — 48 in total
        self::assertSame(48, $report->forkCount);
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

    /**
     * SEO output of docs/spec.md, section 24: the canonical link of "page.url" follows the
     * page (pagination pages point at themselves), "404.html" and "feed.xml" are pages with
     * their own file names, and "sitemap.xml" lists the HTML pages only, in model order.
     */
    public function testDemoSiteWritesCanonicalLinksFeedNotFoundPageAndSitemap(): void
    {
        $report = (new SiteGenerator($this->demoConfig()))->build();

        self::assertFalse($report->hasFailures());

        self::assertStringContainsString(
            '<link rel="canonical" href="https://example.test/">',
            $this->read('site/build/index.html')
        );
        self::assertStringContainsString(
            '<link rel="canonical" href="https://example.test/blog/page/2/">',
            $this->read('site/build/blog/page/2/index.html')
        );

        $notFound = $this->read('site/build/404.html');

        self::assertStringContainsString('<h1>Страница не найдена</h1>', $notFound);
        self::assertStringContainsString(
            '<link rel="canonical" href="https://example.test/404.html">',
            $notFound
        );
        // the page is served from "404.html": the directory URL of the content is not a page
        self::assertFileDoesNotExist($this->path('site/build/not-found/index.html'));

        $feed = $this->read('site/build/feed.xml');

        self::assertStringStartsWith('<?xml version="1.0" encoding="UTF-8"?>', $feed);
        self::assertNotFalse(simplexml_load_string($feed), 'The feed must be well-formed XML.');
        self::assertSame(5, substr_count($feed, '<item>'));
        self::assertStringContainsString('<link>https://example.test/blog/hello/</link>', $feed);
        // the newest post comes first: "hello" (2026-01-15) before "bye" (2025-12-20)
        self::assertLessThan(
            (int) strpos($feed, '/blog/bye/'),
            (int) strpos($feed, '/blog/hello/')
        );

        $sitemap = $this->read('site/build/sitemap.xml');

        self::assertStringStartsWith('<?xml version="1.0" encoding="UTF-8"?>', $sitemap);
        self::assertNotFalse(simplexml_load_string($sitemap), 'The sitemap must be well-formed XML.');
        // ten HTML pages: the two file pages of section 24.1 are artifacts, not pages
        self::assertSame(10, substr_count($sitemap, '<loc>'));
        self::assertStringNotContainsString('404.html', $sitemap);
        self::assertStringNotContainsString('feed.xml', $sitemap);
        self::assertLessThan(
            (int) strpos($sitemap, 'https://example.test/about/'),
            (int) strpos($sitemap, 'https://example.test/')
        );
        self::assertStringContainsString('    <loc>https://example.test/blog/hello/</loc>', $sitemap);
    }

    /**
     * "sitemap" needs an absolute "base_url" in the vars (sections 24.2 and 24.3): a
     * relative or missing origin would write links nobody can follow.
     */
    public function testSitemapRequiresBaseUrl(): void
    {
        $config = $this->demoConfig();
        $this->write('site/routes.yaml', <<<'YAML'
            routes:
              - path: /about
                blocks:
                  - { name: title }
            YAML);

        try {
            (new SiteGenerator($config))->build();

            self::fail('A sitemap without base_url must stop the build.');
        } catch (ForkGenException $error) {
            self::assertStringContainsString(
                'Config "sitemap" requires "base_url" in vars.',
                $error->getMessage()
            );
        }

        // the origin is checked with the schema: nothing is written and no cache appears
        self::assertDirectoryDoesNotExist($this->path('site/build'));
        self::assertFileDoesNotExist($this->path('site/var/cache.json'));
    }

    /**
     * A schema with two routes that name the same "page_file" cannot write both pages: the
     * second write would silently replace the first (section 24.1).
     */
    public function testTwoPagesWithTheSamePageFileAreRejected(): void
    {
        $config = $this->demoConfig();
        $this->write('site/routes.yaml', <<<'YAML'
            vars:
              base_url: https://example.test
            routes:
              - path: /about
                page_file: 404.html
                blocks:
                  - { name: title }
              - path: /not-found
                page_file: 404.html
                blocks:
                  - { name: title }
            YAML);

        try {
            (new SiteGenerator($config))->build();

            self::fail('Two pages must not share one output file.');
        } catch (ForkGenException $error) {
            self::assertStringContainsString(
                'Output collision: "404.html" is written by the pages of "/about" and "/not-found".',
                $error->getMessage()
            );
        }

        self::assertFileDoesNotExist($this->path('site/build/404.html'));
    }

    public function testBrokenPageFailsOnlyItselfAndReportHasSections(): void
    {
        $config = $this->demoConfig(failing: true);

        $report = (new SiteGenerator($config))->build();
        $summary = $report->summary();

        self::assertTrue($report->hasFailures());
        self::assertSame(13, $report->pageCount);
        self::assertCount(12, $report->written);
        self::assertSame(['/notes/' => BuildReport::SKIP_NO_ROUTE], $report->skipped);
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

    public function testFencedDivErrorStopsTheBuildBeforeOutput(): void
    {
        $config = $this->demoConfig();
        $this->write('site/content/blog/hello/body.md', "::: note\nBroken\n");

        try {
            (new SiteGenerator($config))->build();

            self::fail('A broken fenced div must stop the build.');
        } catch (ForkGenException $error) {
            self::assertStringContainsString(
                'Unclosed fenced div "note" in "content/blog/hello/body.md" (line 1).',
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
            vars:
              base_url: https://example.test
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

    public function testIncrementalDemoRebuildReusesEveryPage(): void
    {
        $this->demoConfig(incremental: true);

        $first = (new SiteGenerator($this->config()))->build();
        $second = (new SiteGenerator($this->config()))->build();

        self::assertSame(0, $first->reused);
        self::assertCount(12, $first->written);
        self::assertSame(12, $second->reused);
        self::assertSame([], $second->written);
        self::assertSame(0, $second->forkCount);
        self::assertCount(12, $second->skipped);
        self::assertSame([BuildReport::SKIP_UNCHANGED], array_values(array_unique($second->skipped)));
        self::assertStringContainsString('(forks: 0, reused: 12)', $second->summary());
        self::assertFileExists($this->path('site/var/cache.json'));
        self::assertFileExists($this->path('site/build/blog/hello/index.html'));
    }

    /**
     * The div cache of docs/spec.md, section 25.2 shares the cache file with the page keys:
     * one entry per markdown field of the content tree, keyed by the path inside it.
     */
    public function testIncrementalDemoKeepsTheDivCacheInTheSameFile(): void
    {
        $this->demoConfig(incremental: true);
        (new SiteGenerator($this->config()))->build();

        $cache = json_decode($this->read('site/var/cache.json'), true);

        self::assertIsArray($cache);
        self::assertSame(1, $cache['version']);
        self::assertCount(12, $cache['pages']);

        $divs = $cache['divs'];

        self::assertIsArray($divs);
        self::assertCount(24, $divs);
        self::assertSame(['note'], $divs['blog/hello/body.md']['names']);
        self::assertSame(['note'], $divs['blog/pagination/body.md']['names']);
        // a field without divs is an entry too: the next build does not parse it either
        self::assertSame([], $divs['about/title.md']['names']);
        self::assertGreaterThan(0, $divs['about/title.md']['size']);
        self::assertGreaterThan(0, $divs['about/title.md']['mtime']);
    }

    /**
     * --clean deletes the cache, so a cleaning build validates everything and leaves the div
     * section empty; the next build fills it and reuses every page (section 25.2).
     */
    public function testCleanBuildStartsTheDivCacheFromScratch(): void
    {
        $this->demoConfig(incremental: true);

        $clean = (new SiteGenerator($this->config()))->build(clean: true);

        self::assertSame(0, $clean->reused);
        self::assertCount(12, $clean->written);

        $afterClean = json_decode($this->read('site/var/cache.json'), true);

        self::assertIsArray($afterClean);
        self::assertArrayNotHasKey('divs', $afterClean);

        $second = (new SiteGenerator($this->config()))->build();

        self::assertSame(12, $second->reused);

        $afterSecond = json_decode($this->read('site/var/cache.json'), true);

        self::assertIsArray($afterSecond);
        self::assertCount(24, $afterSecond['divs']);
    }

    public function testIncrementalDemoRebuildsOnlyTheEditedPage(): void
    {
        $this->demoConfig(incremental: true);
        (new SiteGenerator($this->config()))->build();

        $this->write('site/content/about/title.md', "# О проекте\n");

        $report = (new SiteGenerator($this->config()))->build();

        self::assertSame(['/about/'], $report->written);
        self::assertSame(11, $report->reused);
        self::assertFileExists($this->path('site/var/cache.json'));
    }

    public function testIncrementalDemoRebuildsTheListingOfAnEditedPost(): void
    {
        $this->demoConfig(incremental: true);
        (new SiteGenerator($this->config()))->build();

        $this->write('site/content/blog/hello/title.md', "# Hello again\n");

        $report = (new SiteGenerator($this->config()))->build();

        // the post itself, the three blog listing pages and the feed show its title
        self::assertSame(
            ['/blog/', '/blog/page/2/', '/blog/page/3/', '/blog/hello/', '/feed.xml'],
            $report->written
        );
        self::assertSame(7, $report->reused);
    }

    public function testIncrementalDemoRebuildsEveryPageAfterAPartialChange(): void
    {
        $this->demoConfig(incremental: true);
        (new SiteGenerator($this->config()))->build();

        $this->write('site/templates/partials/site-nav.html', "<nav class=\"site-nav\">new</nav>\n");

        $report = (new SiteGenerator($this->config()))->build();

        // every page whose templates reach the partial; the feed template does not include it
        self::assertCount(11, $report->written);
        self::assertSame(1, $report->reused);
    }

    public function testIncrementalDemoRebuildsAfterARoutesChange(): void
    {
        $this->demoConfig(incremental: true);
        (new SiteGenerator($this->config()))->build();

        $this->write('site/routes.yaml', $this->read('site/routes.yaml') . "\n# changed\n");

        $report = (new SiteGenerator($this->config()))->build();

        self::assertCount(12, $report->written);
        self::assertSame(0, $report->reused);
    }

    /**
     * Same content, links relative to the page (docs/spec.md, section 22.4): the layout of
     * the output does not change, only the form of the built-in URLs.
     */
    public function testRelativeStyleBuildsTheSameSiteWithLinksFromThePage(): void
    {
        $this->demoConfig(extra: ["'url_style' => 'relative',"]);

        $report = (new SiteGenerator($this->config()))->build();

        self::assertFalse($report->hasFailures());
        self::assertSame(12, $report->pageCount);

        $home = $this->read('site/build/index.html');

        self::assertStringContainsString('href="./"', $home);
        self::assertStringContainsString('href="./about/"', $home);
        self::assertStringContainsString('href="./blog/"', $home);

        $post = $this->read('site/build/blog/hello/index.html');

        self::assertStringContainsString('href="../../"', $post);
        self::assertStringContainsString('href="../../about/"', $post);
        self::assertStringContainsString('href="../../blog/"', $post);
        self::assertStringContainsString('href="../../static/css/site.css"', $post);
        self::assertStringContainsString('src="cover.jpg"', $post);
        // the canonical URL of section 24.2 stays absolute in every style
        self::assertStringContainsString('<link rel="canonical" href="https://example.test/blog/hello/">', $post);

        $first = $this->read('site/build/blog/index.html');

        self::assertStringContainsString('href="../blog/hello/"', $first);
        self::assertStringContainsString('href="../blog/page/2/"', $first);

        $second = $this->read('site/build/blog/page/2/index.html');

        self::assertStringContainsString('href="../../../blog/"', $second);
        self::assertStringContainsString('href="../../../blog/page/3/"', $second);
        self::assertStringContainsString('href="../../../blog/', $second);
    }

    /**
     * The "file" style adds the file name to page links, so the output opens from disk; the
     * directory URLs of content stay directories, so asset links next to a page keep working
     * (docs/spec.md, sections 22.4 and 22.5).
     */
    public function testFileStyleBuildsLinksWithTheFileName(): void
    {
        $this->demoConfig(extra: ["'url_style' => 'file',"]);

        $report = (new SiteGenerator($this->config()))->build();

        self::assertFalse($report->hasFailures());

        $home = $this->read('site/build/index.html');

        self::assertStringContainsString('href="./index.html"', $home);
        self::assertStringContainsString('href="./about/index.html"', $home);
        self::assertStringContainsString('href="./blog/index.html"', $home);

        $post = $this->read('site/build/blog/hello/index.html');

        self::assertStringContainsString('href="../../index.html"', $post);
        self::assertStringContainsString('href="../../about/index.html"', $post);
        self::assertStringContainsString('href="../../static/css/site.css"', $post);

        $first = $this->read('site/build/blog/index.html');

        self::assertStringContainsString('href="../blog/hello/index.html"', $first);
        self::assertStringContainsString('href="../blog/page/2/index.html"', $first);
        // the first page has no previous one: the pager keeps an empty href
        self::assertStringContainsString('class="prev" href=""', $first);
        // the layout of the output is the one of section 10.1
        self::assertFileExists($this->path('site/build/blog/hello/index.html'));
    }

    /**
     * A "file" build is a portable set of files: the stylesheet is copied from the disk,
     * every local link ends with "index.html" and resolves inside the output directory, so
     * the set opens by double-clicking "build/index.html" (docs/spec.md, sections 22.4
     * and 22.5).
     */
    public function testFileStyleBuildsAPortableFileSet(): void
    {
        $this->demoConfig(extra: ["'url_style' => 'file',"]);

        $report = (new SiteGenerator($this->config()))->build();

        self::assertFalse($report->hasFailures());
        self::assertFileExists($this->path('site/build/static/css/site.css'));

        $root = $this->path('site/build');
        $pages = 0;

        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS)
        ) as $file) {
            if (strtolower($file->getExtension()) !== 'html') {
                continue;
            }

            $pages++;
            $from = $file->getPathname();

            preg_match_all('/(?:href|src)="([^"]*)"/', (string) file_get_contents($from), $matches);

            foreach ($matches[1] as $url) {
                if ($url === '' || str_contains($url, '://') || str_starts_with($url, '#')) {
                    continue;
                }

                self::assertFileExists(
                    $this->resolveUrl($from, $url),
                    sprintf('Link "%s" in "%s" does not resolve.', $url, $from)
                );

                if (!str_ends_with($url, '.css') && !str_ends_with($url, '.jpg')) {
                    self::assertStringEndsWith('.html', $url, sprintf('Page link "%s" in "%s".', $url, $from));
                }
            }
        }

        self::assertSame(11, $pages);
    }

    public function testBasePathPrefixesEveryGeneratedLink(): void
    {
        $this->demoConfig(extra: ["'base_path' => '/my-site/',"]);

        $report = (new SiteGenerator($this->config()))->build();

        self::assertFalse($report->hasFailures());

        $home = $this->read('site/build/index.html');

        self::assertStringContainsString('href="/my-site/"', $home);
        self::assertStringContainsString('href="/my-site/about/"', $home);
        self::assertStringContainsString('href="/my-site/blog/"', $home);

        $post = $this->read('site/build/blog/hello/index.html');

        self::assertStringContainsString('href="/my-site/about/"', $post);
        self::assertStringContainsString('href="/my-site/blog/"', $post);
        // the stylesheet goes through site.assets_url, so it carries the prefix too
        self::assertStringContainsString('href="/my-site/static/css/site.css"', $post);

        $first = $this->read('site/build/blog/index.html');

        self::assertStringContainsString('href="/my-site/blog/page/2/"', $first);

        // the report keeps canonical URLs: the prefix is a form of the HTML only
        self::assertContains('/blog/hello/', $report->written);
    }

    /**
     * Switching the link style changes every page, so the incremental build must not reuse
     * the HTML of the previous mode (docs/spec.md, sections 19.3 and 22.5).
     */
    public function testSwitchingTheLinkStyleRebuildsEveryPage(): void
    {
        $this->demoConfig(incremental: true);
        (new SiteGenerator($this->config()))->build();

        $this->writeConfig(true, ["'url_style' => 'relative',"]);

        $report = (new SiteGenerator($this->config()))->build();

        self::assertCount(12, $report->written);
        self::assertSame(0, $report->reused);
        self::assertStringContainsString('href="./about/"', $this->read('site/build/index.html'));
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
        self::assertStringContainsString('Built 12 of 12 page(s)', (string) stream_get_contents($stdout));
        self::assertFileExists($this->path('site/build/index.html'));
    }

    /**
     * Copies the demo fixture into "site" and optionally layers the broken cases on top.
     *
     * @param list<string> $extra additional config lines, e.g. "'url_style' => 'relative',"
     */
    private function demoConfig(bool $failing = false, bool $incremental = false, array $extra = []): SiteConfig
    {
        $this->copyFixture('demo', $this->path('site'));

        if ($failing) {
            $this->copyFixture('failing', $this->path('site'));
        }

        if ($incremental || $extra !== []) {
            $this->writeConfig($incremental, $extra);
        }

        return $this->config();
    }

    /**
     * Site config of the copied demo fixture with the given optional keys (section 22.3).
     *
     * @param list<string> $extra additional config lines
     */
    private function writeConfig(bool $incremental = false, array $extra = []): void
    {
        $lines = [
            "'content_dir' => __DIR__ . '/content',",
            "'templates_dir' => __DIR__ . '/templates',",
            "'output_dir' => __DIR__ . '/build',",
            "'assets_dir' => __DIR__ . '/static',",
        ];

        if ($incremental) {
            $lines[] = "'incremental' => true,";
        }

        foreach ($extra as $line) {
            $lines[] = $line;
        }

        $this->write('site/config.php', "<?php\n\nreturn [\n    " . implode("\n    ", $lines) . "\n];\n");
    }

    private function config(): SiteConfig
    {
        return SiteConfig::fromFile($this->path('site/config.php'));
    }

    /**
     * Resolves a relative URL of a built page against the page file the way a browser
     * opened through "file://" does: "" and "." stay, ".." climbs one directory.
     */
    private function resolveUrl(string $pageFile, string $url): string
    {
        $segments = explode('/', str_replace('\\', '/', dirname($pageFile)));

        foreach (explode('/', $url) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            if ($segment === '..') {
                array_pop($segments);

                continue;
            }

            $segments[] = $segment;
        }

        return implode(DIRECTORY_SEPARATOR, $segments);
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

