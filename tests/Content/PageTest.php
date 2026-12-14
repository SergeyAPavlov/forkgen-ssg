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
        self::assertSame('blog-hello-world', $this->page('blog/hello-world')->forkKey());
    }

    public function testForkKeyOfALatinPath(): void
    {
        self::assertSame('kontakty', $this->page('kontakty')->forkKey());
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
            $this->page('')->outputFile($output),
        );
        self::assertSame(
            $output . DIRECTORY_SEPARATOR . 'blog' . DIRECTORY_SEPARATOR . 'hello'
                . DIRECTORY_SEPARATOR . 'index.html',
            $this->page('blog/hello')->outputFile($output),
        );
    }

    /**
     * A route with "page_file" writes its page to that file of the output root and is
     * served from it, so the model URL is the file URL (docs/spec.md, section 24.1).
     */
    public function testPageFileNamesTheOutputFile(): void
    {
        $page = new Page('/not-found', 'not-found', 'content/not-found', null, '404.html');

        self::assertSame('/404.html', $page->url());
        self::assertSame('build' . DIRECTORY_SEPARATOR . '404.html', $page->outputFile('build'));
        self::assertSame('not-found', $page->forkKey());
        self::assertSame('/not-found', $page->path);
    }

    public function testPageFileOfANestedDirectoryStillLandsInTheOutputRoot(): void
    {
        $page = new Page('/blog/feed', 'blog/feed', 'content/blog/feed', null, 'feed.xml');

        self::assertSame('/feed.xml', $page->url());
        self::assertSame('build' . DIRECTORY_SEPARATOR . 'feed.xml', $page->outputFile('build'));
        self::assertSame('blog-feed', $page->forkKey());
    }

    /**
     * The data directory defaults to the model path, so an ordinary page renders its own
     * directory and the pair of section 26.1 changes nothing (sections 1 and 26.1).
     */
    public function testDataDirectoryDefaultsToTheModelPath(): void
    {
        self::assertSame('blog/hello', $this->page('blog/hello')->data);
        self::assertSame('', $this->page('')->data);
    }

    /**
     * A page may render another directory than the one its URL names: "/en/blog/hello/"
     * is the model path, "blog/hello" is the data directory (section 26.1).
     */
    public function testDataDirectoryMayDifferFromTheModelPath(): void
    {
        $page = new Page(
            path: '/en/blog/hello',
            relative: 'en/blog/hello',
            source: 'content/blog/hello',
            data: 'blog/hello',
        );

        self::assertSame('blog/hello', $page->data);
        self::assertSame('/en/blog/hello/', $page->url());
        self::assertSame('en-blog-hello', $page->forkKey());
        self::assertSame(
            'build' . DIRECTORY_SEPARATOR . 'en' . DIRECTORY_SEPARATOR . 'blog' . DIRECTORY_SEPARATOR . 'hello'
                . DIRECTORY_SEPARATOR . 'index.html',
            $page->outputFile('build'),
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
            $page->outputFile('build'),
        );
    }

    public function testFirstPageOfAPaginatedRouteKeepsTheUnpaginatedUrl(): void
    {
        $page = $this->paginatedPage('blog', 1, 3);

        self::assertSame('/blog/', $page->url());
        self::assertSame('blog', $page->forkKey());
        self::assertSame(
            'build' . DIRECTORY_SEPARATOR . 'blog' . DIRECTORY_SEPARATOR . 'index.html',
            $page->outputFile('build'),
        );
    }

    public function testPaginationOfTheContentRootUsesThePageSegments(): void
    {
        $page = $this->paginatedPage('', 2, 2);

        self::assertSame('/page/2/', $page->url());
        self::assertSame('page-2', $page->forkKey());
        self::assertSame(
            'build' . DIRECTORY_SEPARATOR . 'page' . DIRECTORY_SEPARATOR . '2' . DIRECTORY_SEPARATOR . 'index.html',
            $page->outputFile('build'),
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
