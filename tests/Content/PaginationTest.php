<?php

declare(strict_types=1);

namespace ForkGen\Tests\Content;

use ForkGen\Content\Pagination;
use ForkGen\Exceptions\ForkGenException;
use PHPUnit\Framework\TestCase;

final class PaginationTest extends TestCase
{
    public function testFirstPageKeepsTheCollectionUrl(): void
    {
        self::assertSame('/blog/', $this->pagination(1, 3)->url());
        self::assertSame('/', $this->pagination(1, 1, '')->url());
    }

    public function testLaterPagesLiveUnderPageSegments(): void
    {
        self::assertSame('/blog/page/2/', $this->pagination(2, 3)->url());
        self::assertSame('/blog/page/3/', $this->pagination(3, 3)->url());
        self::assertSame('/page/2/', $this->pagination(2, 2, '')->url());
    }

    public function testRelativePathOfThePage(): void
    {
        self::assertSame('blog', $this->pagination(1, 2)->relativePath());
        self::assertSame('blog/page/2', $this->pagination(2, 2)->relativePath());
        self::assertSame('', $this->pagination(1, 1, '')->relativePath());
        self::assertSame('page/2', $this->pagination(2, 2, '')->relativePath());
    }

    public function testPrevUrlIsTheCollectionUrlOnTheSecondPage(): void
    {
        self::assertSame('', $this->pagination(1, 3)->prevUrl());
        self::assertSame('/blog/', $this->pagination(2, 3)->prevUrl());
        self::assertSame('/blog/page/2/', $this->pagination(3, 3)->prevUrl());
    }

    public function testNextUrlIsEmptyOnTheLastPage(): void
    {
        self::assertSame('/blog/page/2/', $this->pagination(1, 3)->nextUrl());
        self::assertSame('/blog/page/3/', $this->pagination(2, 3)->nextUrl());
        self::assertSame('', $this->pagination(3, 3)->nextUrl());
    }

    public function testBoundariesOfASinglePage(): void
    {
        $single = $this->pagination(1, 1);

        self::assertTrue($single->isFirst());
        self::assertTrue($single->isLast());
        self::assertSame('', $single->prevUrl());
        self::assertSame('', $single->nextUrl());
    }

    public function testBoundariesOfAMiddlePage(): void
    {
        $middle = $this->pagination(2, 3);

        self::assertFalse($middle->isFirst());
        self::assertFalse($middle->isLast());
    }

    public function testTotalMustBePositive(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Invalid pagination: total must be at least 1, got 0.');

        $this->pagination(1, 0);
    }

    public function testPageMustBeWithinTheTotal(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Invalid pagination: page 4 is outside 1..3.');

        $this->pagination(4, 3);
    }

    public function testPageMustBePositive(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Invalid pagination: page 0 is outside 1..2.');

        $this->pagination(0, 2);
    }

    private function pagination(int $number, int $total, string $relative = 'blog'): Pagination
    {
        return new Pagination($number, $total, $relative);
    }
}
