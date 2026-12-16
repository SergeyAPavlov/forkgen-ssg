<?php

declare(strict_types=1);

namespace ForkGen\Tests\Hook;

use ForkGen\Config\SiteConfig;
use ForkGen\Exceptions\ForkGenException;
use ForkGen\Hook\Asset;
use ForkGen\Hook\FieldText;
use ForkGen\Hook\HookLoader;
use ForkGen\Hook\Hooks;
use ForkGen\Hook\PageResult;
use ForkGen\Log\LogLevel;
use ForkGen\Log\Logger;
use ForkGen\Tests\Support\TempDirectory;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Loading and calling of the hooks of docs/spec.md, section 36: the "hooks" map of the config
 * names the files, each file returns an anonymous function, the hash of the file is the
 * material line of the fingerprint, and every failure names the hook and what it was called
 * for (section 12.3).
 */
final class HookLoaderTest extends TestCase
{
    use TempDirectory;

    protected function tearDown(): void
    {
        $this->cleanupTemporaryDirectory();
    }

    public function testLoadsEachHookAndHashesItsFile(): void
    {
        $fieldFile = $this->write('hooks/field-text.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            use ForkGen\Hook\FieldText;
            use ForkGen\Log\Logger;

            return static fn(FieldText $field, Logger $logger): string => strtoupper($field->text);
            PHP);
        $pageFile = $this->write('hooks/page-rendered.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            use ForkGen\Hook\PageResult;
            use ForkGen\Log\Logger;

            return static function (PageResult $page, Logger $logger): void {
                $page->html .= '<!-- ' . $page->url . ' -->';
            };
            PHP);
        $assetFile = $this->write('hooks/asset.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            use ForkGen\Hook\Asset;
            use ForkGen\Log\Logger;

            return static function (Asset $asset, Logger $logger): void {
                file_put_contents($asset->to, strtoupper((string) file_get_contents($asset->from)));
            };
            PHP);
        $buildFile = $this->write('hooks/after-build.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            use ForkGen\Config\SiteConfig;
            use ForkGen\Log\Logger;

            return static function (SiteConfig $config, Logger $logger): void {
                file_put_contents($config->outputDir . DIRECTORY_SEPARATOR . 'after.txt', 'done');
            };
            PHP);
        $css = $this->write('static/site.css', "body {}\n");

        $config = $this->config([
            Hooks::FIELD_TEXT => $fieldFile,
            Hooks::PAGE_RENDERED => $pageFile,
            Hooks::ASSET => $assetFile,
            Hooks::AFTER_BUILD => $buildFile,
        ]);
        $hooks = HookLoader::load($config);

        self::assertSame(hash_file('sha256', $fieldFile), $hooks->fieldTextHash());
        self::assertSame(hash_file('sha256', $pageFile), $hooks->pageRenderedHash());
        self::assertSame('HELLO', $hooks->fieldText($this->field('hello')));

        $page = new PageResult('/about/', 'about/index.html', null, '<h1>About</h1>');

        $hooks->pageRendered($page);

        self::assertSame('<h1>About</h1><!-- /about/ -->', $page->html);

        mkdir($this->path('build/static'), 0777, true);
        $hooks->asset(new Asset($css, $this->path('build/static/site.css'), 'static/site.css', Asset::ASSETS));

        self::assertSame("BODY {}\n", (string) file_get_contents($this->path('build/static/site.css')));

        $hooks->afterBuild($config);

        self::assertSame('done', (string) file_get_contents($this->path('build/after.txt')));
    }

    public function testHooksOfASiteWithoutHooksAreNoOps(): void
    {
        $hooks = HookLoader::load($this->config());

        self::assertNull($hooks->fieldTextHash());
        self::assertNull($hooks->pageRenderedHash());
        self::assertSame('hello', $hooks->fieldText($this->field('hello')));

        $page = new PageResult('/about/', 'about/index.html', null, '<h1>About</h1>');

        $hooks->pageRendered($page);
        $hooks->afterBuild($this->config());

        self::assertSame('<h1>About</h1>', $page->html);

        // without the "asset" hook an asset is a plain copy (section 38.3)
        $css = $this->write('static/site.css', "body {}\n");

        mkdir($this->path('build/static'), 0777, true);
        $hooks->asset(new Asset($css, $this->path('build/static/site.css'), 'static/site.css', Asset::ASSETS));

        self::assertSame("body {}\n", (string) file_get_contents($this->path('build/static/site.css')));

        $none = Hooks::none();

        self::assertNull($none->fieldTextHash());
        self::assertNull($none->pageRenderedHash());
        self::assertSame('hello', $none->fieldText($this->field('hello')));
    }

    public function testMissingHookFileIsReported(): void
    {
        $missing = $this->path('hooks/field-text.php');

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage(sprintf('Hook file "%s" was not found.', $missing));

        HookLoader::load($this->config([Hooks::FIELD_TEXT => $missing]));
    }

