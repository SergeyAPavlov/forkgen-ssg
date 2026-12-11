<?php

declare(strict_types=1);

namespace ForkGen\Tests\Schema;

use ForkGen\Schema\BlockDefinition;
use PHPUnit\Framework\TestCase;

final class BlockDefinitionTest extends TestCase
{
    public function testDefaultsFollowTheSpec(): void
    {
        $block = new BlockDefinition('posts');

        self::assertSame('posts', $block->name);
        self::assertSame('', $block->path);
        self::assertFalse($block->isList);
        self::assertNull($block->template);
        self::assertFalse($block->repeats);
        self::assertNull($block->range);
        self::assertSame('dir.name', $block->sort);
        self::assertSame('asc', $block->order);
        self::assertNull($block->wrap);
        self::assertNull($block->empty);
        self::assertSame("\n", $block->separator);
        self::assertFalse($block->paginated);
    }

    public function testStoresConfiguredValues(): void
    {
        $block = new BlockDefinition(
            name: 'posts',
            path: '/blog',
            isList: true,
            template: 'post-item',
            repeats: true,
            range: [2, 5],
            sort: 'date',
            order: 'desc',
            wrap: 'post-list',
            empty: 'post-list-empty',
            separator: '',
            paginated: true,
        );

        self::assertSame('/blog', $block->path);
        self::assertTrue($block->isList);
        self::assertSame('post-item', $block->template);
        self::assertTrue($block->repeats);
        self::assertSame([2, 5], $block->range);
        self::assertSame('date', $block->sort);
        self::assertSame('desc', $block->order);
        self::assertSame('post-list', $block->wrap);
        self::assertSame('post-list-empty', $block->empty);
        self::assertSame('', $block->separator);
        self::assertTrue($block->paginated);
    }
}
