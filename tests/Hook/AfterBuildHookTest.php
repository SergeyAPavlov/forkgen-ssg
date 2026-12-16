<?php

declare(strict_types=1);

namespace ForkGen\Tests\Hook;

use ForkGen\Config\SiteConfig;
use ForkGen\Exceptions\ForkGenException;
use ForkGen\Generate\SiteGenerator;
use ForkGen\Tests\Support\TempDirectory;
use PHPUnit\Framework\TestCase;

/**
 * The "after_build" hook of docs/spec.md, section 36.6: it runs once after the assets, only
 * when no page failed, also when every page was reused; a failure is an error of the build
 * and nothing is rolled back.
 */
final class AfterBuildHookTest extends TestCase
{
    use TempDirectory;

    protected function tearDown(): void
    {
        $this->cleanupTemporaryDirectory();
    }

    /**
     * The hook runs after copyAssets(): the page files and the assets are already in
     * output_dir, and the config tells where the output is.
     */
    public function testAfterBuildRunsAfterTheAssetsAndReceivesTheConfig(): void
    {
        $this->writeSite(
            "file_put_contents(\$config->outputDir . '/after.txt', (is_file(\$config->outputDir . '/static/site.css') ? 'assets' : 'no-assets') . ' ' . (is_file(\$config->outputDir . '/index.html') ? 'page' : 'no-page'));",
            ['content/title.md' => "# Home\n", 'content/body.md' => "Home\n"],
            ['site.css' => 'body{}'],
        );

        $report = $this->generator()->build();

        self::assertFalse($report->hasFailures());
        self::assertSame('assets page', $this->read('build/after.txt'));
        self::assertFileExists($this->path('build/static/site.css'));
    }

    public function testAfterBuildIsSkippedWhenAPageFails(): void
    {
        $this->writeSite(
            "file_put_contents(\$config->outputDir . '/after.txt', 'ran');",
            [
                'content/title.md' => "# Home\n",
                'content/body.md' => "Home\n",
                'content/broken/title.md' => "# Broken\n",
            ],
        );

        $report = $this->generator()->build();

        self::assertTrue($report->hasFailures());
        self::assertArrayHasKey('/broken/', $report->failures);
        self::assertFileExists($this->path('build/index.html'));
        self::assertFileDoesNotExist($this->path('build/after.txt'));
    }

    /**
     * Pages taken from the cache count as built: every rebuild of "serve" calls the hook, so
     * a counter in the hook's output grows while nothing is rendered again (section 23.3).
     */
    public function testAfterBuildRunsWhenEveryPageIsReused(): void
    {
        $this->writeSite(
            "\$file = \$config->outputDir . '/after.txt'; \$runs = is_file(\$file) ? (int) trim((string) file_get_contents(\$file)) : 0; file_put_contents(\$file, (string) (\$runs + 1));",
            ['content/title.md' => "# Home\n", 'content/body.md' => "Home\n"],
            [],
            true,
        );

        $first = $this->generator()->build();

        self::assertSame(['/'], $first->written);
        self::assertSame('1', $this->read('build/after.txt'));

        $second = $this->generator()->build();

        self::assertSame([], $second->written);
        self::assertSame(1, $second->reused);
        self::assertSame('2', $this->read('build/after.txt'));
    }

    public function testAfterBuildFailureIsABuildErrorAndNothingIsRolledBack(): void
    {
        $this->writeSite(
            "throw new RuntimeException('boom');",
            ['content/title.md' => "# Home\n", 'content/body.md' => "Home\n"],
            [],
            true,
        );

        try {
            $this->generator()->build();
            self::fail('The build must report the failure of the after_build hook.');
        } catch (ForkGenException $error) {
            self::assertSame('Hook "after_build" failed: boom', $error->getMessage());
        }

        self::assertFileExists($this->path('build/index.html'));
        self::assertFileExists($this->path('site/var/cache.json'));
    }

    /**
     * "after_build" writes nothing into a page, so it has no fingerprint line (section 36.7):
     * editing the hook leaves every page reused and the next build runs the new hook.
     */
    public function testEditingAfterBuildLeavesPagesReusedAndRunsTheNewHook(): void
    {
        $files = ['content/title.md' => "# Home\n", 'content/body.md' => "Home\n"];
        $this->writeSite("file_put_contents(\$config->outputDir . '/after.txt', 'v1');", $files, [], true);
        $this->generator()->build();

        self::assertSame('v1', $this->read('build/after.txt'));

        $this->writeSite("file_put_contents(\$config->outputDir . '/after.txt', 'v2');", $files, [], true);

        $report = $this->generator()->build();

        self::assertSame([], $report->written);
        self::assertSame(1, $report->reused);
        self::assertSame('v2', $this->read('build/after.txt'));
    }

    /**
     * Site of the after_build tests: one page "/", a template with a title and a body, the
     * "after_build" hook whose body is $body (it may use $config and $logger).
     *
     * @param array<string, string> $files  files relative to the site directory
     * @param array<string, string> $assets files relative to the assets directory
     */
    private function writeSite(
        string $body,
        array $files,
        array $assets = [],
        bool $incremental = false,
    ): void {
        $this->write('site/templates/page.html', "<h1>{{ title|text }}</h1>{{ body }}\n");
        $this->write('site/routes.yaml', <<<'YAML'
            routes:
              - path: /**
                blocks:
                  - { name: hero, template: page }
            YAML);

        foreach ($files as $relative => $contents) {
            $this->write('site/' . $relative, $contents);
        }

        foreach ($assets as $relative => $contents) {
            $this->write('site/static/' . $relative, $contents);
        }

        $hook = <<<PHP
            <?php

            declare(strict_types=1);

            use ForkGen\\Config\\SiteConfig;
            use ForkGen\\Log\\Logger;

            return static function (SiteConfig \$config, Logger \$logger): void {
                {$body}
            };
            PHP;

        $this->write('site/hooks/after-build.php', $hook . "\n");

        $lines = [
            "'content_dir' => __DIR__ . '/content',",
            "'templates_dir' => __DIR__ . '/templates',",
            "'output_dir' => __DIR__ . '/../build',",
            "'incremental' => " . ($incremental ? 'true' : 'false') . ',',
            "'hooks' => ['after_build' => __DIR__ . '/hooks/after-build.php'],",
        ];

        if ($assets !== []) {
            $lines[] = "'assets_dir' => __DIR__ . '/static',";
        }

        $this->write('site/config.php', "<?php\n\nreturn [\n    " . implode("\n    ", $lines) . "\n];\n");
    }

    private function generator(): SiteGenerator
    {
        return new SiteGenerator(SiteConfig::fromFile($this->path('site/config.php')));
    }

    private function read(string $relative): string
    {
        return (string) file_get_contents($this->path($relative));
    }

    private function path(string $relative): string
    {
        return $this->temporaryDirectory() . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
    }
}
