<?php

declare(strict_types=1);

namespace ForkGen\Tests\Content;

use ForkGen\Content\SourcePath;
use PHPUnit\Framework\TestCase;

final class SourcePathTest extends TestCase
{
    public function testEmptyPathPointsAtThePageDirectory(): void
    {
        self::assertSame('blog', SourcePath::resolve('blog', ''));
        self::assertSame('', SourcePath::resolve('', ''));
    }

    public function testAbsolutePathStartsAtTheContentRoot(): void
    {
        self::assertSame('shop', SourcePath::resolve('blog/hello', '/shop'));
        self::assertSame('', SourcePath::resolve('blog', '/'));
    }

    public function testRelativePathStartsAtThePageDirectory(): void
    {
        self::assertSame('blog/hello', SourcePath::resolve('blog', 'hello'));
        self::assertSame('blog', SourcePath::resolve('blog/hello', '..'));
        self::assertSame('', SourcePath::resolve('blog', '..'));
        self::assertSame('shop/items', SourcePath::resolve('blog', '../shop/items'));
    }

    public function testDotsInsideThePathAreResolved(): void
    {
        self::assertSame('blog/hello/y', SourcePath::resolve('blog/hello', 'x/../y'));
    }

    public function testEscapingTheContentRootReturnsNull(): void
    {
        self::assertNull(SourcePath::resolve('', '..'));
        self::assertNull(SourcePath::resolve('blog', '../../x'));
    }
}
