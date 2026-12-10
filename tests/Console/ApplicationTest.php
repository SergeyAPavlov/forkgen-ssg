<?php

declare(strict_types=1);

namespace ForkGen\Tests\Console;

use ForkGen\Console\Application;
use ForkGen\Tests\Support\TempDirectory;
use PHPUnit\Framework\TestCase;

final class ApplicationTest extends TestCase
{
    use TempDirectory;

    protected function tearDown(): void
    {
        $this->cleanupTemporaryDirectory();
    }

    public function testBuildCommandWritesSummaryAndReturnsZero(): void
    {
        $config = $this->writeSite();

        [$exitCode, $stdout, $stderr] = $this->runApplication(['forkgen', 'build', '--config=' . $config]);

        self::assertSame(0, $exitCode, $stderr);
        self::assertStringContainsString('Built 1 of 1 page(s)', $stdout);
        self::assertSame('', $stderr);
        self::assertFileExists($this->path('build/index.html'));
    }

    public function testBuildWithCleanOptionRemovesStaleOutput(): void
    {
        $config = $this->writeSite();
        $this->write('build/stale.html', 'old');

        [$exitCode] = $this->runApplication(['forkgen', 'build', '--config=' . $config, '--clean']);

        self::assertSame(0, $exitCode);
        self::assertFileDoesNotExist($this->path('build/stale.html'));
    }

    public function testFailedPageReturnsOneAndReportsFailure(): void
    {
        $config = $this->writeSite(broken: true);

        [$exitCode, $stdout] = $this->runApplication(['forkgen', 'build', '--config=' . $config]);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('failed /broken/', $stdout);
        self::assertStringContainsString('boom', $stdout);
    }

    public function testMissingConfigReturnsOne(): void
    {
        [$exitCode, , $stderr] = $this->runApplication(['forkgen', 'build', '--config=' . $this->path('missing.php')]);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('was not found', $stderr);
    }

    public function testUnknownOptionReturnsTwo(): void
    {
        [$exitCode, , $stderr] = $this->runApplication(['forkgen', 'build', '--verbose']);

        self::assertSame(2, $exitCode);
        self::assertStringContainsString('Unknown option "--verbose"', $stderr);
    }

    public function testUnknownCommandReturnsTwo(): void
    {
        [$exitCode, $stdout, $stderr] = $this->runApplication(['forkgen', 'serve']);

        self::assertSame(2, $exitCode);
        self::assertStringContainsString('unknown command "serve"', $stderr);
        self::assertStringContainsString('Usage:', $stdout);
    }

    public function testHelpReturnsZero(): void
    {
        [$exitCode, $stdout] = $this->runApplication(['forkgen', 'help']);

        self::assertSame(0, $exitCode);
        self::assertStringContainsString('forkgen build', $stdout);
        self::assertStringContainsString('--version', $stdout);
    }

    public function testVersionReturnsZero(): void
    {
        [$exitCode, $stdout] = $this->runApplication(['forkgen', '--version']);

        self::assertSame(0, $exitCode);
        self::assertStringContainsString(Application::VERSION, $stdout);
    }

    /**
     * @return array{int, string, string} exit code, stdout, stderr
     */
    private function runApplication(array $arguments): array
    {
        $stdout = fopen('php://memory', 'w+');
        $stderr = fopen('php://memory', 'w+');

        self::assertIsResource($stdout);
        self::assertIsResource($stderr);

        $exitCode = (new Application())->run($arguments, $stdout, $stderr);

        rewind($stdout);
        rewind($stderr);

        return [$exitCode, (string) stream_get_contents($stdout), (string) stream_get_contents($stderr)];
    }

    private function writeSite(bool $broken = false): string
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

        $this->write('pages/index.php', "<?php\n\nreturn ['title' => 'Home'];\n");

        if ($broken) {
            $this->write('templates/broken.php', "<?php\n\nthrow new RuntimeException('boom');\n");
            $this->write('pages/broken.php', "<?php\n\nreturn ['title' => 'Broken', 'template' => 'broken'];\n");
        }

        return $this->write('config.php', <<<'PHP'
            <?php

            return [
                'title' => 'Demo',
                'pages_dir' => 'pages',
                'templates_dir' => 'templates',
                'output_dir' => 'build',
            ];
            PHP);
    }

    private function path(string $relative): string
    {
        return $this->temporaryDirectory() . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
    }
}
