<?php

declare(strict_types=1);

namespace ForkGen\Tests\Generate;

use ForkGen\Config\SiteConfig;
use ForkGen\Exceptions\ForkGenException;
use ForkGen\Generate\SiteGenerator;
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
            $report->summary()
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
            $this->read('build/index.html')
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
            $error->getMessage()
        );
        self::assertStringContainsString(
            'failed / block #1 "hero" include "page → partials/site-head → partials/nav"'
                . ' (templates/partials/nav.html)',
            $report->summary()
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
            $this->read('build/index.html')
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
        $summary = $report->summary();

        self::assertSame(['/notes/'], $report->skipped);
        self::assertSame(['route "/promo/**" matched nothing'], $report->warnings);
        self::assertStringContainsString('skipped:' . PHP_EOL . '  /notes/ (no route)', $summary);
        self::assertStringContainsString('warnings:' . PHP_EOL . '  route "/promo/**" matched nothing', $summary);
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

    private function generator(?string $assetsDir = null, ?string $outputDir = null): SiteGenerator
    {
        $this->writeDefaultSite();

        return new SiteGenerator(new SiteConfig(
            contentDir: $this->path('content'),
            templatesDir: $this->path('templates'),
            outputDir: $outputDir ?? $this->path('build'),
            routesFile: $this->path('routes.yaml'),
            assetsDir: $assetsDir,
        ));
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
