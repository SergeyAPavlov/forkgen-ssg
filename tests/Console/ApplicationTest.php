<?php

declare(strict_types=1);

namespace ForkGen\Tests\Console;

use ForkGen\Console\Application;
use ForkGen\Tests\Support\TempDirectory;
use PHPUnit\Framework\TestCase;

/**
 * CLI of docs/spec.md, section 13: commands, options, the report on stdout, errors on
 * stderr and exit codes 0/1/2.
 */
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
        self::assertStringContainsString('Built 2 of 2 page(s)', $stdout);
        self::assertStringContainsString('(forks: 2)', $stdout);
        self::assertSame('', $stderr);
        self::assertFileExists($this->path('build/index.html'));
        self::assertFileExists($this->path('build/about/index.html'));
    }

    public function testBuildWithCleanRemovesStaleOutput(): void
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
        self::assertStringContainsString(
            'failed /broken/ block #2 "body" (content/broken/body.md): Undefined field "body"',
            $stdout
        );
        self::assertFileDoesNotExist($this->path('build/broken/index.html'));
    }

    public function testNowOptionMakesTheBuildReproducible(): void
    {
        $config = $this->writeSite();

        [$exitCode] = $this->runApplication([
            'forkgen', 'build', '--config=' . $config, '--now=2026-01-01T00:00:00+03:00',
        ]);

        self::assertSame(0, $exitCode);
        self::assertStringContainsString(
            '2025-12-31T21:00:00Z',
            (string) file_get_contents($this->path('build/index.html'))
        );
    }

    public function testInvalidNowReturnsTwo(): void
    {
        [$exitCode, , $stderr] = $this->runApplication(['forkgen', 'build', '--now=yesterday']);

        self::assertSame(2, $exitCode);
        self::assertStringContainsString('Invalid --now value "yesterday"', $stderr);
    }

    public function testMissingConfigReturnsOne(): void
    {
        [$exitCode, , $stderr] = $this->runApplication(['forkgen', 'build', '--config=' . $this->path('missing.php')]);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('was not found', $stderr);
    }

    public function testValidationErrorReturnsOne(): void
    {
        $config = $this->writeSite();
        $this->write('routes.yaml', "routes: []\n");

        [$exitCode, , $stderr] = $this->runApplication(['forkgen', 'build', '--config=' . $config]);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('requires a non-empty list "routes"', $stderr);
        self::assertDirectoryDoesNotExist($this->path('build'));
    }

    public function testUnknownOptionReturnsTwo(): void
    {
        [$exitCode, , $stderr] = $this->runApplication(['forkgen', 'build', '--verbose']);

        self::assertSame(2, $exitCode);
        self::assertStringContainsString('Unknown option "--verbose"', $stderr);
    }

    public function testFlagWithAValueReturnsTwo(): void
    {
        [$exitCode, , $stderr] = $this->runApplication(['forkgen', 'build', '--clean=yes']);

        self::assertSame(2, $exitCode);
        self::assertStringContainsString('Option "--clean" does not take a value', $stderr);
    }

    public function testOptionWithoutAValueReturnsTwo(): void
    {
        [$exitCode, , $stderr] = $this->runApplication(['forkgen', 'build', '--config']);

        self::assertSame(2, $exitCode);
        self::assertStringContainsString('Option "--config" requires a value', $stderr);
    }

    public function testUnknownCommandReturnsTwo(): void
    {
        [$exitCode, $stdout, $stderr] = $this->runApplication(['forkgen', 'publish']);

        self::assertSame(2, $exitCode);
        self::assertStringContainsString('unknown command "publish"', $stderr);
        self::assertStringContainsString('Usage:', $stdout);
    }

    public function testServeRejectsCleanAndForeignOptions(): void
    {
        [$exitCode, , $stderr] = $this->runApplication(['forkgen', 'serve', '--clean']);

        self::assertSame(2, $exitCode);
        self::assertStringContainsString('Unknown option "--clean"', $stderr);

        [$exitCode, , $stderr] = $this->runApplication(['forkgen', 'build', '--port=8000']);

        self::assertSame(2, $exitCode);
        self::assertStringContainsString('Unknown option "--port"', $stderr);
    }

    /**
     * Port of the development server (docs/spec.md, section 23.1): an integer from 1 to
     * 65535, anything else is a CLI error and never reaches the server.
     */
    public function testInvalidPortReturnsTwo(): void
    {
        foreach (['abc', '0', '65536', '80.5'] as $value) {
            [$exitCode, , $stderr] = $this->runApplication(['forkgen', 'serve', '--port=' . $value]);

            self::assertSame(2, $exitCode, $value);
            self::assertStringContainsString(
                sprintf('Invalid --port value "%s", expected an integer from 1 to 65535.', $value),
                $stderr
            );
        }
    }

    public function testServeWithoutAValidConfigReturnsOne(): void
    {
        [$exitCode, , $stderr] = $this->runApplication([
            'forkgen', 'serve', '--config=' . $this->path('missing.php'),
        ]);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('was not found', $stderr);
    }

    public function testHelpReturnsZero(): void
    {
        [$exitCode, $stdout] = $this->runApplication(['forkgen', 'help']);

        self::assertSame(0, $exitCode);
        self::assertStringContainsString('forkgen build', $stdout);
        self::assertStringContainsString('forkgen serve', $stdout);
        self::assertStringContainsString('--now=ISO-8601', $stdout);
        self::assertStringContainsString('--port=8000', $stdout);
        self::assertStringContainsString('--version', $stdout);
        self::assertStringContainsString('--output-dir=DIR', $stdout);
        self::assertStringContainsString('--base-path=PATH', $stdout);
        self::assertStringContainsString('--url-style=STYLE', $stdout);
        self::assertStringContainsString('--no-incremental', $stdout);
    }

    public function testVersionReturnsZero(): void
    {
        [$exitCode, $stdout] = $this->runApplication(['forkgen', '--version']);

        self::assertSame(0, $exitCode);
        // the version itself is checked against composer.json by testVersionMatchesComposerJson
        self::assertSame('forkgen ' . Application::VERSION . PHP_EOL, $stdout);
    }


    public function testVersionMatchesComposerJson(): void
    {
        $file = dirname(__DIR__, 2) . '/composer.json';
        $composer = json_decode((string) file_get_contents($file), true);

        self::assertIsArray($composer, 'composer.json must be valid JSON');
        self::assertArrayHasKey('version', $composer);
        self::assertSame($composer['version'], Application::VERSION);
    }

    /**
     * Composer resolves the lock file for the running PHP, so without "config.platform" the
     * committed lock can pick a package that needs a newer PHP than "require" promises
     * (docs/spec.md, section 14).
     */
    public function testComposerPlatformPinsTheLowestSupportedPhp(): void
    {
        $file = dirname(__DIR__, 2) . '/composer.json';
        $composer = json_decode((string) file_get_contents($file), true);

        self::assertIsArray($composer, 'composer.json must be valid JSON');

        $required = $composer['require']['php'] ?? null;
        self::assertIsString($required);
        self::assertMatchesRegularExpression('/^>=\d+\.\d+$/', $required);

        self::assertSame(
            substr($required, 2) . '.0',
            $composer['config']['platform']['php'] ?? null,
            'config.platform.php must pin the lowest supported PHP so that composer.lock stays installable',
        );
    }

    public function testOutputDirOptionReplacesTheConfigDirectory(): void
    {
        $config = $this->writeSite();

        [$exitCode, $stdout, $stderr] = $this->runApplication([
            'forkgen', 'build', '--config=' . $config, '--output-dir=' . $this->path('alt-build'),
        ]);

        self::assertSame(0, $exitCode, $stderr);
        self::assertStringContainsString('Built 2 of 2 page(s)', $stdout);
        self::assertFileExists($this->path('alt-build/index.html'));
        self::assertFileDoesNotExist($this->path('build/index.html'));
    }

    /**
     * "--output-dir" is relative to the current directory, while a path in the config file is
     * relative to that file (docs/spec.md, sections 2 and 13).
     */
    public function testOutputDirOptionIsRelativeToTheCurrentDirectory(): void
    {
        $config = $this->writeSite();
        $workingDirectory = (string) getcwd();

        chdir($this->temporaryDirectory());

        try {
            [$exitCode, , $stderr] = $this->runApplication([
                'forkgen', 'build', '--config=' . $config, '--output-dir=alt',
            ]);
        } finally {
            chdir($workingDirectory);
        }

        self::assertSame(0, $exitCode, $stderr);
        self::assertFileExists($this->path('alt/index.html'));
        self::assertFileDoesNotExist($this->path('build/index.html'));
    }

    public function testBasePathOptionIsRejectedWhenTheConfigCannotUseIt(): void
    {
        $config = $this->writeSite(urlStyle: 'relative');

        [$exitCode, , $stderr] = $this->runApplication([
            'forkgen', 'build', '--config=' . $config, '--base-path=/docs/',
        ]);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('"base_path" requires "url_style: absolute"', $stderr);
    }

    public function testUrlStyleOptionIsRejectedWhenTheConfigCannotUseIt(): void
    {
        $config = $this->writeSite();

        [$exitCode, , $stderr] = $this->runApplication([
            'forkgen', 'build', '--config=' . $config, '--url-style=file', '--base-path=/docs/',
        ]);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('"base_path" requires "url_style: absolute"', $stderr);
    }

    /**
     * A broken CLI value is a CLI error (exit code 2): it never reaches the config, whose
     * messages speak of keys rather than options.
     */
    public function testInvalidOverrideValuesReturnTwo(): void
    {
        $config = $this->writeSite();

        [$exitCode, , $stderr] = $this->runApplication([
            'forkgen', 'build', '--config=' . $config, '--base-path=/a//b/',
        ]);

        self::assertSame(2, $exitCode);
        self::assertStringContainsString('Invalid --base-path value "/a//b/": "//" is not allowed.', $stderr);

        [$exitCode, , $stderr] = $this->runApplication([
            'forkgen', 'build', '--config=' . $config, '--base-path=/My-Site/',
        ]);

        self::assertSame(2, $exitCode);
        self::assertStringContainsString('Invalid --base-path value "/My-Site/"', $stderr);

        [$exitCode, , $stderr] = $this->runApplication([
            'forkgen', 'build', '--config=' . $config, '--url-style=deep',
        ]);

        self::assertSame(2, $exitCode);
        self::assertStringContainsString(
            'Invalid --url-style value "deep", expected absolute, relative or file.',
            $stderr
        );
    }

    public function testServeRejectsBuildOnlyOverrides(): void
    {
        [$exitCode, , $stderr] = $this->runApplication(['forkgen', 'serve', '--base-path=/docs/']);

        self::assertSame(2, $exitCode);
        self::assertStringContainsString('Unknown option "--base-path"', $stderr);

        [$exitCode, , $stderr] = $this->runApplication(['forkgen', 'serve', '--no-incremental']);

        self::assertSame(2, $exitCode);
        self::assertStringContainsString('Unknown option "--no-incremental"', $stderr);
    }

    /**
     * "--no-incremental" rebuilds every page but keeps the cache file: the next build without
     * the flag still finds its entries (docs/spec.md, sections 13 and 19.3).
     */
    public function testNoIncrementalFlagKeepsTheCacheButRebuildsEveryPage(): void
    {
        $config = $this->writeSite(incremental: true);

        [$exitCode, $firstBuild, $stderr] = $this->runApplication(['forkgen', 'build', '--config=' . $config]);

        self::assertSame(0, $exitCode, $stderr);
        self::assertFileExists($this->path('var/cache.json'));

        [$exitCode, $stdout, $stderr] = $this->runApplication([
            'forkgen', 'build', '--config=' . $config, '--no-incremental',
        ]);

        self::assertSame(0, $exitCode, $stderr);
        self::assertStringContainsString('Built 2 of 2 page(s)', $stdout);
        self::assertStringNotContainsString('reused', $stdout);
        self::assertFileExists($this->path('var/cache.json'));
        self::assertStringContainsString('reused', $firstBuild);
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

    private function writeSite(
        bool $broken = false,
        bool $incremental = false,
        ?string $urlStyle = null,
    ): string
    {
        $this->write('templates/page.html', <<<'HTML'
            <h1>{{ title|text }}</h1>
            HTML);

        $this->write('templates/now.html', <<<'HTML'
            {{ now }}
            HTML);

        $this->write('routes.yaml', <<<'YAML'
            routes:
              - path: /**
                blocks:
                  - { name: title }
                  - { name: body }
                  - { name: stamp, template: now }
            YAML);

        $this->write('content/title.md', "# Home\n");
        $this->write('content/body.md', "Welcome\n");
        $this->write('content/about/title.md', "# About\n");
        $this->write('content/about/body.md', "About us\n");

        if ($broken) {
            $this->write('content/broken/title.md', "# Broken\n");
        }

        $lines = [
            "    'content_dir' => 'content',",
            "    'templates_dir' => 'templates',",
            "    'output_dir' => 'build',",
        ];

        if ($incremental) {
            $lines[] = "    'incremental' => true,";
        }

        if ($urlStyle !== null) {
            $lines[] = sprintf("    'url_style' => '%s',", $urlStyle);
        }

        return $this->write('config.php', "<?php\n\nreturn [\n" . implode("\n", $lines) . "\n];\n");
    }

    private function path(string $relative): string
    {
        return $this->temporaryDirectory() . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
    }
}