    public function testHookFileMustReturnAFunction(): void
    {
        $file = $this->write('hooks/field-text.php', "<?php\n\nreturn 'text';\n");

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage(sprintf('Hook file "%s" must return a function, string given.', $file));

        HookLoader::load($this->config([Hooks::FIELD_TEXT => $file]));
    }

    public function testBrokenHookFileIsReportedAsALoadError(): void
    {
        $file = $this->write('hooks/field-text.php', "<?php\n\nthrow new RuntimeException('boom');\n");

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage(sprintf('Cannot load hook file "%s": boom', $file));

        HookLoader::load($this->config([Hooks::FIELD_TEXT => $file]));
    }

    /**
     * The file is required in a static closure of its own (section 36.3): a hook cannot
     * depend on the local variables of the loader, so the same file behaves the same way in
     * a build and in a test.
     */
    public function testHookFileSeesNeitherTheLoaderNorItsVariables(): void
    {
        $file = $this->write('hooks/field-text.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            use ForkGen\Hook\FieldText;
            use ForkGen\Log\Logger;

            $leaked = isset($file) || isset($name) || isset($contents) || isset($closures);

            return static function (FieldText $field, Logger $logger) use ($leaked): string {
                return $leaked ? 'leaked' : 'clean';
            };
            PHP);
        $hooks = HookLoader::load($this->config([Hooks::FIELD_TEXT => $file]));

        self::assertSame('clean', $hooks->fieldText($this->field('hello')));
    }

    public function testFieldTextMustReturnAString(): void
    {
        $file = $this->write('hooks/field-text.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            use ForkGen\Hook\FieldText;
            use ForkGen\Log\Logger;

            return static fn(FieldText $field, Logger $logger): int => 42;
            PHP);
        $hooks = HookLoader::load($this->config([Hooks::FIELD_TEXT => $file]));

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage(
            'Hook "field_text" must return a string for "content/blog/hello/title.md", int given.',
        );

        $hooks->fieldText($this->field('hello'));
    }

    public function testEachHookFailureNamesTheHookAndWhatItWasCalledFor(): void
    {
        $hooks = new Hooks(
            Logger::silent(),
            static function (FieldText $field, Logger $logger): string {
                throw new RuntimeException('boom');
            },
            'field',
            static function (PageResult $page, Logger $logger): void {
                throw new RuntimeException('boom');
            },
            'page',
            static function (Asset $asset, Logger $logger): void {
                throw new RuntimeException('boom');
            },
            static function (SiteConfig $config, Logger $logger): void {
                throw new RuntimeException('boom');
            },
        );

        try {
            $hooks->fieldText($this->field('hello'));
            self::fail('The field_text hook must throw.');
        } catch (ForkGenException $error) {
            self::assertSame(
                'Hook "field_text" failed for "content/blog/hello/title.md": boom',
                $error->getMessage(),
            );
        }

        try {
            $hooks->pageRendered(new PageResult('/about/', 'about/index.html', null, ''));
            self::fail('The page_rendered hook must throw.');
        } catch (ForkGenException $error) {
            self::assertSame('Hook "page_rendered" failed for "/about/": boom', $error->getMessage());
        }

        try {
            $hooks->asset(new Asset(
                $this->path('site/static/site.css'),
                $this->path('site/build/static/site.css'),
                'static/site.css',
                Asset::ASSETS,
            ));
            self::fail('The asset hook must throw.');
        } catch (ForkGenException $error) {
            self::assertSame('Hook "asset" failed for "static/site.css": boom', $error->getMessage());
        }

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Hook "after_build" failed: boom');

        $hooks->afterBuild($this->config());
    }

    /**
     * Every hook receives the logger of the build (section 36.1): records of a hook go to
     * stderr and the log files like the records of the generator itself.
     */
    public function testEveryHookReceivesTheLoggerOfTheBuild(): void
    {
        $file = $this->write('hooks/field-text.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            use ForkGen\Hook\FieldText;
            use ForkGen\Log\Logger;

            return static function (FieldText $field, Logger $logger): string {
                $logger->error('from hook');

                return $field->text;
            };
            PHP);
        $stream = fopen('php://memory', 'r+');

        self::assertIsResource($stream);

        $hooks = HookLoader::load($this->config([Hooks::FIELD_TEXT => $file]), new Logger($stream, LogLevel::Report));
        $hooks->fieldText($this->field('hello'));

        rewind($stream);
        self::assertSame('forkgen: from hook' . PHP_EOL, stream_get_contents($stream));
    }

    private function field(string $text): FieldText
    {
        return new FieldText('title', 'content/blog/hello/title.md', 'md', null, $text);
    }

    /**
     * @param array<string, string> $hooks hook name => absolute path of its file
     */
    private function config(array $hooks = []): SiteConfig
    {
        return new SiteConfig(
            contentDir: $this->path('content'),
            templatesDir: $this->path('templates'),
            outputDir: $this->path('build'),
            routesFile: $this->path('routes.yaml'),
            hooks: $hooks,
        );
    }

    private function path(string $relative): string
    {
        return $this->temporaryDirectory() . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
    }
}
