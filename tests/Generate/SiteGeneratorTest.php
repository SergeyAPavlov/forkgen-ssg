<?php

declare(strict_types=1);

namespace ForkGen\Tests\Generate;

use ForkGen\Config\SiteConfig;
use ForkGen\Exceptions\ForkGenException;
use ForkGen\Generate\BuildReport;
use ForkGen\Generate\SiteGenerator;
use ForkGen\Log\LogLevel;
use ForkGen\Log\Logger;
use ForkGen\Render\BlockRenderException;
use ForkGen\Tests\Support\TempDirectory;
use PHPUnit\Framework\TestCase;

/**
 * Build pipeline of docs/spec.md, sections 10–13: one fork per page, directory-style
 * output, content assets, --clean, --now, and a failure that stops only its own page.
 */
final class SiteGeneratorTest extends TestCase
{
    use TempDirectory;

    protected function tearDown(): void
    {
        $this->cleanupTemporaryDirectory();
    }

    public function testBuildsEveryPageAndReportsSuccess(): void
    {
        $this->writePage('', 'Home');
        $this->writePage('about', 'About');

        $report = $this->generator()->build();

        self::assertFalse($report->hasFailures());
        self::assertSame(2, $report->pageCount);
        self::assertSame(['/', '/about/'], $report->written);
        self::assertSame(2, $report->forkCount);
        self::assertNull($report->reused);
        self::assertGreaterThan(0.0, $report->seconds);
        self::assertStringStartsWith('Built 2 of 2 page(s)', $report->summary());

        self::assertStringContainsString('<h1>Home</h1>', $this->read('build/index.html'));
        self::assertStringContainsString('<h1>About</h1>', $this->read('build/about/index.html'));
    }

    public function testBrokenBlockFailsOnlyItsPage(): void
    {
        $this->writePage('', 'Home');
        $this->writePage('about', 'About');
        $this->write('content/broken/title.md', "# Broken\n");

        $report = $this->generator()->build();

        self::assertTrue($report->hasFailures());
        self::assertSame(['/', '/about/'], $report->written);
        self::assertArrayHasKey('/broken/', $report->failures);

        $error = $report->failures['/broken/'];

        self::assertInstanceOf(BlockRenderException::class, $error);
        self::assertSame(2, $error->blockNumber);
        self::assertSame('body', $error->blockName);
        self::assertSame('content/broken/body.md', $error->source);
        self::assertStringContainsString(
            'failed /broken/ block #2 "body" (content/broken/body.md): Undefined field "body"',
            $report->summary(),
        );

        self::assertFileExists($this->path('build/index.html'));
        self::assertFileExists($this->path('build/about/index.html'));
        self::assertFileDoesNotExist($this->path('build/broken/index.html'));
    }

