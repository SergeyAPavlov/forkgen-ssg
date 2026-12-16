<?php

declare(strict_types=1);

namespace ForkGen\Tests\Integration;

use ForkGen\Config\SiteConfig;
use ForkGen\Console\Application;
use ForkGen\Exceptions\ForkGenException;
use ForkGen\Generate\BuildReport;
use ForkGen\Generate\SiteGenerator;
use ForkGen\Log\LogLevel;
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
        self::assertSame(18, $report->pageCount);
        self::assertSame(
            [
                '/',
                '/about/',
                // the values of the two collections: a month of the archive, a tag
                '/archive/2025/12/',
                '/archive/2026/01/',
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
                '/tags/',
                '/tags/fork-join/',
                '/tags/php/',
                '/tags/tools/',
            ],
            $report->written,
        );
        // one fork per page plus a child fork per include: page/post include head (which
        // includes nav) and foot; post-list adds pager; a value page adds its own head
        // partial; the feed wraps its item template — 72 in total
        self::assertSame(72, $report->forkCount);
        self::assertSame([], $report->skipped);
        self::assertSame([], $report->notices);

        $home = $this->read('site/build/index.html');

        self::assertStringContainsString('<!doctype html>', $home);
        self::assertStringContainsString('<title>ForkGen demo — ForkGen demo</title>', $home);
        self::assertStringContainsString('<h1>ForkGen demo</h1>', $home);
        // the menu of section 32: the root directories with a "menu" field, in name order;
        // "feed" and "not-found" have no "menu.md", so they are not in the list
        self::assertStringContainsString(
            '<nav class="site-nav">' . "\n"
            . '<a href="/">Главная</a>' . "\n"
            . '<a href="/about/">О проекте</a>' . "\n"
            . '<a href="/blog/">Блог</a>' . "\n"
            . '<a href="/tags/">Теги</a>' . "\n"
            . '</nav>' . "\n",
            $home,
        );
        self::assertStringContainsString('href="/about/"', $home);
        self::assertStringContainsString('</body>', $home);
        self::assertStringContainsString('</html>', $home);
        self::assertStringContainsString('<div class="note">', $this->read('site/build/blog/hello/index.html'));
        self::assertStringContainsString('cover.jpg', $this->read('site/build/blog/hello/index.html'));

        $first = $this->read('site/build/blog/index.html');

        self::assertLessThan(
            (int) strpos($first, '/blog/collections/'),
            (int) strpos($first, '/blog/hello/'),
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

        // the self-built index of the values uses the virtual directories as items
        $tags = $this->read('site/build/tags/index.html');

        self::assertStringContainsString('<h1>Теги</h1>', $tags);
        self::assertStringContainsString('href="/tags/fork-join/"', $tags);
        self::assertStringContainsString('href="/tags/php/"', $tags);
        self::assertStringContainsString('href="/tags/tools/"', $tags);
        self::assertStringContainsString('<span class="count">2</span>', $tags);

        // a value page names its value and repeats the records of that value only
        $php = $this->read('site/build/tags/php/index.html');

        self::assertStringContainsString('<h1>php</h1>', $php);
        self::assertStringContainsString('<title>php — ForkGen demo</title>', $php);
        self::assertStringContainsString('/blog/collections/', $php);
        self::assertStringContainsString('/blog/hello/', $php);
        self::assertStringNotContainsString('/blog/pagination/', $php);

        $month = $this->read('site/build/archive/2026/01/index.html');

        self::assertStringContainsString('<h1>2026-01</h1>', $month);
        self::assertStringContainsString('/blog/hello/', $month);
        self::assertStringNotContainsString('/blog/bye/', $month);
        self::assertStringContainsString('/blog/bye/', $this->read('site/build/archive/2025/12/index.html'));

        self::assertFileExists($this->path('site/build/blog/hello/cover.jpg'));
        self::assertSame(
            $this->read('site/static/css/site.css'),
            $this->read('site/build/static/css/site.css'),
        );
        self::assertDirectoryDoesNotExist($this->path('site/build/_drafts'));
        self::assertStringNotContainsString('skipped:', $report->summary());
        self::assertStringNotContainsString('notices:', $report->summary());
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
            $this->read('site/build/index.html'),
        );
        self::assertStringContainsString(
            '<link rel="canonical" href="https://example.test/blog/page/2/">',
            $this->read('site/build/blog/page/2/index.html'),
        );

        $notFound = $this->read('site/build/404.html');

        self::assertStringContainsString('<h1>Страница не найдена</h1>', $notFound);
        self::assertStringContainsString(
            '<link rel="canonical" href="https://example.test/404.html">',
            $notFound,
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
            (int) strpos($feed, '/blog/hello/'),
        );

        $sitemap = $this->read('site/build/sitemap.xml');

        self::assertStringStartsWith('<?xml version="1.0" encoding="UTF-8"?>', $sitemap);
        self::assertNotFalse(simplexml_load_string($sitemap), 'The sitemap must be well-formed XML.');
        // sixteen HTML pages: the two file pages of section 24.1 are artifacts, not pages
        self::assertSame(16, substr_count($sitemap, '<loc>'));
        self::assertStringNotContainsString('404.html', $sitemap);
        self::assertStringNotContainsString('feed.xml', $sitemap);
        self::assertStringContainsString('    <loc>https://example.test/tags/php/</loc>', $sitemap);
        self::assertStringContainsString('    <loc>https://example.test/archive/2026/01/</loc>', $sitemap);
        self::assertStringContainsString(
            '<link rel="canonical" href="https://example.test/tags/php/">',
            $this->read('site/build/tags/php/index.html'),
        );
        self::assertLessThan(
            (int) strpos($sitemap, 'https://example.test/about/'),
            (int) strpos($sitemap, 'https://example.test/'),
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
                $error->getMessage(),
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
                $error->getMessage(),
            );
        }

        self::assertFileDoesNotExist($this->path('site/build/404.html'));
    }

    public function testBrokenPageFailsOnlyItselfAndReportHasSections(): void
    {
        $config = $this->demoConfig(failing: true);

        $report = (new SiteGenerator($config))->build();
        $summary = $report->summary(LogLevel::Info);

        self::assertTrue($report->hasFailures());
        self::assertSame(19, $report->pageCount);
        self::assertCount(18, $report->written);
        self::assertSame(['/notes/' => BuildReport::SKIP_NO_ROUTE], $report->skipped);
        self::assertSame(['route "/promo/**" matched nothing'], $report->notices);
        self::assertStringContainsString(
            'failed /broken/ block #2 "body" (content/broken/body.md): Undefined field "body"',
            $summary,
        );
        self::assertStringContainsString('skipped:' . PHP_EOL . '  /notes/ (no route)', $summary);
        self::assertStringContainsString('notices:' . PHP_EOL . '  route "/promo/**" matched nothing', $summary);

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
                $error->getMessage(),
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
                $error->getMessage(),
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
                $error->getMessage(),
            );
        }
    }

    public function testIncrementalDemoRebuildReusesEveryPage(): void
    {
        $this->demoConfig(incremental: true);

        $first = (new SiteGenerator($this->config()))->build();
        $second = (new SiteGenerator($this->config()))->build();

        self::assertSame(0, $first->reused);
        self::assertCount(18, $first->written);
        self::assertSame(18, $second->reused);
        self::assertSame([], $second->written);
        self::assertSame(0, $second->forkCount);
        self::assertCount(18, $second->skipped);
        self::assertSame([BuildReport::SKIP_UNCHANGED], array_values(array_unique($second->skipped)));
        self::assertStringContainsString('(forks: 0, reused: 18)', $second->summary());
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
        self::assertCount(18, $cache['pages']);

        $divs = $cache['divs'];

        self::assertIsArray($divs);
        // every markdown field of the tree: 24 of 0.7, the two fields of "content/tags", the
        // three value fields "tags.md" of the records and the three "menu.md" fields of
        // section 32 (about, blog, tags)
        self::assertCount(32, $divs);
        self::assertSame(['note'], $divs['blog/hello/body.md']['names']);
        self::assertSame(['note'], $divs['blog/pagination/body.md']['names']);
        // a value field is a markdown field like the others: the div cache keeps it too
        self::assertSame([], $divs['blog/hello/tags.md']['names']);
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
        self::assertCount(18, $clean->written);

        $afterClean = json_decode($this->read('site/var/cache.json'), true);

        self::assertIsArray($afterClean);
        self::assertArrayNotHasKey('divs', $afterClean);

        $second = (new SiteGenerator($this->config()))->build();

        self::assertSame(18, $second->reused);

        $afterSecond = json_decode($this->read('site/var/cache.json'), true);

        self::assertIsArray($afterSecond);
        self::assertCount(32, $afterSecond['divs']);
    }

    public function testIncrementalDemoRebuildsOnlyTheEditedPage(): void
    {
        $this->demoConfig(incremental: true);
        (new SiteGenerator($this->config()))->build();

        $this->write('site/content/about/title.md', "# О проекте\n");

        $report = (new SiteGenerator($this->config()))->build();

        self::assertSame(['/about/'], $report->written);
        self::assertSame(17, $report->reused);
        self::assertFileExists($this->path('site/var/cache.json'));
    }

    /**
     * A site block is rendered on every page, so the field its "where" reads is material of
     * every page key (docs/spec.md, section 32): editing "about/menu.md" rebuilds the site,
     * while editing "about/title.md" above rebuilds the page of that title only.
     */
    public function testIncrementalDemoRebuildsEveryPageAfterEditingTheMenuField(): void
    {
        $this->demoConfig(incremental: true);
        (new SiteGenerator($this->config()))->build();

        $this->write('site/content/about/menu.md', "Про нас\n");

        $report = (new SiteGenerator($this->config()))->build();

        self::assertFalse($report->hasFailures());
        self::assertCount(18, $report->written);
        self::assertSame(0, $report->reused);
        self::assertStringContainsString(
            '<a href="/about/">Про нас</a>',
            $this->read('site/build/index.html'),
        );
    }

    public function testIncrementalDemoRebuildsTheListingOfAnEditedPost(): void
    {
        $this->demoConfig(incremental: true);
        (new SiteGenerator($this->config()))->build();

        $this->write('site/content/blog/hello/title.md', "# Hello again\n");

        $report = (new SiteGenerator($this->config()))->build();

        // the post itself, the three blog listing pages and the feed show its title; the
        // pages of the record's tag and month repeat every field of the record (26.8)
        self::assertSame(
            [
                '/archive/2026/01/',
                '/blog/',
                '/blog/page/2/',
                '/blog/page/3/',
                '/blog/hello/',
                '/feed.xml',
                '/tags/fork-join/',
                '/tags/php/',
            ],
            $report->written,
        );
        self::assertSame(10, $report->reused);
    }

    /**
     * A new record joins a tag and a month: the value pages rebuild with the new item and
     * the index of the values counts it, without "--clean" (docs/spec.md, section 26.8).
     * The page of a value the record did not join stays in the cache.
     */
    public function testAddingARecordRebuildsTheValuePagesOfItsTagAndMonth(): void
    {
        $this->demoConfig(incremental: true);
        (new SiteGenerator($this->config()))->build();

        $this->write('site/content/blog/newcomer/title.md', "# Newcomer\n");
        $this->write('site/content/blog/newcomer/date.md', "2026-01-14\n");
        $this->write('site/content/blog/newcomer/body.md', "Новая запись.\n");
        $this->write('site/content/blog/newcomer/tags.md', "php\n");

        $report = (new SiteGenerator($this->config()))->build();

        self::assertFalse($report->hasFailures());
        self::assertContains('/blog/newcomer/', $report->written);
        self::assertContains('/tags/', $report->written);
        self::assertContains('/tags/php/', $report->written);
        self::assertContains('/archive/2026/01/', $report->written);
        self::assertNotContains('/tags/tools/', $report->written);
        self::assertNotContains('/tags/fork-join/', $report->written);

        self::assertStringContainsString('/blog/newcomer/', $this->read('site/build/tags/php/index.html'));
        self::assertStringContainsString('<span class="count">3</span>', $this->read('site/build/tags/index.html'));
    }

    public function testIncrementalDemoRebuildsEveryPageAfterAPartialChange(): void
    {
        $this->demoConfig(incremental: true);
        (new SiteGenerator($this->config()))->build();

        $this->write('site/templates/partials/site-nav.html', "<nav class=\"site-nav\">new</nav>\n");

        $report = (new SiteGenerator($this->config()))->build();

        // every page whose templates reach the partial; the feed template does not include it
        self::assertCount(17, $report->written);
        self::assertSame(1, $report->reused);
    }

    public function testIncrementalDemoRebuildsAfterARoutesChange(): void
    {
        $this->demoConfig(incremental: true);
        (new SiteGenerator($this->config()))->build();

        $this->write('site/routes.yaml', $this->read('site/routes.yaml') . "\n# changed\n");

        $report = (new SiteGenerator($this->config()))->build();

        self::assertCount(18, $report->written);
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
        self::assertSame(18, $report->pageCount);

        $home = $this->read('site/build/index.html');

        self::assertStringContainsString('href="./"', $home);
        self::assertStringContainsString('href="./about/"', $home);
        self::assertStringContainsString('href="./blog/"', $home);
        self::assertStringContainsString('href="./tags/"', $home);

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

        // a value page is two levels deep too: the records link relative to it
        $tag = $this->read('site/build/tags/php/index.html');

        self::assertStringContainsString('href="../../blog/hello/"', $tag);
        self::assertStringContainsString('href="../../tags/"', $tag);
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
            new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS),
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
                    sprintf('Link "%s" in "%s" does not resolve.', $url, $from),
                );

                if (!str_ends_with($url, '.css') && !str_ends_with($url, '.jpg')) {
                    self::assertStringEndsWith('.html', $url, sprintf('Page link "%s" in "%s".', $url, $from));
                }
            }
        }

        self::assertSame(17, $pages);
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

        self::assertCount(18, $report->written);
        self::assertSame(0, $report->reused);
        self::assertStringContainsString('href="./about/"', $this->read('site/build/index.html'));
    }

    /**
     * Mockups of docs/spec.md, section 29: the regions of "mockups/home.html" become block
     * templates of the demo site, and the build picks them up without a restart — the
     * template cache is keyed by path and mtime (section 29.5).
     */
    public function testMockupsCompileIntoTheDemoTemplates(): void
    {
        $this->demoConfig();

        [$exitCode, $stdout, $stderr] = $this->runCli('mockups');

        self::assertSame(0, $exitCode, $stderr);
        self::assertSame('', $stdout);
        self::assertStringContainsString('Compiled 2 region(s) from 1 mockup(s)', $stderr);

        // the markers and the rest of the mockup are dropped, the body is copied as written
        self::assertSame(
            "<section class=\"hero\">\n  <h1>{{ title|text }}</h1>\n  {{ body }}\n</section>\n",
            $this->read('site/templates/home/hero.html'),
        );
        self::assertSame(
            "<ul class=\"posts\">{{ include \"partials/pager\" }}</ul>\n",
            $this->read('site/templates/home/posts.html'),
        );

        // the compiled tree corresponds to the mockup, so "--check" is a clean gate
        [$exitCode, $stdout, $stderr] = $this->runCli('mockups', ['--check']);

        self::assertSame(0, $exitCode, $stderr);
        self::assertSame('', $stdout);
        self::assertStringContainsString('no differences.', $stderr);

        // the compiler writes into the sources only: the build is the same as before
        $report = (new SiteGenerator($this->config()))->build();

        self::assertFalse($report->hasFailures());
        self::assertSame(18, $report->pageCount);
    }

    /**
     * Logging of docs/spec.md, section 31: two builds of one tree produce the same files,
     * the default report of an incremental rebuild is one line plus the errors and notices,
     * "info" returns the skipped pages and "debug" the records of the run.
     */
    public function testAnIncrementalRebuildReportsOneLineUnlessTheThresholdAsksForMore(): void
    {
        $this->demoConfig(incremental: true);
        $this->runCli('build');

        $before = $this->pageHashes();

        [$exitCode, $stdout, $stderr] = $this->runCli('build');

        self::assertSame(0, $exitCode, $stderr);
        self::assertSame('', $stdout);
        self::assertStringContainsString('Built 0 of 18 page(s)', $stderr);
        self::assertStringContainsString('reused: 18)', $stderr);
        self::assertStringNotContainsString('(unchanged)', $stderr);
        self::assertSame($before, $this->pageHashes());

        [, , $info] = $this->runCli('build', ['--log=info']);

        self::assertStringContainsString('skipped:' . PHP_EOL . '  / (unchanged)', $info);
        self::assertStringContainsString('  /blog/hello/ (unchanged)', $info);

        [, , $debug] = $this->runCli('build', ['--log=debug']);

        self::assertStringContainsString('page /blog/hello/: unchanged, reused', $debug);
        self::assertStringContainsString('cache: saved 18 page(s)', $debug);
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
            $stderr,
        );

        rewind($stdout);
        rewind($stderr);

        self::assertSame('', (string) stream_get_contents($stdout));
        self::assertSame(0, $exitCode);
        self::assertStringContainsString('Built 18 of 18 page(s)', (string) stream_get_contents($stderr));
        self::assertFileExists($this->path('site/build/index.html'));
    }

    /**
     * Image fields of section 33 in a real build: a graphic file is a field of its directory
     * and an asset, so the template prints the tag with the size of the file itself and the
     * file lies next to the page. "{{ cover|text }}" is the URL of the file, which is how a
     * template writes its own "alt" or a link to the picture.
     */
    public function testImageFixturePrintsTagsWithTheSizeOfTheFiles(): void
    {
        $this->copyFixture('images', $this->path('site'));

        $report = (new SiteGenerator($this->config()))->build();

        self::assertFalse($report->hasFailures(), implode("\n", $report->failures));
        self::assertSame(['/', '/post/'], $report->written);
        self::assertSame([], $report->notices);

        $post = $this->read('site/build/post/index.html');

        self::assertStringContainsString('<h1>A post</h1>', $post);
        self::assertStringContainsString(
            '<img src="/post/cover.png" width="2" height="3" alt="A test picture" loading="lazy" decoding="async">',
            $post,
        );
        self::assertStringContainsString('<img src="/post/cover.png" alt="Cover">', $post);
        self::assertStringContainsString('<p>Text of the post.</p>', $post);
        self::assertFileExists($this->path('site/build/post/cover.png'));

        $home = $this->read('site/build/index.html');

        self::assertStringContainsString('<h1>Image fields</h1>', $home);
        self::assertFileDoesNotExist($this->path('site/build/cover.png'));
    }

    /**
     * A picture that is not a readable image fails only the page whose template prints it:
     * the tree does not read the bytes, so the page that never names the field is written
     * (section 33.4).
     */
    public function testABrokenImageFailsOnlyThePageThatPrintsIt(): void
    {
        $this->copyFixture('images', $this->path('site'));
        $this->write('site/content/post/cover.png', 'not a png');

        $report = (new SiteGenerator($this->config()))->build();

        self::assertSame(['/'], $report->written);
        self::assertArrayHasKey('/post/', $report->failures);
        self::assertStringContainsString(
            'Image "content/post/cover.png" is not a readable image file.',
            $report->failures['/post/']->getMessage(),
        );
        self::assertStringNotContainsString('<img', $this->read('site/build/index.html'));
    }

    /**
     * The gallery recipes of the user guide (section 16): a record gallery (A1), albums with
     * an index (A2), the site-block teaser and the "og:image" line of section 11. The fixture
     * is the recipe of the guide, so an engine change that breaks the recipe breaks this test.
     */
    public function testGalleryFixtureBuildsRecordGalleryAlbumsAndTeaser(): void
    {
        $this->copyFixture('gallery', $this->path('site'));

        $report = (new SiteGenerator($this->config()))->build();

        self::assertFalse($report->hasFailures(), implode("\n", $report->failures));
        self::assertSame(
            ['/', '/blog/hello/', '/gallery/', '/gallery/eda/', '/gallery/sea/'],
            $report->written,
        );

        $post = $this->read('site/build/blog/hello/index.html');
        self::assertStringContainsString(
            '<div class="gallery"><figure><img src="/blog/hello/frame-01/cover.png" width="2" height="3"'
                . ' alt="First frame" loading="lazy" decoding="async"><figcaption>First frame</figcaption></figure>',
            $post,
        );
        self::assertStringContainsString(
            '<img src="/blog/hello/frame-02/cover.png" width="2" height="3" alt="Second frame" loading="lazy" decoding="async">',
            $post,
        );
        self::assertFileExists($this->path('site/build/blog/hello/frame-01/cover.png'));

        $gallery = $this->read('site/build/gallery/index.html');
        self::assertStringContainsString('<span class="count">2</span>', $gallery);
        self::assertStringContainsString('<span class="count">1</span>', $gallery);

        $sea = strpos($gallery, 'href="/gallery/sea/"');
        $eda = strpos($gallery, 'href="/gallery/eda/"');
        self::assertIsInt($sea);
        self::assertIsInt($eda);
        // Date desc: the sea album (2026-06) comes before eda (2026-05).
        self::assertLessThan($eda, $sea);

        $album = $this->read('site/build/gallery/eda/index.html');
        self::assertStringContainsString(
            '<meta property="og:image" content="https://example.test/gallery/eda/cover.png">',
            $album,
        );
        self::assertStringContainsString(
            '<img src="/gallery/eda/cover.png" width="2" height="3" alt="Cover of Eda" loading="lazy" decoding="async">',
            $album,
        );
        self::assertStringContainsString('alt="Eda, frame two"', $album);

        $seaAlbum = $this->read('site/build/gallery/sea/index.html');
        self::assertStringContainsString(
            '<img src="/gallery/sea/cover.png" width="2" height="3" alt="" loading="lazy" decoding="async">',
            $seaAlbum,
        );
        self::assertFileExists($this->path('site/build/gallery/sea/frame-01/cover.png'));

        $home = $this->read('site/build/index.html');
        self::assertStringContainsString('<div class="albums">', $home);
        self::assertStringContainsString('href="/gallery/sea/"', $home);
        self::assertStringContainsString('href="/gallery/eda/"', $home);

        // Frames stay data directories: no page is written for them.
        self::assertFileDoesNotExist($this->path('site/build/blog/hello/frame-01/index.html'));
        self::assertFileDoesNotExist($this->path('site/build/gallery/eda/frame-01/index.html'));
    }

    /**
     * The nested menu fixture (docs/spec.md, section 35): the menu lives in the service tree
     * "content/_menu", a group wraps its sub-items in a <details>, a leaf is a single link
     * and every level has its own order. The directory "_menu/docs/draft" has no "menu" field
     * and stays out of the menu; editing the label of a sub-item rebuilds every page, editing
     * a file the menu never reads rebuilds nothing.
     */
    public function testMenuFixtureBuildsNestedGroupsInTheOrderOfTheMenuFiles(): void
    {
        $this->copyFixture('menu', $this->path('site'));

        $report = (new SiteGenerator($this->config()))->build();

        self::assertFalse($report->hasFailures(), implode("\n", $report->failures));
        self::assertSame(['/', '/about/', '/blog/', '/blog/hello/'], $report->written);

        $nav = '<nav class="menu">'
            . '<a href="/">Главная</a>' . "\n"
            . '<details><summary>Блог</summary>'
            . '<a href="/blog/">Fork-join</a>' . "\n"
            . '<a href="/blog/hello/">Привет</a>'
            . '</details>' . "\n"
            . '<a href="/about/">О проекте</a>' . "\n"
            . '<details><summary>Документация</summary>'
            . '<details><summary>Руководство</summary><a href="/about/">Установка</a></details>'
            . '</details>'
            . '</nav>';

        $home = $this->read('site/build/index.html');

        self::assertStringContainsString($nav, $home);
        self::assertStringContainsString($nav, $this->read('site/build/blog/hello/index.html'));
        self::assertStringNotContainsString('Черновик', $home);

        $this->write('site/content/_menu/blog/hello/menu.md', "Привет, блог\n");

        $edited = (new SiteGenerator($this->config()))->build();

        self::assertCount(4, $edited->written);
        self::assertSame(0, $edited->reused);
        self::assertStringContainsString(
            '<a href="/blog/hello/">Привет, блог</a>',
            $this->read('site/build/about/index.html'),
        );

        $this->write('site/content/_menu/docs/draft/note.txt', "Заметка\n");

        $noop = (new SiteGenerator($this->config()))->build();

        self::assertSame([], $noop->written);
        self::assertSame(4, $noop->reused);
    }

    /**
     * The hooks fixture of sections 36, 37 and 38: "field_text" fills "{{year}}" in the fields
     * and in the data files, "page_rendered" marks every page with its URL, "asset" minifies
     * the style sheet of the assets directory and copies the content asset as it is, and
     * "after_build" counts the builds in the output directory.
     */
    public function testHooksFixtureAppliesFieldTextPageRenderedAndAfterBuild(): void
    {
        $this->copyFixture('hooks', $this->path('site'));

        $report = (new SiteGenerator($this->config()))->build();

        self::assertFalse($report->hasFailures(), implode("\n", $report->failures));
        self::assertSame(['/', '/about/'], $report->written);

        $home = $this->read('site/build/index.html');

        self::assertStringContainsString('<p>Made in 2026</p>', $home);
        self::assertStringContainsString('<p><strong>FAQ</strong> for 2026</p>', $home);
        self::assertStringContainsString('<p>Navigation 2026</p>', $home);
        self::assertStringContainsString("<!-- / -->\n</body>", $home);

        $about = $this->read('site/build/about/index.html');

        self::assertStringContainsString('<p>About since 2026</p>', $about);
        self::assertStringContainsString("<!-- /about/ -->\n</body>", $about);
        self::assertSame('body { margin: 0; }', $this->read('site/build/static/css/site.css'));
        self::assertSame('png', $this->read('site/build/about/photo.png'));
        self::assertSame('1', $this->read('site/build/after-build.txt'));
    }

    /**
     * The incremental build with hooks (sections 36.7, 37.6 and 38.6): an edited page is the
     * only one rebuilt, a data file and the "field_text" and "page_rendered" hooks are material
     * of every page, the "asset" hook runs on every build without touching the fingerprints,
     * and the "after_build" hook runs on every build, including one that reuses every page and
     * one whose hook file was edited.
     */
    public function testHooksFixtureIncrementalBuildWithHooksAndData(): void
    {
        $this->copyFixture('hooks', $this->path('site'));
        (new SiteGenerator($this->config()))->build();

        $reused = (new SiteGenerator($this->config()))->build();

        self::assertSame([], $reused->written);
        self::assertSame(2, $reused->reused);
        self::assertSame('2', $this->read('site/build/after-build.txt'));

        $this->write('site/content/about/body.md', "About since {{year}} again\n");

        $edited = (new SiteGenerator($this->config()))->build();

        self::assertSame(['/about/'], $edited->written);
        self::assertSame(1, $edited->reused);
        self::assertStringContainsString('About since 2026 again', $this->read('site/build/about/index.html'));
        self::assertSame('3', $this->read('site/build/after-build.txt'));

        $this->write('site/data/faq.md', "**FAQ** for {{year}} and beyond\n");

        $data = (new SiteGenerator($this->config()))->build();

        self::assertSame(['/', '/about/'], $data->written);
        self::assertStringContainsString(
            '<strong>FAQ</strong> for 2026 and beyond',
            $this->read('site/build/about/index.html'),
        );

        $this->write(
            'site/hooks/field-text.php',
            str_replace('2026', '2027', $this->read('site/hooks/field-text.php')),
        );

        $fieldHook = (new SiteGenerator($this->config()))->build();

        self::assertSame(['/', '/about/'], $fieldHook->written);
        self::assertStringContainsString('About since 2027 again', $this->read('site/build/about/index.html'));

        $this->write(
            'site/hooks/page-rendered.php',
            str_replace("'<!-- '", "'<!-- page '", $this->read('site/hooks/page-rendered.php')),
        );

        $pageHook = (new SiteGenerator($this->config()))->build();

        self::assertSame(['/', '/about/'], $pageHook->written);
        self::assertStringContainsString("<!-- page / -->\n</body>", $this->read('site/build/index.html'));
        self::assertSame('6', $this->read('site/build/after-build.txt'));

        // The "asset" hook has no fingerprint line (section 38.6): an edited style sheet and an
        // edited hook are processed again on a build that reuses every page.
        $this->write('site/static/css/site.css', "body {\n  color: #000;\n}\n");

        $assetSource = (new SiteGenerator($this->config()))->build();

        self::assertSame([], $assetSource->written);
        self::assertSame(2, $assetSource->reused);
        self::assertSame('body { color: #000; }', $this->read('site/build/static/css/site.css'));

        $this->write(
            'site/hooks/asset.php',
            str_replace(
                'file_put_contents($asset->to, trim(',
                "file_put_contents(\$asset->to, 'v2 ' . trim(",
                $this->read('site/hooks/asset.php'),
            ),
        );

        $assetHook = (new SiteGenerator($this->config()))->build();

        self::assertSame([], $assetHook->written);
        self::assertSame(2, $assetHook->reused);
        self::assertSame('v2 body { color: #000; }', $this->read('site/build/static/css/site.css'));

        $this->write('site/hooks/after-build.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            use ForkGen\Config\SiteConfig;
            use ForkGen\Log\Logger;

            return static function (SiteConfig $config, Logger $logger): void {
                file_put_contents($config->outputDir . DIRECTORY_SEPARATOR . 'after-build.txt', 'done');
            };
            PHP);

        $afterHook = (new SiteGenerator($this->config()))->build();

        self::assertSame([], $afterHook->written);
        self::assertSame(2, $afterHook->reused);
        self::assertSame('done', $this->read('site/build/after-build.txt'));
    }

    /**
     * A failure of the "asset" hook is an error of the build (section 38.5): the CLI returns 1,
     * the message names the hook and the asset, and what was built before stays in place.
     */
    public function testABrokenAssetHookReturnsOneAndKeepsTheOutputOfTheBuild(): void
    {
        $this->copyFixture('hooks', $this->path('site'));
        $this->write(
            'site/hooks/asset.php',
            str_replace(
                'return static function (Asset $asset, Logger $logger): void {',
                "return static function (Asset \$asset, Logger \$logger): void {\n"
                    . "    if (str_ends_with(\$asset->file, '.css')) {\n"
                    . "        throw new RuntimeException('no styles');\n"
                    . '    }',
                $this->read('site/hooks/asset.php'),
            ),
        );

        [$exitCode, $stdout, $stderr] = $this->runCli('build');

        self::assertSame(1, $exitCode);
        self::assertSame('', $stdout);
        self::assertStringContainsString('forkgen: Hook "asset" failed for "static/css/site.css": no styles', $stderr);
        self::assertFileExists($this->path('site/build/index.html'));
        self::assertSame('png', $this->read('site/build/about/photo.png'));
        self::assertFileDoesNotExist($this->path('site/build/static/css/site.css'));
    }

    /**
     * A broken hook stops the build before "--clean" and before the first page (section
     * 36.3): the output of the previous build stays where it is and the CLI returns 1.
     */
    public function testAMissingHookStopsTheBuildBeforeCleanAndReturnsOne(): void
    {
        $this->copyFixture('hooks', $this->path('site'));
        (new SiteGenerator($this->config()))->build();

        self::assertFileExists($this->path('site/build/index.html'));
        unlink($this->path('site/hooks/page-rendered.php'));

        [$exitCode, $stdout, $stderr] = $this->runCli('build', ['--clean']);

        self::assertSame(1, $exitCode);
        self::assertSame('', $stdout);
        self::assertStringContainsString('forkgen: Hook file "', $stderr);
        self::assertStringContainsString('page-rendered.php" was not found.', $stderr);
        self::assertFileExists($this->path('site/build/index.html'));
    }

    /**
     * A broken data file is a validation error of section 37.3: the build stops before the
     * output directory is created and the CLI returns 1.
     */
    public function testABrokenDataFileStopsTheBuildBeforeOutput(): void
    {
        $this->copyFixture('hooks', $this->path('site'));
        $this->write('site/data/logo.png', 'png');

        try {
            (new SiteGenerator($this->config()))->build();
            self::fail('A broken data file must stop the build.');
        } catch (ForkGenException $error) {
            self::assertStringContainsString(
                'Invalid data file "data/logo.png": only ".md", ".html" and ".txt" files are allowed.',
                $error->getMessage(),
            );
        }

        self::assertDirectoryDoesNotExist($this->path('site/build'));
    }

    /**
     * SHA-256 of every built page, keyed by its path inside "site/build": a rebuild that
     * changes nothing must keep every hash.
     *
     * @return array<string, string>
     */
    private function pageHashes(): array
    {
        $hashes = [];

        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->path('site/build'), RecursiveDirectoryIterator::SKIP_DOTS),
        ) as $file) {
            if (!$file->isFile()) {
                continue;
            }

            $relative = substr($file->getPathname(), strlen($this->path('site/build')) + 1);

            $hashes[str_replace('\\', '/', $relative)] = (string) hash_file('sha256', $file->getPathname());
        }

        ksort($hashes, SORT_STRING);

        return $hashes;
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
            // "page.lang" of the demo templates (section 27.7) needs a language list.
            "'languages' => ['ru'],",
        ];

        if ($incremental) {
            $lines[] = "'incremental' => true,";
        }

        foreach ($extra as $line) {
            $lines[] = $line;
        }

        $this->write('site/config.php', "<?php\n\nreturn [\n    " . implode("\n    ", $lines) . "\n];\n");
    }

    /**
     * Runs a CLI command on the copied demo site.
     *
     * @param list<string> $extra additional options
     *
     * @return array{int, string, string} exit code, stdout, stderr
     */
    private function runCli(string $command, array $extra = []): array
    {
        $stdout = fopen('php://memory', 'w+');
        $stderr = fopen('php://memory', 'w+');

        self::assertIsResource($stdout);
        self::assertIsResource($stderr);

        $exitCode = (new Application())->run(
            ['forkgen', $command, '--config=' . $this->path('site/config.php'), ...$extra],
            $stdout,
            $stderr,
        );

        rewind($stdout);
        rewind($stderr);

        return [$exitCode, (string) stream_get_contents($stdout), (string) stream_get_contents($stderr)];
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
