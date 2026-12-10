<?php

declare(strict_types=1);

namespace ForkGen\Tests\Content;

use ForkGen\Content\Page;
use PHPUnit\Framework\TestCase;

final class PageTest extends TestCase
{
    public function testForkKeyReplacesPathSeparators(): void
    {
        self::assertSame('blog-hello', $this->page('blog/hello')->forkKey());
    }

    public function testForkKeyKeepsNonAsciiLetters(): void
    {
        self::assertSame('контакты', $this->page('контакты')->forkKey());
    }

    public function testForkKeyOfTheRootIsPage(): void
    {
        self::assertSame('page', $this->page('')->forkKey());
    }

    public function testUrlHasATrailingSlash(): void
    {
        self::assertSame('/', $this->page('')->url());
        self::assertSame('/blog/hello/', $this->page('blog/hello')->url());
    }

    public function testPathIsNormalizedLikeARoute(): void
    {
        self::assertSame('/', $this->page('')->path);
        self::assertSame('/blog/hello', $this->page('blog/hello')->path);
    }

    public function testOutputFileIsDirectoryStyle(): void
    {
        $output = 'build';

        self::assertSame(
            $output . DIRECTORY_SEPARATOR . 'index.html',
            $this->page('')->outputFile($output)
        );
        self::assertSame(
            $output . DIRECTORY_SEPARATOR . 'blog' . DIRECTORY_SEPARATOR . 'hello'
                . DIRECTORY_SEPARATOR . 'index.html',
            $this->page('blog/hello')->outputFile($output)
        );
    }

    private function page(string $relative): Page
    {
        $source = $relative === '' ? 'content' : 'content/' . $relative;

        return new Page(
            path: $relative === '' ? '/' : '/' . $relative,
            relative: $relative,
            source: $source,
        );
    }
}

