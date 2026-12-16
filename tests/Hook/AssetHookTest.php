<?php

declare(strict_types=1);

namespace ForkGen\Tests\Hook;

use ForkGen\Config\SiteConfig;
use ForkGen\Exceptions\ForkGenException;
use ForkGen\Generate\SiteGenerator;
use ForkGen\Tests\Support\TempDirectory;
use PHPUnit\Framework\TestCase;

/**
 * The "asset" hook of docs/spec.md, section 38: it replaces the copy of every asset of the
 * content tree and of the assets directory, receives the source, the output path, the
 * relative name, the kind and the language of a mirror, and writes whatever the asset
 * becomes; a failure is an error of the build and nothing is rolled back.
 */
final class AssetHookTest extends TestCase
{
    use TempDirectory;

    /**
     * The hook writes "<file>|<kind>|<lang>|<to-ok>|<CONTENT>" into every output file: one
     * line tells what the hook saw and that the bytes are its own, not the source.
     */
    private const REPORT_HOOK = <<<'PHP'
        <?php

        declare(strict_types=1);

        use ForkGen\Hook\Asset;
        use ForkGen\Log\Logger;

        return static function (Asset $asset, Logger $logger): void {
            $to = str_ends_with($asset->to, str_replace('/', DIRECTORY_SEPARATOR, $asset->file)) ? 'to-ok' : 'to-bad';
            $from = is_file($asset->from) ? strtoupper((string) file_get_contents($asset->from)) : 'no-source';
            file_put_contents($asset->to, $asset->file . '|' . $asset->kind . '|' . ($asset->lang ?? '-') . '|' . $to . '|' . $from);
        };
        PHP;

    protected function tearDown(): void
    {
        $this->cleanupTemporaryDirectory();
    }

    public function testAssetHookReplacesTheCopyOfContentAndDirectoryAssets(): void
    {
        $this->writeSite(
            [],
            ['content/about/cover.png' => 'png', 'static/site.css' => 'body{}'],
            self::REPORT_HOOK,
        );

        $report = $this->generator()->build();

        self::assertFalse($report->hasFailures());
        self::assertSame(
            'about/cover.png|content|-|to-ok|PNG',
            $this->read('build/about/cover.png'),
        );
        self::assertSame(
            'static/site.css|assets|-|to-ok|BODY{}',
            $this->read('build/static/site.css'),
        );
    }

    /**
     * A language version mirrors the assets of its directory (section 27.8): the hook is
     * called for the copy under the prefix too, with "lang" set to the code of the version.
     */
    public function testAssetHookSeesTheLanguageOfAMirror(): void
    {
        $this->writeSite(
            ["'languages' => ['ru', 'en'],"],
            [
                'content/about/cover.png' => 'png',
                'content/about/title.en.md' => "# About EN\n",
                'static/site.css' => 'body{}',
            ],
            self::REPORT_HOOK,
        );

        $this->generator()->build();

        self::assertSame('about/cover.png|content|-|to-ok|PNG', $this->read('build/about/cover.png'));
        self::assertSame('en/about/cover.png|content|en|to-ok|PNG', $this->read('build/en/about/cover.png'));
    }

    /**
     * What the hook writes is its own business: an asset it leaves unwritten does not appear
     * in the output, and extra files next to it are fine — a source file the site does not
     * publish, a compressed twin, a thumbnail.
     */
    public function testAssetHookMaySkipAnAssetAndWriteExtraFiles(): void
    {
        $hook = <<<'PHP'
            <?php

            declare(strict_types=1);

            use ForkGen\Hook\Asset;
            use ForkGen\Log\Logger;

            return static function (Asset $asset, Logger $logger): void {
                if (str_ends_with($asset->file, '.map')) {
                    return;
                }

                copy($asset->from, $asset->to);
                file_put_contents($asset->to . '.gz', 'gz:' . $asset->file);
            };
            PHP;
        $this->writeSite(
            [],
            ['static/site.css' => 'body{}', 'static/site.css.map' => '{}'],
            $hook,
        );

        $report = $this->generator()->build();

        self::assertFalse($report->hasFailures());
        self::assertSame('body{}', $this->read('build/static/site.css'));
        self::assertSame('gz:static/site.css', $this->read('build/static/site.css.gz'));
        self::assertFileDoesNotExist($this->path('build/static/site.css.map'));
    }

