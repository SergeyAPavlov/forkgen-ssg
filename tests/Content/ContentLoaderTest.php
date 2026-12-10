<?php

declare(strict_types=1);

namespace ForkGen\Tests\Content;

use ForkGen\Config\SiteConfig;
use ForkGen\Content\ContentLoader;
use ForkGen\Exceptions\ForkGenException;
use ForkGen\Tests\Support\TempDirectory;
use PHPUnit\Framework\TestCase;

final class ContentLoaderTest extends TestCase
{
    use TempDirectory;

    protected function tearDown(): void
    {
        $this->cleanupTemporaryDirectory();
    }

    public function testDerivesPathsFromFileLocations(): void
    {
        $this->write('pages/index.php', "<?php\n\nreturn ['title' => 'Home'];\n");
        $this->write('pages/about.php', "<?php\n\nreturn ['title' => 'About'];\n");
        $this->write('pages/blog/hello.php', "<?php\n\nreturn ['title' => 'Hello'];\n");

        $pages = $this->loader()->load();

        self::assertSame(['/', '/about/', '/blog/hello/'], array_map(
            static fn ($page): string => $page->path,
            $pages
        ));
        self::assertSame(['index', 'about', 'blog/hello'], array_map(
            static fn ($page): string => $page->id,
            $pages
        ));
        self::assertSame('page', $pages[0]->template);
        self::assertSame([], $pages[0]->data);
        self::assertSame('index', $pages[0]->forkKey());
        self::assertSame('blog-hello', $pages[2]->forkKey());
    }

    public function testRespectsExplicitPathTemplateAndData(): void
    {
        $this->write('pages/contacts.php', <<<'PHP'
            <?php

            return [
                'title' => 'Contacts',
                'path' => '/contact',
                'template' => 'contacts',
                'data' => ['email' => 'hi@example.test'],
            ];
            PHP);

        $page = $this->loader()->load()[0];

        self::assertSame('/contact/', $page->path);
        self::assertSame('contacts', $page->template);
        self::assertSame(['email' => 'hi@example.test'], $page->data);
    }

    public function testDuplicatePathThrows(): void
    {
        $this->write('pages/first.php', "<?php\n\nreturn ['title' => 'First', 'path' => '/same/'];\n");
        $this->write('pages/second.php', "<?php\n\nreturn ['title' => 'Second', 'path' => '/same/'];\n");

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Duplicate page path "/same/"');

        $this->loader()->load();
    }

    public function testDuplicateForkKeyThrows(): void
    {
        $this->write('pages/blog/hello.php', "<?php\n\nreturn ['title' => 'Hello'];\n");
        $this->write('pages/blog-hello.php', "<?php\n\nreturn ['title' => 'Hello again'];\n");

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('share the fork key "blog-hello"');

        $this->loader()->load();
    }

    public function testPageWithoutTitleThrows(): void
    {
        $this->write('pages/index.php', "<?php\n\nreturn ['data' => []];\n");

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('"title"');

        $this->loader()->load();
    }

    public function testMissingPagesDirectoryThrows(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Content directory');

        $this->loader()->load();
    }

    public function testOutputFileMapping(): void
    {
        $this->write('pages/index.php', "<?php\n\nreturn ['title' => 'Home'];\n");
        $this->write('pages/blog/hello.php', "<?php\n\nreturn ['title' => 'Hello'];\n");

        [$home, $post] = $this->loader()->load();
        $output = $this->temporaryDirectory() . DIRECTORY_SEPARATOR . 'build';

        self::assertSame($output . DIRECTORY_SEPARATOR . 'index.html', $home->outputFile($output));
        self::assertSame(
            $output . DIRECTORY_SEPARATOR . 'blog' . DIRECTORY_SEPARATOR . 'hello' . DIRECTORY_SEPARATOR . 'index.html',
            $post->outputFile($output)
        );
    }

    private function loader(): ContentLoader
    {
        return new ContentLoader(new SiteConfig(
            contentDir: $this->temporaryDirectory() . DIRECTORY_SEPARATOR . 'pages',
            templatesDir: $this->temporaryDirectory() . DIRECTORY_SEPARATOR . 'templates',
            outputDir: $this->temporaryDirectory() . DIRECTORY_SEPARATOR . 'build',
            routesFile: $this->temporaryDirectory() . DIRECTORY_SEPARATOR . 'routes.yaml',
        ));
    }
}
