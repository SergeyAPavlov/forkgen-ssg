<?php

declare(strict_types=1);

namespace ForkGen\Tests\Console;

use ForkGen\Console\Application;
use ForkGen\Tests\Support\TempDirectory;
use PHPUnit\Framework\TestCase;

/**
 * CLI of docs/spec.md, sections 13 and 31: commands, options, the report on stderr (stdout
 * carries only "help" and "--version"), the "--log" threshold, and exit codes 0/1/2.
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
        self::assertSame('', $stdout);
        self::assertStringContainsString('Built 2 of 2 page(s)', $stderr);
        self::assertStringContainsString('(forks: 2)', $stderr);
        self::assertStringContainsString(
            'written:' . PHP_EOL . '  / (content)' . PHP_EOL . '  /about/ (content/about)',
            $stderr,
        );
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

        [$exitCode, $stdout, $stderr] = $this->runApplication(['forkgen', 'build', '--config=' . $config]);

        self::assertSame(1, $exitCode);
        self::assertSame('', $stdout);
        self::assertStringContainsString(
            'forkgen: failed /broken/ block #2 "body" (content/broken/body.md): Undefined field "body"',
            $stderr,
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
            (string) file_get_contents($this->path('build/index.html')),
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
        [$exitCode, , $stderr] = $this->runApplication(['forkgen', 'build', '--silent']);

        self::assertSame(2, $exitCode);
        self::assertStringContainsString('Unknown option "--silent"', $stderr);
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
                $stderr,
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
        self::assertStringContainsString('forkgen mockups', $stdout);
        self::assertStringContainsString('--mockups-dir=DIR', $stdout);
        self::assertStringContainsString('--check', $stdout);
        self::assertStringContainsString('--dry-run', $stdout);
        self::assertStringContainsString('--force', $stdout);
        self::assertStringContainsString('--log=LEVEL', $stdout);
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
        self::assertSame('', $stdout);
        self::assertStringContainsString('Built 2 of 2 page(s)', $stderr);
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
            $stderr,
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

        [$exitCode, $stdout, $firstBuild] = $this->runApplication(['forkgen', 'build', '--config=' . $config]);

        self::assertSame(0, $exitCode, $firstBuild);
        self::assertSame('', $stdout);
        self::assertFileExists($this->path('var/cache.json'));

        [$exitCode, $stdout, $stderr] = $this->runApplication([
            'forkgen', 'build', '--config=' . $config, '--no-incremental',
        ]);

        self::assertSame(0, $exitCode, $stderr);
        self::assertSame('', $stdout);
        self::assertStringContainsString('Built 2 of 2 page(s)', $stderr);
        self::assertStringNotContainsString('reused', $stderr);
        self::assertFileExists($this->path('var/cache.json'));
        self::assertStringContainsString('reused', $firstBuild);
    }

    /**
     * The mockups command of docs/spec.md, section 29.6: compiles the regions into the
     * templates directory, reports the counts on stdout and returns 0.
     */
    public function testMockupsCommandCompilesAndReports(): void
    {
        $config = $this->writeMockupSite();

        [$exitCode, $stdout, $stderr] = $this->runApplication(['forkgen', 'mockups', '--config=' . $config]);

        self::assertSame(0, $exitCode, $stderr);
        self::assertSame('', $stdout);
        self::assertStringContainsString(
            'Compiled 2 region(s) from 1 mockup(s) into "' . $this->path('templates') . '" '
                . '(created: 2, updated: 0, unchanged: 0).',
            $stderr,
        );
        self::assertStringContainsString(
            'created:' . PHP_EOL
                . '  ' . $this->path('templates/home/hero.html') . PHP_EOL
                . '  ' . $this->path('templates/home/posts.html'),
            $stderr,
        );
        self::assertSame("<h1>{{ title|text }}</h1>\n", (string) file_get_contents($this->path('templates/home/hero.html')));
        self::assertSame("<p>{{ body }}</p>\n", (string) file_get_contents($this->path('templates/home/posts.html')));
    }

    public function testMockupsCheckReportsDriftAndReturnsOne(): void
    {
        $config = $this->writeMockupSite();
        $this->runApplication(['forkgen', 'mockups', '--config=' . $config]);
        $this->write('templates/home/hero.html', "hand-edited\n");

        [$exitCode, $stdout, $stderr] = $this->runApplication([
            'forkgen', 'mockups', '--config=' . $config, '--check',
        ]);

        self::assertSame(1, $exitCode, $stderr);
        self::assertSame('', $stdout);
        self::assertStringContainsString('1 difference(s).', $stderr);
        self::assertStringContainsString(
            sprintf(
                'forkgen: differs "%s" (region "hero" of "%s")',
                $this->path('templates/home/hero.html'),
                $this->path('mockups/home.html'),
            ),
            $stderr,
        );
    }

    public function testMockupsCheckWithoutDriftReturnsZero(): void
    {
        $config = $this->writeMockupSite();
        $this->runApplication(['forkgen', 'mockups', '--config=' . $config]);

        [$exitCode, $stdout, $stderr] = $this->runApplication([
            'forkgen', 'mockups', '--config=' . $config, '--check',
        ]);

        self::assertSame(0, $exitCode, $stderr);
        self::assertSame('', $stdout);
        self::assertStringContainsString('no differences.', $stderr);
    }

    public function testMockupsDryRunPrintsThePlanAndWritesNothing(): void
    {
        $config = $this->writeMockupSite();

        [$exitCode, $stdout, $stderr] = $this->runApplication([
            'forkgen', 'mockups', '--config=' . $config, '--dry-run',
        ]);

        self::assertSame(0, $exitCode);
        self::assertSame('', $stdout);
        self::assertStringContainsString('Would compile 2 region(s) from 1 mockup(s)', $stderr);
        self::assertFileDoesNotExist($this->path('templates/home/hero.html'));
    }

    public function testMockupsRejectsCheckAndDryRunTogether(): void
    {
        $config = $this->writeMockupSite();

        [$exitCode, , $stderr] = $this->runApplication([
            'forkgen', 'mockups', '--config=' . $config, '--check', '--dry-run',
        ]);

        self::assertSame(2, $exitCode);
        self::assertStringContainsString('"--check" and "--dry-run" cannot be used together', $stderr);
    }

    public function testMockupsWithoutConfiguredDirectoryReturnsTwo(): void
    {
        $config = $this->writeSite();
        $this->write('mockups/home.html', "<!-- #region hero -->\n<h1>A</h1>\n<!-- #endregion hero -->\n");

        [$exitCode, , $stderr] = $this->runApplication(['forkgen', 'mockups', '--config=' . $config]);

        self::assertSame(2, $exitCode);
        self::assertStringContainsString(
            'Mockups directory is not configured: set "mockups_dir" in the config or pass --mockups-dir.',
            $stderr,
        );
    }

    public function testMockupsWithMissingDirectoryReturnsOne(): void
    {
        $config = $this->writeMockupSite(createDirectory: false);

        [$exitCode, , $stderr] = $this->runApplication(['forkgen', 'mockups', '--config=' . $config]);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString(
            'Mockups directory "' . $this->path('mockups') . '" does not exist.',
            $stderr,
        );
    }

    public function testMockupsDirOptionOverridesTheConfig(): void
    {
        $config = $this->writeSite();
        $this->write('drafts/home.html', "<!-- #region hero -->\n<h1>A</h1>\n<!-- #endregion hero -->\n");

        [$exitCode, $stdout, $stderr] = $this->runApplication([
            'forkgen', 'mockups', '--config=' . $config, '--mockups-dir=' . $this->path('drafts'),
        ]);

        self::assertSame(0, $exitCode, $stderr);
        self::assertSame('', $stdout);
        self::assertStringContainsString('Compiled 1 region(s) from 1 mockup(s)', $stderr);
        self::assertSame("<h1>A</h1>\n", (string) file_get_contents($this->path('templates/home/hero.html')));
    }

    public function testMockupsRejectsOptionsOfOtherCommands(): void
    {
        $config = $this->writeMockupSite();

        [$exitCode, , $stderr] = $this->runApplication([
            'forkgen', 'mockups', '--config=' . $config, '--clean',
        ]);

        self::assertSame(2, $exitCode);
        self::assertStringContainsString('Unknown option "--clean"', $stderr);
    }

    public function testMockupsMarkupErrorReturnsOneAndWritesNothing(): void
    {
        $config = $this->writeMockupSite();
        $this->write('mockups/home.html', "<!-- #region hero -->\n<h1>A</h1>\n");

        [$exitCode, $stdout, $stderr] = $this->runApplication(['forkgen', 'mockups', '--config=' . $config]);

        self::assertSame(1, $exitCode);
        self::assertSame('', $stdout);
        self::assertStringContainsString('forkgen: Unclosed region "hero"', $stderr);
        self::assertFileDoesNotExist($this->path('templates/home/hero.html'));
    }

    /**
     * The threshold of section 31.2: the default "report" hides the "skipped:" block of an
     * incremental rebuild, "--log=info" brings it back, "--log=short" leaves one line and
     * "--log=debug" shows the debug records of the run.
     */
    public function testTheLogOptionSetsTheThresholdOfTheStream(): void
    {
        $config = $this->writeCacheableSite();
        $this->runApplication(['forkgen', 'build', '--config=' . $config]);

        [$exitCode, $stdout, $stderr] = $this->runApplication(['forkgen', 'build', '--config=' . $config]);

        self::assertSame(0, $exitCode, $stderr);
        self::assertSame('', $stdout);
        self::assertStringContainsString('Built 0 of 2 page(s) in ', $stderr);
        self::assertStringContainsString('reused: 2)', $stderr);
        self::assertStringNotContainsString('(unchanged)', $stderr);
        self::assertStringNotContainsString('skipped:', $stderr);

        [, , $info] = $this->runApplication(['forkgen', 'build', '--config=' . $config, '--log=info']);

        self::assertStringContainsString('skipped:' . PHP_EOL . '  / (unchanged)', $info);

        [, , $short] = $this->runApplication(['forkgen', 'build', '--config=' . $config, '--log=short']);

        self::assertStringStartsWith('Built 0 of 2 page(s) in ', $short);
        self::assertStringEndsWith('(forks: 0, reused: 2).' . PHP_EOL, $short);
        self::assertSame(1, substr_count($short, PHP_EOL), 'a "short" run prints one line');

        [, , $debug] = $this->runApplication(['forkgen', 'build', '--config=' . $config, '--log=debug']);

        self::assertStringContainsString('options: config=' . $config . ', log=debug', $debug);
        self::assertStringContainsString('config: read "' . $config . '"', $debug);
        self::assertStringContainsString('page /: unchanged, reused', $debug);
    }

    public function testInvalidLogValueReturnsTwoBeforeTheConfigIsRead(): void
    {
        [$exitCode, , $stderr] = $this->runApplication([
            'forkgen', 'build', '--log=verbos', '--config=' . $this->path('missing.php'),
        ]);

        self::assertSame(2, $exitCode);
        self::assertStringContainsString(
            'Invalid --log value "verbos", expected one of: debug, info, report, short, notice, warning, error, fail.',
            $stderr,
        );
    }

    public function testTheLogOptionIsAcceptedByAllThreeCommandsAndRejectsSillyValues(): void
    {
        foreach (['build', 'serve', 'mockups'] as $command) {
            [$exitCode, , $stderr] = $this->runApplication(['forkgen', $command, '--log=verbos']);

            self::assertSame(2, $exitCode, $command);
            self::assertStringContainsString('Invalid --log value "verbos"', $stderr, $command);

            [$exitCode, , $stderr] = $this->runApplication(['forkgen', $command, '--log']);

            self::assertSame(2, $exitCode, $command);
            self::assertStringContainsString('Option "--log" requires a value.', $stderr, $command);
        }
    }

    public function testTheThresholdDoesNotChangeTheExitCode(): void
    {
        $config = $this->writeSite(broken: true);

        [$exitCode, $stdout, $stderr] = $this->runApplication([
            'forkgen', 'build', '--config=' . $config, '--log=fail',
        ]);

        self::assertSame(1, $exitCode);
        self::assertSame('', $stdout);
        self::assertSame('', $stderr);
    }

    public function testTheConfigThresholdIsTheDefaultAndTheOptionOverridesIt(): void
    {
        $config = $this->writeSite(extra: ["    'log' => ['level' => 'short'],"]);

        [$exitCode, , $stderr] = $this->runApplication(['forkgen', 'build', '--config=' . $config]);

        self::assertSame(0, $exitCode, $stderr);
        self::assertStringStartsWith('Built 2 of 2 page(s) in ', $stderr);
        self::assertStringNotContainsString('written:', $stderr);

        [, , $stderr] = $this->runApplication([
            'forkgen', 'build', '--config=' . $config, '--log=report',
        ]);

        self::assertStringContainsString('written:', $stderr);
    }

    public function testTheConfigLogFilesGetTheRecordsOfTheirLevels(): void
    {
        $config = $this->writeSite(extra: [
            "    'log' => [",
            "        'files' => ['var/log/build.log' => ['short', 'error']],",
            '    ],',
        ]);

        [$exitCode, , $stderr] = $this->runApplication(['forkgen', 'build', '--config=' . $config]);

        self::assertSame(0, $exitCode, $stderr);
        self::assertStringStartsWith('Built 2 of 2 page(s) in ', $stderr);

        $file = $this->path('var/log/build.log');

        self::assertFileExists($file);

        $lines = file($file, FILE_IGNORE_NEW_LINES);

        self::assertIsArray($lines);
        self::assertCount(1, $lines);
        self::assertMatchesRegularExpression(
            '#^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2} \[short\] Built 2 of 2 page\(s\) in #',
            $lines[0],
        );
        self::assertStringNotContainsString('written:', $lines[0]);
    }

    public function testALogFileInsideTheOutputDirectoryIsAConfigError(): void
    {
        $config = $this->writeSite(extra: [
            "    'log' => [",
            "        'files' => ['build/build.log' => ['short']],",
            '    ],',
        ]);

        [$exitCode, , $stderr] = $this->runApplication(['forkgen', 'build', '--config=' . $config]);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString(
            sprintf('Log file "%s" must not be inside output_dir.', $this->path('build/build.log')),
            $stderr,
        );
        self::assertDirectoryDoesNotExist($this->path('build'));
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
        array $extra = [],
    ): string {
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

        return $this->write(
            'config.php',
            "<?php\n\nreturn [\n" . implode("\n", [...$lines, ...$extra]) . "\n];\n",
        );
    }

    /**
     * Site whose pages read no build moment, so an incremental build reuses them: the
     * routes of writeSite() without the "now" block, so no page is "uses now".
     */
    private function writeCacheableSite(array $extra = []): string
    {
        mkdir($this->path('templates'), 0777, true);

        $this->write('routes.yaml', <<<'YAML'
            routes:
              - path: /**
                blocks:
                  - { name: title }
                  - { name: body }
            YAML);

        $this->write('content/title.md', "# Home\n");
        $this->write('content/body.md', "Welcome\n");
        $this->write('content/about/title.md', "# About\n");
        $this->write('content/about/body.md', "About us\n");

        return $this->write('config.php', "<?php\n\nreturn [\n" . implode("\n", [
            "    'content_dir' => 'content',",
            "    'templates_dir' => 'templates',",
            "    'output_dir' => 'build',",
            "    'incremental' => true,",
            ...$extra,
        ]) . "\n];\n");
    }

    /**
     * Site with a mockup of two regions: the config of section 29.2 and
     * "mockups/home.html". The templates of the site are the ones of writeSite(), so a
     * compile does not disturb the build.
     */
    private function writeMockupSite(bool $createDirectory = true): string
    {
        $this->writeSite();

        if ($createDirectory) {
            $this->write('mockups/home.html', implode("\n", [
                '<!doctype html>',
                '<!-- #region hero -->',
                '<h1>{{ title|text }}</h1>',
                '<!-- #endregion hero -->',
                '<!-- #region posts -->',
                '<p>{{ body }}</p>',
                '<!-- #endregion posts -->',
            ]));
        }

        return $this->write('config.php', "<?php\n\nreturn [\n"
            . "    'content_dir' => 'content',\n"
            . "    'templates_dir' => 'templates',\n"
            . "    'output_dir' => 'build',\n"
            . "    'mockups_dir' => 'mockups',\n"
            . "];\n");
    }

    private function path(string $relative): string
    {
        return $this->temporaryDirectory() . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
    }
}
