<?php

declare(strict_types=1);

namespace ForkGen\Tests\Content;

use ForkGen\Content\ContentDirectory;
use ForkGen\Content\SiteTree;
use ForkGen\Content\Subdirectories;
use PHPUnit\Framework\TestCase;

final class SubdirectoriesTest extends TestCase
{
    public function testRootListsOnlyDirectSubdirectories(): void
    {
        $tree = $this->tree(['', 'about', 'blog', 'blog/hello', '_shared', '_shared/item']);

        self::assertSame(['about', 'blog'], $this->relatives(Subdirectories::of($tree, $tree->directory(''))));
    }

    public function testNestedDirectoryListsOnlyItsOwnItems(): void
    {
        $tree = $this->tree(['', 'blog', 'blog/hello', 'blog/hello/nested', 'blog/bye']);

        self::assertSame(
            ['blog/hello', 'blog/bye'],
            $this->relatives(Subdirectories::of($tree, $tree->directory('blog'))),
        );
    }

    public function testServiceDirectoriesAreNeverItemsButCanBeABase(): void
    {
        $tree = $this->tree(['', '_shared', '_shared/first', '_shared/second', '_shared/first/deep']);

        self::assertSame([], $this->relatives(Subdirectories::of($tree, $tree->directory(''))));
        self::assertSame(
            ['_shared/first', '_shared/second'],
            $this->relatives(Subdirectories::of($tree, $tree->directory('_shared'))),
        );
    }

    public function testDeepSubdirectoriesOfAServiceItemAreNotItems(): void
    {
        $tree = $this->tree(['', '_shared', '_shared/first', '_shared/first/deep']);

        self::assertSame(
            ['_shared/first'],
            $this->relatives(Subdirectories::of($tree, $tree->directory('_shared'))),
        );
    }

    /**
     * @param list<string> $relatives
     */
    private function tree(array $relatives): SiteTree
    {
        $directories = [];

        foreach ($relatives as $relative) {
            $name = $relative === '' ? '' : basename($relative);
            $directories[$relative] = new ContentDirectory(
                relative: $relative,
                source: 'content' . ($relative === '' ? '' : '/' . $relative),
                service: str_starts_with($name, '_'),
                fields: [],
                assets: [],
            );
        }

        return new SiteTree($directories, [], [], []);
    }

    /**
     * @param list<ContentDirectory> $directories
     *
     * @return list<string>
     */
    private function relatives(array $directories): array
    {
        return array_map(static fn(ContentDirectory $directory): string => $directory->relative, $directories);
    }
}
