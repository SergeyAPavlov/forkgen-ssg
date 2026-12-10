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

    public function testForkKeyReplacesWhitespace(): void
    {
        self::assertSame('about-us', $this->page('about us')->forkKey());
    }

    public function testForkKeyFallsBackToPageWhenNothingRemains(): void
    {
        self::assertSame('page', $this->page('###')->forkKey());
    }

    private function page(string $id): Page
    {
        return new Page(
            id: $id,
            path: '/' . trim($id, '/') . '/',
            title: 'Page',
            template: 'page',
            data: [],
            source: $id . '.php',
        );
    }
}