    public function testIncludeRendersInAChildForkOfThePage(): void
    {
        $this->writePage('', 'Home');
        $this->write('templates/partials/site-nav.html', '<nav>{{ title }}</nav>');
        $this->write('templates/page.html', '<main>{{ include "partials/site-nav" }}</main>');
        $this->writeRoutes(<<<'YAML'
            routes:
              - path: /**
                blocks:
                  - { name: hero, template: page }
            YAML);

        $report = $this->generator()->build();

        self::assertFalse($report->hasFailures());
        self::assertSame(2, $report->forkCount);
        self::assertSame(
            '<main><nav>' . "<h1>Home</h1>\n" . '</nav></main>',
            $this->read('build/index.html'),
        );
    }

    public function testFailedIncludeReportsTheChainAndTheDeepestTemplate(): void
    {
        $this->writePage('', 'Home');
        $this->write('templates/partials/nav.html', '<nav>{{ menu }}</nav>');
        $this->write('templates/partials/site-head.html', '{{ include "partials/nav" }}');
        $this->write('templates/page.html', '{{ include "partials/site-head" }}');
        $this->writeRoutes(<<<'YAML'
            routes:
              - path: /**
                blocks:
                  - { name: hero, template: page }
            YAML);

        $report = $this->generator()->build();

        self::assertTrue($report->hasFailures());
        self::assertArrayHasKey('/', $report->failures);

        $error = $report->failures['/'];

        self::assertInstanceOf(BlockRenderException::class, $error);
        self::assertSame(1, $error->blockNumber);
        self::assertSame('hero', $error->blockName);
        self::assertSame('templates/partials/nav.html', $error->source);
        self::assertSame(['page', 'partials/site-head', 'partials/nav'], $error->includeChain);
        self::assertStringContainsString(
            'Unknown placeholder "menu" in "templates/partials/nav.html"',
            $error->getMessage(),
        );
        self::assertStringContainsString(
            'failed / block #1 "hero" include "page → partials/site-head → partials/nav"'
                . ' (templates/partials/nav.html)',
            $report->summary(),
        );
        self::assertSame(3, $report->forkCount);
    }

    public function testCleanRemovesStaleOutput(): void
    {
        $this->writePage('', 'Home');
        $this->write('build/stale/leftover.html', 'old');

        $this->generator()->build(clean: true);

        self::assertFileDoesNotExist($this->path('build/stale/leftover.html'));
        self::assertFileExists($this->path('build/index.html'));
    }

    public function testRefusesToCleanWorkingDirectory(): void
    {
        $this->writePage('', 'Home');

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Refusing to clean');

        $this->generator(outputDir: $this->temporaryDirectory())->build(clean: true);
    }


    public function testCopiesContentAssetsAndAssetsDirectory(): void
    {
        $this->writePage('blog/hello', 'Hello');
        $this->write('content/blog/hello/cover.jpg', 'jpeg-bytes');
        $this->write('static/css/site.css', 'body{}');

        $this->generator(assetsDir: $this->path('static'))->build();

        self::assertSame('jpeg-bytes', $this->read('build/blog/hello/cover.jpg'));
        self::assertSame('body{}', $this->read('build/static/css/site.css'));
    }

    public function testNowIsNormalizedForReproducibleBuilds(): void
    {
        $this->writePage('', 'Home');

        $this->generator()->build(now: '2026-01-01T00:00:00+03:00');

        self::assertStringContainsString(
            '2025-12-31T21:00:00Z',
            $this->read('build/index.html'),
        );
    }

    public function testInvalidNowThrows(): void
    {
        $this->writePage('', 'Home');

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Invalid --now value "yesterday"');

        $this->generator()->build(now: 'yesterday');
    }

    public function testImpossibleNowDateThrows(): void
    {
        $this->writePage('', 'Home');

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Invalid --now value "2026-02-30T00:00:00Z"');

        $this->generator()->build(now: '2026-02-30T00:00:00Z');
    }

    public function testOutputCollisionThrows(): void
    {
        $this->write('content/static/title.md', "# Static\n");
        $this->write('static/index.html', 'asset');
        $this->writeRoutes(<<<'YAML'
            routes:
              - path: /**
                blocks:
                  - { name: title }
            YAML);

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Output collision: "static/index.html"');

        $this->generator(assetsDir: $this->path('static'))->build();
    }

    public function testSkippedAndWarningsAreReported(): void
    {
        $this->writePage('', 'Home');
        $this->write('content/notes/title.md', "# Notes\n");
        $this->writeRoutes(<<<'YAML'
            routes:
              - path: /
                blocks:
                  - { name: title }
                  - { name: body }
                  - { name: stamp, template: now }
              - path: /promo/**
                blocks:
                  - { name: title }
                  - { name: body }
                  - { name: stamp, template: now }
            YAML);

        $report = $this->generator()->build();
        $summary = $report->summary(LogLevel::Info);

        self::assertSame(['/notes/' => BuildReport::SKIP_NO_ROUTE], $report->skipped);
        self::assertSame(['route "/promo/**" matched nothing'], $report->notices);
        self::assertStringContainsString('skipped:' . PHP_EOL . '  /notes/ (no route)', $summary);
        self::assertStringContainsString('notices:' . PHP_EOL . '  route "/promo/**" matched nothing', $summary);
        self::assertFileDoesNotExist($this->path('build/notes/index.html'));
    }

    public function testEmptySiteThrows(): void
    {
        $this->writeRoutes(<<<'YAML'
            routes:
              - path: /shop/**
                blocks:
                  - { name: body }
            YAML);
        mkdir($this->path('content'), 0777, true);

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('No pages found');

        $this->generator()->build();
    }

    public function testIncrementalBuildReusesUnchangedPages(): void
    {
        $this->writeIncrementalSite();

        $first = $this->generator(incremental: true)->build();
        $second = $this->generator(incremental: true)->build();

        self::assertSame(0, $first->reused);
        self::assertSame(['/', '/about/'], $first->written);
        self::assertSame(2, $second->reused);
        self::assertSame([], $second->written);
        self::assertSame(0, $second->forkCount);
        self::assertSame(
            ['/' => BuildReport::SKIP_UNCHANGED, '/about/' => BuildReport::SKIP_UNCHANGED],
            $second->skipped,
        );
        self::assertStringContainsString('(forks: 0, reused: 2)', $second->summary());
        self::assertFileExists($this->path('var/cache.json'));
        self::assertStringContainsString('<h1>Home</h1>', $this->read('build/index.html'));
    }
    /**
     * The "incremental" argument overrides the config file: the dev server of section 23
     * forces the cache on without rewriting site/config.php.
     */
    public function testIncrementalArgumentOverridesTheConfig(): void
    {
        $this->writeIncrementalSite();

        self::assertNull($this->generator()->build()->reused);

        $first = $this->generator()->build(incremental: true);
        $second = $this->generator()->build(incremental: true);

        self::assertSame(0, $first->reused);
        self::assertSame(2, $second->reused);
        self::assertSame([], $second->written);
        self::assertFileExists($this->path('var/cache.json'));
    }



    public function testIncrementalBuildRebuildsOnlyTheChangedPage(): void
    {
        $this->writeIncrementalSite();
        $this->generator(incremental: true)->build();

        $this->write('content/about/title.md', "# About us\n");

        $report = $this->generator(incremental: true)->build();

        self::assertSame(['/about/'], $report->written);
        self::assertSame(1, $report->reused);
        self::assertSame(['/' => BuildReport::SKIP_UNCHANGED], $report->skipped);
        self::assertStringContainsString('<h1>About us</h1>', $this->read('build/about/index.html'));
    }

    public function testIncrementalBuildRebuildsPagesAfterAnIncludeChange(): void
    {
        $this->writeIncrementalSite();
        $this->generator(incremental: true)->build();

        $this->write('templates/partials/site-nav.html', '<nav>new</nav>');

        $report = $this->generator(incremental: true)->build();

        self::assertSame(['/', '/about/'], $report->written);
        self::assertSame(0, $report->reused);
    }

    public function testIncrementalBuildRebuildsPagesAfterRoutesChange(): void
    {
        $this->writeIncrementalSite();
        $this->generator(incremental: true)->build();

        $this->writeRoutes(<<<'YAML'
            vars:
              title: Changed
            routes:
              - path: /**
                blocks:
                  - { name: title }
                  - { name: body }
            YAML);

        $report = $this->generator(incremental: true)->build();

        self::assertSame(['/', '/about/'], $report->written);
        self::assertSame(0, $report->reused);
    }

    public function testPagesThatReadTheBuildMomentAreNeverCached(): void
    {
        $this->writePage('', 'Home');

        $this->generator(incremental: true)->build();

        $report = $this->generator(incremental: true)->build();

        self::assertSame(0, $report->reused);
        self::assertSame(['/'], $report->written);
        self::assertSame(['/' => BuildReport::SKIP_USES_NOW], $report->skipped);
        self::assertStringContainsString('(forks: 1, reused: 0)', $report->summary());

        // no page can be reused, so the file holds the div cache of the tree only (25.2)
        $cache = json_decode($this->read('var/cache.json'), true);

        self::assertIsArray($cache);
        self::assertSame([], $cache['pages']);
        self::assertSame(['body.md', 'title.md'], array_keys($cache['divs']));
    }

    public function testCleanRemovesTheCacheAndRebuildsEverything(): void
    {
        $this->writeIncrementalSite();
        $this->generator(incremental: true)->build();

        self::assertFileExists($this->path('var/cache.json'));

        $report = $this->generator(incremental: true)->build(clean: true);

        self::assertSame(['/', '/about/'], $report->written);
        self::assertSame(0, $report->reused);
    }

    public function testPageIsRebuiltWhenItsOutputFileIsGone(): void
    {
        $this->writeIncrementalSite();
        $this->generator(incremental: true)->build();

        unlink($this->path('build/index.html'));

        $report = $this->generator(incremental: true)->build();

        self::assertSame(['/'], $report->written);
        self::assertStringContainsString('<h1>Home</h1>', $this->read('build/index.html'));
    }

    public function testFailedPageLosesItsCacheEntry(): void
    {
        $this->writeIncrementalSite();
        $this->write('content/broken/title.md', "# Broken\n");

        $first = $this->generator(incremental: true)->build();

        self::assertTrue($first->hasFailures());

        $this->write('content/broken/body.md', "Fixed\n");

        $report = $this->generator(incremental: true)->build();

        self::assertFalse($report->hasFailures());
        self::assertSame(['/broken/'], $report->written);
        self::assertSame(2, $report->reused);
    }

    /**
     * A language version is written under its prefix, copies the assets of the directory it
     * mirrors, and names its own language (docs/spec.md, sections 27.4 to 27.9).
     */
    public function testBuildsLanguageVersionsUnderThePrefix(): void
    {
        $this->writePage('', 'Home');
        $this->writePage('about', 'About');
        $this->write('content/title.de.md', "# Startseite\n");
        $this->write('content/about/title.de.md', "# Über uns\n");
        $this->write('content/about/cover.jpg', 'jpeg');
        $this->write(
            'templates/page.html',
            '<html lang="{{ page.lang }}">{{ page.alternate.en }}|{{ page.alternate.de }}</html>',
        );
        $this->writeRoutes(<<<'YAML'
            routes:
              - path: /
                blocks:
                  - { name: hero, template: page }
              - path: /about
                blocks:
                  - { name: hero, template: page }
            YAML);

        $report = $this->generator(languages: ['en', 'de'])->build();

        self::assertFalse($report->hasFailures());
        self::assertSame(['/', '/about/', '/de/', '/de/about/'], $report->written);
        self::assertSame('<html lang="en">/|/de/</html>', $this->read('build/index.html'));
        self::assertSame('<html lang="de">/|/de/</html>', $this->read('build/de/index.html'));
        self::assertSame(
            '<html lang="en">/about/|/de/about/</html>',
            $this->read('build/about/index.html'),
        );
        self::assertSame(
            '<html lang="de">/about/|/de/about/</html>',
            $this->read('build/de/about/index.html'),
        );
        self::assertSame('jpeg', $this->read('build/about/cover.jpg'));
        self::assertSame('jpeg', $this->read('build/de/about/cover.jpg'));
        self::assertSame([], $report->notices);
    }

    /**
     * Debug records of section 31.2: the cache decision and the fork key of every page, the
     * written files, the copied assets and the include chain; the fingerprint hashes stay out.
     */
    public function testDebugRecordsReportTheCacheTheForkKeysAndTheWrittenFiles(): void
    {
        $this->writeIncrementalSite();

        $stream = fopen('php://memory', 'w+');
        self::assertIsResource($stream);

        $logger = new Logger($stream, LogLevel::Debug);

        $this->generator(incremental: true, logger: $logger)->build();
        $first = $this->contents($stream);

        self::assertStringContainsString('dir /: route "/**"', $first);
        self::assertStringContainsString('page /about/: cache miss, rebuild', $first);
        self::assertStringContainsString('page /about/: fork about', $first);
        self::assertStringContainsString('include "partials/site-nav" (page → partials/site-nav)', $first);
        self::assertStringContainsString('write index.html (', $first);
        self::assertStringContainsString('write about/index.html (', $first);
        self::assertStringContainsString('cache: saved 2 page(s) to "' . $this->path('var/cache.json') . '"', $first);
        self::assertDoesNotMatchRegularExpression('/[0-9a-f]{64}/', $first, 'fingerprint hashes are not printed');

        $this->generator(incremental: true, logger: $logger)->build();
        $all = $this->contents($stream);

        self::assertStringContainsString('page /about/: unchanged, reused', $all);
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
     * "page.lang_prefix" makes navigation language-aware: empty on the default language,
     * "<lang>/" on a version, so the same template links to the same language on every page
     * (docs/spec.md, sections 27.7 and 27.11).
     */
    public function testLangPrefixBuildsLanguageAwareNavigation(): void
    {
        $this->writePage('', 'Home');
        $this->writePage('about', 'About');
        $this->write('content/title.de.md', "# Startseite\n");
        $this->write('content/about/title.de.md', "# Über uns\n");
        $this->write(
            'templates/page.html',
            '<a href="{{ page.base }}{{ page.lang_prefix }}about/{{ page.index }}">{{ page.lang_prefix }}</a>',
        );
        $this->writeRoutes(<<<'YAML'
            routes:
              - path: /
                blocks:
                  - { name: hero, template: page }
              - path: /about
                blocks:
                  - { name: hero, template: page }
            YAML);

        $report = $this->generator(languages: ['en', 'de'])->build();

        self::assertFalse($report->hasFailures());
        self::assertSame('<a href="/about/"></a>', $this->read('build/index.html'));
        self::assertSame('<a href="/about/"></a>', $this->read('build/about/index.html'));
        self::assertSame('<a href="/de/about/">de/</a>', $this->read('build/de/index.html'));
        self::assertSame('<a href="/de/about/">de/</a>', $this->read('build/de/about/index.html'));
    }

    /**
     * A translation is content of its own: editing "title.de.md" rebuilds the German version
     * and leaves the default language alone (docs/spec.md, sections 25.3 and 27.6).
     */
    public function testIncrementalBuildRebuildsOnlyTheChangedLanguageVersion(): void
    {
        $this->writePage('', 'Home');
        $this->writePage('about', 'About');
        $this->write('content/title.de.md', "# Startseite\n");
        $this->write('templates/page.html', '<html lang="{{ page.lang }}">{{ title }}</html>');
        $this->writeRoutes(<<<'YAML'
            routes:
              - path: /**
                blocks:
                  - { name: hero, template: page }
            YAML);

        $this->generator(incremental: true, languages: ['en', 'de'])->build();

        $this->write('content/title.de.md', "# Willkommen\n");

        $report = $this->generator(incremental: true, languages: ['en', 'de'])->build();

        self::assertSame(['/de/'], $report->written);
        self::assertSame(2, $report->reused);
        self::assertStringContainsString('Willkommen', $this->read('build/de/index.html'));
        self::assertStringContainsString('Home', $this->read('build/index.html'));
    }

    /**
     * A listing is sorted by the field the page shows: the German version of a repeater is
     * ordered by the German titles, the default version by the base ones, so one order can
     * never be the order of another language (docs/spec.md, section 27.6). The items show
     * "dir.name", otherwise the sorted text would be the sort key in any order.
     */
    public function testLanguageVersionSortsByItsOwnFields(): void
    {
        $this->writePage('', 'Home');
        $this->write('content/title.de.md', "# Startseite\n");
        $this->write('content/_shared/a/title.md', "# Apple\n");
        $this->write('content/_shared/a/title.de.md', "# Zitrone\n");
        $this->write('content/_shared/b/title.md', "# Zitrone\n");
        $this->write('content/_shared/b/title.de.md', "# Apfel\n");
        $this->write('templates/page.html', '{{ title }}');
        $this->write('templates/item.html', '{{ dir.name }}');
        $this->writeRoutes(<<<'YAML'
            routes:
              - path: /
                blocks:
                  - { name: hero, template: page }
                  - name: list
                    path: "/_shared[]"
                    repeat: all
                    sort: title
                    template: item
                    separator: "|"
            YAML);

        $report = $this->generator(languages: ['en', 'de'])->build();

        self::assertFalse($report->hasFailures(), implode("\n", $report->failures));
        self::assertSame(['/', '/de/'], $report->written);
        self::assertStringContainsString('a|b', $this->read('build/index.html'));
        self::assertStringContainsString('<h1>Startseite</h1>', $this->read('build/de/index.html'));
        self::assertStringContainsString('b|a', $this->read('build/de/index.html'));
    }

    private function generator(
        ?string $assetsDir = null,
        ?string $outputDir = null,
        bool $incremental = false,
        array $languages = [],
        ?Logger $logger = null,
    ): SiteGenerator {
        $this->writeDefaultSite();

        return new SiteGenerator(
            new SiteConfig(
                contentDir: $this->path('content'),
                templatesDir: $this->path('templates'),
                outputDir: $outputDir ?? $this->path('build'),
                routesFile: $this->path('routes.yaml'),
                assetsDir: $assetsDir,
                incremental: $incremental,
                languages: $languages,
            ),
            logger: $logger,
        );
    }

    /**
     * Site of the incremental tests: no "now", so every page can be cached.
     */
    private function writeIncrementalSite(): void
    {
        $this->writePage('', 'Home');
        $this->writePage('about', 'About');
        $this->write('templates/partials/site-nav.html', '<nav>{{ site.title|text }}</nav>');
        $this->write('templates/page.html', <<<'HTML'
            {{ include "partials/site-nav" }}<h1>{{ title|text }}</h1>{{ body }}
            HTML);
        $this->writeRoutes(<<<'YAML'
            vars:
              title: Test
            routes:
              - path: /**
                blocks:
                  - { name: hero, template: page }
            YAML);
    }

    /**
     * The default site every test starts from: one page template and a catch-all route.
     */
    private function writeDefaultSite(): void
    {
        if (!is_file($this->path('templates/page.html'))) {
            $this->writeTemplates();
        }

        if (!is_file($this->path('routes.yaml'))) {
            $this->writeRoutes(<<<'YAML'
                routes:
                  - path: /**
                    blocks:
                      - { name: title }
                      - { name: body }
                      - { name: stamp, template: now }
                YAML);
        }
    }

    /**
     * A page of the default site: "<h1>{{ title }}</h1>{{ body }}<p>{{ now }}</p>".
     */
    private function writePage(string $directory, string $title): void
    {
        $prefix = $directory === '' ? '' : $directory . '/';

        $this->write('content/' . $prefix . 'title.md', '# ' . $title . "\n");
        $this->write('content/' . $prefix . 'body.md', "Body of {$title}\n");
    }

    private function writeRoutes(string $yaml): void
    {
        $this->write('routes.yaml', $yaml);
    }

    private function writeTemplates(): void
    {
        $this->write('templates/page.html', <<<'HTML'
            <h1>{{ title|text }}</h1>
            HTML);

        $this->write('templates/now.html', <<<'HTML'
            {{ now }}
            HTML);
    }

    private function path(string $relative): string
    {
        return $this->temporaryDirectory() . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
    }

    private function read(string $relative): string
    {
        return (string) file_get_contents($this->path($relative));
    }
}
