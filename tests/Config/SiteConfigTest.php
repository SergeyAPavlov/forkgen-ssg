<?php

declare(strict_types=1);

namespace ForkGen\Tests\Config;

use ForkGen\Config\SiteConfig;
use ForkGen\Exceptions\ForkGenException;
use ForkGen\Tests\Support\TempDirectory;
use PHPUnit\Framework\TestCase;

final class SiteConfigTest extends TestCase
{
    use TempDirectory;

    protected function tearDown(): void
    {
        $this->cleanupTemporaryDirectory();
    }

    public function testResolvesRelativePathsAgainstConfigDirectory(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $file = $this->write('config.php', <<<'PHP'
            <?php

            return [
                'content_dir' => 'content',
                'templates_dir' => 'templates',
                'output_dir' => 'build',
            ];
            PHP);

        $config = SiteConfig::fromFile($file);
        $base = dirname((string) realpath($file));

        self::assertSame($base . DIRECTORY_SEPARATOR . 'content', $config->contentDir);
        self::assertSame($base . DIRECTORY_SEPARATOR . 'templates', $config->templatesDir);
        self::assertSame($base . DIRECTORY_SEPARATOR . 'build', $config->outputDir);
        self::assertSame($base . DIRECTORY_SEPARATOR . 'routes.yaml', $config->routesFile);
        self::assertNull($config->assetsDir);
        self::assertSame([], $config->env);
        self::assertSame(
            $base . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'post-item.html',
            $config->templateFile('post-item')
        );
        self::assertSame(
            $base . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'partials'
                . DIRECTORY_SEPARATOR . 'list.html',
            $config->templateFile('partials/list')
        );
    }

    public function testKeepsAbsolutePathsAndReadsOptionalKeys(): void
    {
        $content = $this->directory('absolute/content');
        $templates = $this->directory('absolute/templates');
        $assets = $this->directory('absolute/assets');
        $routes = $this->write('absolute/routes.yaml', "routes: []\n");

        $file = $this->write('config.php', sprintf(
            <<<'PHP'
                <?php

                return [
                    'content_dir' => %s,
                    'templates_dir' => %s,
                    'output_dir' => %s,
                    'routes_file' => %s,
                    'assets_dir' => %s,
                    'env' => ['APP_ENV', 'CI'],
                ];
                PHP,
            var_export($content, true),
            var_export($templates, true),
            var_export($this->path('absolute/build'), true),
            var_export($routes, true),
            var_export($assets, true),
        ));

        $config = SiteConfig::fromFile($file);

        self::assertSame($content, $config->contentDir);
        self::assertSame($templates, $config->templatesDir);
        self::assertSame($this->path('absolute/build'), $config->outputDir);
        self::assertSame($routes, $config->routesFile);
        self::assertSame($assets, $config->assetsDir);
        self::assertSame(['APP_ENV', 'CI'], $config->env);
    }

    public function testMissingFileThrows(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('was not found');

        SiteConfig::fromFile($this->path('missing.php'));
    }

    public function testNonArrayConfigThrows(): void
    {
        $file = $this->write('config.php', "<?php\n\nreturn 'not-an-array';\n");

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('must return an array');

        SiteConfig::fromFile($file);
    }

    public function testMissingRequiredKeyThrows(): void
    {
        $file = $this->write('config.php', <<<'PHP'
            <?php

            return [
                'content_dir' => 'content',
                'templates_dir' => 'templates',
            ];
            PHP);

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('"output_dir"');

        SiteConfig::fromFile($file);
    }

    public function testUnknownKeyThrows(): void
    {
        $file = $this->write('config.php', <<<'PHP'
            <?php

            return [
                'title' => 'Demo',
                'content_dir' => 'content',
                'templates_dir' => 'templates',
                'output_dir' => 'build',
            ];
            PHP);

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Unknown config key "title"');

        SiteConfig::fromFile($file);
    }

    public function testMissingContentDirectoryThrows(): void
    {
        $this->directory('templates');

        $file = $this->write('config.php', <<<'PHP'
            <?php

            return [
                'content_dir' => 'content',
                'templates_dir' => 'templates',
                'output_dir' => 'build',
            ];
            PHP);

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('does not exist');

        SiteConfig::fromFile($file);
    }

    public function testMissingAssetsDirectoryThrows(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $file = $this->write('config.php', <<<'PHP'
            <?php

            return [
                'content_dir' => 'content',
                'templates_dir' => 'templates',
                'output_dir' => 'build',
                'assets_dir' => 'assets',
            ];
            PHP);

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('does not exist');

        SiteConfig::fromFile($file);
    }