    /**
     * A collision with a page is checked before the hook is called: the page owns the file,
     * so the hook never gets a chance to overwrite it.
     */
    public function testCollisionWithAPageIsCheckedBeforeTheHook(): void
    {
        $this->writeSite(
            [],
            ['content/static/title.md' => "# Static\n", 'content/static/body.md' => "Static\n"],
            self::REPORT_HOOK,
        );
        $this->write('site/static/index.html', 'asset');
        $this->write('site/config.php', <<<'PHP'
            <?php

            return [
                'content_dir' => __DIR__ . '/content',
                'templates_dir' => __DIR__ . '/templates',
                'output_dir' => __DIR__ . '/../build',
                'assets_dir' => __DIR__ . '/static',
                'hooks' => ['asset' => __DIR__ . '/hooks/asset.php'],
            ];
            PHP);

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Output collision: "static/index.html" is already written by a page.');

        $this->generator()->build();
    }

    public function testAssetHookFailureIsABuildErrorAndNothingIsRolledBack(): void
    {
        $hook = <<<'PHP'
            <?php

            declare(strict_types=1);

            use ForkGen\Hook\Asset;
            use ForkGen\Log\Logger;

            return static function (Asset $asset, Logger $logger): void {
                if ($asset->file === 'static/site.css') {
                    throw new RuntimeException('boom');
                }

                copy($asset->from, $asset->to);
            };
            PHP;
        $this->writeSite(
            [],
            ['content/about/cover.png' => 'png', 'static/site.css' => 'body{}'],
            $hook,
            incremental: true,
        );

        try {
            $this->generator()->build();
            self::fail('The build must report the failure of the asset hook.');
        } catch (ForkGenException $error) {
            self::assertSame('Hook "asset" failed for "static/site.css": boom', $error->getMessage());
        }

        self::assertFileExists($this->path('build/index.html'));
        self::assertFileExists($this->path('build/about/cover.png'));
        self::assertFileExists($this->path('site/var/cache.json'));
        self::assertFileDoesNotExist($this->path('build/static/site.css'));
    }

    /**
     * The hook writes nothing into a page, so it has no fingerprint line (section 38.6):
     * editing the hook leaves every page reused, while the assets are processed again by the
     * new hook on the same build.
     */
    public function testEditingTheAssetHookLeavesPagesReusedAndProcessesTheAssetsAgain(): void
    {
        $files = ['static/site.css' => 'body{}'];
        $this->writeSite([], $files, self::REPORT_HOOK, incremental: true);
        $this->generator()->build();

        self::assertSame('static/site.css|assets|-|to-ok|BODY{}', $this->read('build/static/site.css'));

        $this->writeSite(
            [],
            $files,
            str_replace(
                'file_put_contents($asset->to, $asset->file',
                "file_put_contents(\$asset->to, 'v2:' . \$asset->file",
                self::REPORT_HOOK,
            ),
            incremental: true,
        );

        $report = $this->generator()->build();

        self::assertSame([], $report->written);
        self::assertSame(2, $report->reused);
        self::assertSame('v2:static/site.css|assets|-|to-ok|BODY{}', $this->read('build/static/site.css'));
    }

    /**
     * Site of the asset tests: two pages (/, /about/), a template with a title and a body,
     * the assets directory "static" and the "asset" hook of $hook.
     *
     * @param list<string>          $config extra config lines
     * @param array<string, string> $files  files relative to the site directory
     */
    private function writeSite(
        array $config,
        array $files,
        string $hook,
        bool $incremental = false,
    ): void {
        $this->write('site/templates/page.html', "<html><body><h1>{{ title|text }}</h1>{{ body }}</body></html>\n");
        $this->write('site/routes.yaml', <<<'YAML'
            routes:
              - path: /**
                blocks:
                  - { name: hero, template: page }
            YAML);
        $this->writePage('', 'Home');
        $this->writePage('about', 'About');
        $this->write('site/hooks/asset.php', $hook);

        foreach ($files as $relative => $contents) {
            $this->write('site/' . $relative, $contents);
        }

        $lines = [
            "'content_dir' => __DIR__ . '/content',",
            "'templates_dir' => __DIR__ . '/templates',",
            "'output_dir' => __DIR__ . '/../build',",
            "'assets_dir' => __DIR__ . '/static',",
            "'incremental' => " . ($incremental ? 'true' : 'false') . ',',
            "'hooks' => ['asset' => __DIR__ . '/hooks/asset.php'],",
        ];

        foreach ($config as $line) {
            $lines[] = $line;
        }

        $this->write('site/config.php', "<?php\n\nreturn [\n    " . implode("\n    ", $lines) . "\n];\n");
    }

    private function writePage(string $directory, string $title): void
    {
        $prefix = $directory === '' ? '' : $directory . '/';

        $this->write('site/content/' . $prefix . 'title.md', '# ' . $title . "\n");
        $this->write('site/content/' . $prefix . 'body.md', "Body of {$title}\n");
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
