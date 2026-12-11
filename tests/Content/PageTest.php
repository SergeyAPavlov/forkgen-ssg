<?php

declare(strict_types=1);

namespace ForkGen\Tests\Content;

use ForkGen\Content\Page;
use ForkGen\Content\Pagination;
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

    public function testPaginatedPageUsesThePageSegment(): void
    {
        $page = $this->paginatedPage('blog', 2, 3);

        self::assertSame('/blog/page/2/', $page->url());
        self::assertSame('blog-page-2', $page->forkKey());
        self::assertSame(
            'build' . DIRECTORY_SEPARATOR . 'blog' . DIRECTORY_SEPARATOR . 'page' . DIRECTORY_SEPARATOR . '2'
                . DIRECTORY_SEPARATOR . 'index.html',
            $page->outputFile('build')
        );
    }

    public function testFirstPageOfAPaginatedRouteKeepsTheUnpaginatedUrl(): void
    {
        $page = $this->paginatedPage('blog', 1, 3);

        self::assertSame('/blog/', $page->url());
        self::assertSame('blog', $page->forkKey());
        self::assertSame(
            'build' . DIRECTORY_SEPARATOR . 'blog' . DIRECTORY_SEPARATOR . 'index.html',
            $page->outputFile('build')
        );
    }

    public function testPaginationOfTheContentRootUsesThePageSegments(): void
    {
        $page = $this->paginatedPage('', 2, 2);

        self::assertSame('/page/2/', $page->url());
        self::assertSame('page-2', $page->forkKey());
        self::assertSame(
            'build' . DIRECTORY_SEPARATOR . 'page' . DIRECTORY_SEPARATOR . '2' . DIRECTORY_SEPARATOR . 'index.html',
            $page->outputFile('build')
        );
    }

    private function page(string $relative, ?Pagination $pagination = null): Page
    {
        $source = $relative === '' ? 'content' : 'content/' . $relative;

        return new Page(
            path: $relative === '' ? '/' : '/' . $relative,
            relative: $relative,
            source: $source,
            pagination: $pagination,
        );
    }

    private function paginatedPage(string $relative, int $number, int $total): Page
    {
        return $this->page($relative, new Pagination($number, $total, $relative));
    }
}