    public function testOutputInsideContentThrows(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $file = $this->writeConfig('content', 'templates', 'content/build');

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('output_dir must not be inside content_dir');

        SiteConfig::fromFile($file);
    }

    public function testContentInsideOutputThrows(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $file = $this->writeConfig('content', 'templates', '.');

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('content_dir must not be inside output_dir');

        SiteConfig::fromFile($file);
    }

    public function testNestedSourcesThrow(): void
    {
        $this->directory('content/templates');

        $file = $this->writeConfig('content', 'content/templates', 'build');

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('content_dir and templates_dir must not be nested');

        SiteConfig::fromFile($file);
    }

    public function testEnvMustBeAListOfStrings(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $file = $this->write('config.php', <<<'PHP'
            <?php

            return [
                'content_dir' => 'content',
                'templates_dir' => 'templates',
                'output_dir' => 'build',
                'env' => 'APP_ENV',
            ];
            PHP);

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('"env"');

        SiteConfig::fromFile($file);
    }

    public function testIncrementalDefaultsToOffAndCacheToVar(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $file = $this->writeConfig('content', 'templates', 'build');
        $base = dirname((string) realpath($file));

        $config = SiteConfig::fromFile($file);

        self::assertFalse($config->incremental);
        self::assertSame($base . DIRECTORY_SEPARATOR . 'var', $config->cacheDir);
        self::assertSame($config->cacheDir, $config->cacheDirectory());
    }

    public function testReadsIncrementalAndCacheDir(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $file = $this->write('config.php', <<<'PHP'
            <?php

            return [
                'content_dir' => 'content',
                'templates_dir' => 'templates',
                'output_dir' => 'build',
                'incremental' => true,
                'cache_dir' => 'cache',
            ];
            PHP);

        $config = SiteConfig::fromFile($file);

        self::assertTrue($config->incremental);
        self::assertSame(
            dirname((string) realpath($file)) . DIRECTORY_SEPARATOR . 'cache',
            $config->cacheDirectory()
        );
    }

    public function testIncrementalMustBeABoolean(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $file = $this->write('config.php', <<<'PHP'
            <?php

            return [
                'content_dir' => 'content',
                'templates_dir' => 'templates',
                'output_dir' => 'build',
                'incremental' => 'yes',
            ];
            PHP);

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('requires a boolean "incremental"');

        SiteConfig::fromFile($file);
    }

    public function testCacheInsideOutputThrows(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $this->write('config.php', <<<'PHP'
            <?php

            return [
                'content_dir' => 'content',
                'templates_dir' => 'templates',
                'output_dir' => 'build',
                'cache_dir' => 'build/var',
            ];
            PHP);

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('cache_dir must not be inside output_dir');

        SiteConfig::fromFile($this->path('config.php'));
    }

    public function testOutputInsideCacheThrows(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $this->write('config.php', <<<'PHP'
            <?php

            return [
                'content_dir' => 'content',
                'templates_dir' => 'templates',
                'output_dir' => 'var/build',
                'cache_dir' => 'var',
            ];
            PHP);

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('output_dir must not be inside cache_dir');

        SiteConfig::fromFile($this->path('config.php'));
    }

    public function testCacheInsideContentThrows(): void
    {
        $this->directory('content');
        $this->directory('templates');

        $this->write('config.php', <<<'PHP'
            <?php

            return [
                'content_dir' => 'content',
                'templates_dir' => 'templates',
                'output_dir' => 'build',
                'cache_dir' => 'content/var',
            ];
            PHP);

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('cache_dir must not be inside content_dir');

        SiteConfig::fromFile($this->path('config.php'));
    }

    private function writeConfig(string $content, string $templates, string $output): string
    {
        return $this->write('config.php', sprintf(
            <<<'PHP'
                <?php

                return [
                    'content_dir' => %s,
                    'templates_dir' => %s,
                    'output_dir' => %s,
                ];
                PHP,
            var_export($content, true),
            var_export($templates, true),
            var_export($output, true),
        ));
    }

    private function directory(string $relative): string
    {
        $directory = $this->path($relative);

        if (!is_dir($directory)) {
            mkdir($directory, 0777, true);
        }

        return $directory;
    }

    private function path(string $relative): string
    {
        return $this->temporaryDirectory() . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
    }
}
