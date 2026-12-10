<?php

declare(strict_types=1);

namespace ForkGen\Tests\Generate;

use ForkGen\Config\SiteConfig;
use ForkGen\Exceptions\ForkGenException;
use ForkGen\Generate\SiteGenerator;
use ForkGen\Tests\Support\TempDirectory;
use PHPUnit\Framework\TestCase;

final class SiteGeneratorTest extends TestCase
{
    use TempDirectory;

    protected function tearDown(): void
    {
        $this->cleanupTemporaryDirectory();
    }

    public function testBuildsEveryPageAndReportsSuccess(): void
    {
        $this->writeTemplates();
        $this->write('pages/index.php', "<?php\n\nreturn ['title' => 'Home'];\n");
        $this->write('pages/about.php', "<?php\n\nreturn ['title' => 'About'];\n");

        $report = $this->generator()->build();

        self::assertFalse($report->hasFailures());
        self::assertSame(2, $report->pageCount);
        self::assertSame(['/', '/about/'], $report->written);
        self::assertSame(2, $report->forkCount);
        self::assertGreaterThan(0.0, $report->seconds);

        self::assertStringContainsString('<h1>Home</h1>', $this->read('build/index.html'));
        self::assertStringContainsString('<h1>About</h1>', $this->read('build/about/index.html'));
    }

    public function testBrokenTemplateFailsOnlyItsOwnFork(): void
    {
        $this->writeTemplates();
        $this->write('templates/broken.php', "<?php\n\nthrow new RuntimeException('boom');\n");
        $this->write('pages/index.php', "<?php\n\nreturn ['title' => 'Home'];\n");
        $this->write('pages/broken.php', "<?php\n\nreturn ['title' => 'Broken', 'template' => 'broken'];\n");

        $report = $this->generator()->build();

        self::assertTrue($report->hasFailures());
        self::assertSame(['/'], $report->written);
        self::assertArrayHasKey('/broken/', $report->failures);
        self::assertSame('boom', $report->failures['/broken/']->getMessage());
        self::assertSame($this->path('pages/broken.php'), $report->sources['/broken/']);
        self::assertSame($this->path('pages/index.php'), $report->sources['/']);
        self::assertStringContainsString('failed /broken/ (', $report->summary());
        self::assertStringContainsString($this->path('pages/broken.php'), $report->summary());
        self::assertStringContainsString('boom', $report->summary());

        self::assertFileExists($this->path('build/index.html'));
        self::assertFileDoesNotExist($this->path('build/broken/index.html'));
    }

    public function testCleanRemovesStaleOutput(): void
    {
        $this->writeTemplates();
        $this->write('pages/index.php', "<?php\n\nreturn ['title' => 'Home'];\n");
        $this->write('build/stale/leftover.html', 'old');

        $this->generator()->build(clean: true);

        self::assertFileDoesNotExist($this->path('build/stale/leftover.html'));
        self::assertFileExists($this->path('build/index.html'));
    }

    public function testEmptySiteThrows(): void
    {
        $this->writeTemplates();
        mkdir($this->path('pages'), 0777, true);

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('No pages found');

        $this->generator()->build();
    }

    public function testRefusesToCleanWorkingDirectory(): void
    {
        $this->writeTemplates();
        $this->write('pages/index.php', "<?php\n\nreturn ['title' => 'Home'];\n");

        $config = new SiteConfig(
            contentDir: $this->path('pages'),
            templatesDir: $this->path('templates'),
            outputDir: $this->temporaryDirectory(),
            routesFile: $this->path('routes.yaml'),
        );

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Refusing to clean');

        (new SiteGenerator($config))->build(clean: true);
    }

    private function generator(): SiteGenerator
    {
        return new SiteGenerator(new SiteConfig(
            contentDir: $this->path('pages'),
            templatesDir: $this->path('templates'),
            outputDir: $this->path('build'),
            routesFile: $this->path('routes.yaml'),
        ));
    }

    private function writeTemplates(): void
    {
        $this->write('templates/layout.php', <<<'PHP'
            <?php
            /** @var string $content */
            ?>
            <html><body><?= $content ?></body></html>
            PHP);

        $this->write('templates/page.php', <<<'PHP'
            <?php
            /** @var ForkGen\Content\Page $page */
            ?>
            <h1><?= $page->title ?></h1>
            PHP);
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
