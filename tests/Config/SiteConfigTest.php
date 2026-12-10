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
        $file = $this->write('config.php', <<<'PHP'
            <?php

            return [
                'title' => 'Demo',
                'pages_dir' => 'pages',
                'templates_dir' => 'templates',
                'output_dir' => 'build',
            ];
            PHP);

        $config = SiteConfig::fromFile($file);
        $base = dirname((string) realpath($file));

        self::assertSame('Demo', $config->title);
        self::assertSame('', $config->baseUrl);
        self::assertSame('layout', $config->layout);
        self::assertSame($base . DIRECTORY_SEPARATOR . 'pages', $config->pagesDir);
        self::assertSame($base . DIRECTORY_SEPARATOR . 'templates', $config->templatesDir);
        self::assertSame($base . DIRECTORY_SEPARATOR . 'build', $config->outputDir);
        self::assertSame($base . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'layout.php', $config->layoutFile());
        self::assertSame($base . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'post.php', $config->templateFile('post'));
    }

    public function testKeepsAbsolutePathsAndCustomLayout(): void
    {
        $absolute = $this->temporaryDirectory() . '/absolute';

        $file = $this->write('config.php', sprintf(
            <<<'PHP'
                <?php

                return [
                    'title' => 'Demo',
                    'base_url' => 'https://example.test',
                    'layout' => 'main',
                    'pages_dir' => %s,
                    'templates_dir' => %s,
                    'output_dir' => %s,
                ];
                PHP,
            var_export($absolute, true),
            var_export($absolute, true),
            var_export($absolute, true),
        ));

        $config = SiteConfig::fromFile($file);

        self::assertSame('https://example.test', $config->baseUrl);
        self::assertSame('main', $config->layout);
        self::assertSame($absolute, $config->pagesDir);
        self::assertSame($absolute, $config->templatesDir);
        self::assertSame($absolute, $config->outputDir);
    }

    public function testMissingFileThrows(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('was not found');

        SiteConfig::fromFile($this->temporaryDirectory() . '/missing.php');
    }

    public function testMissingTitleThrows(): void
    {
        $file = $this->write('config.php', <<<'PHP'
            <?php

            return [
                'pages_dir' => 'pages',
                'templates_dir' => 'templates',
                'output_dir' => 'build',
            ];
            PHP);

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('"title"');

        SiteConfig::fromFile($file);
    }

    public function testNonArrayConfigThrows(): void
    {
        $file = $this->write('config.php', "<?php\n\nreturn 'not-an-array';\n");

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('must return an array');

        SiteConfig::fromFile($file);
    }
}
