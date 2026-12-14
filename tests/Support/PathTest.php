<?php

declare(strict_types=1);

namespace ForkGen\Tests\Support;

use ForkGen\Support\Path;
use PHPUnit\Framework\TestCase;

/**
 * Path containment of docs/spec.md, sections 2 and 11.3: equality, nesting, siblings with
 * a shared prefix, ".." and case on Windows.
 */
final class PathTest extends TestCase
{
    use TempDirectory;

    protected function tearDown(): void
    {
        $this->cleanupTemporaryDirectory();
    }

    public function testDirectoryIsInsideItself(): void
    {
        $root = $this->directory('site/content');

        self::assertTrue(Path::isInside($root, $root));
        self::assertTrue(Path::isInside($root . DIRECTORY_SEPARATOR, $root));
    }

    public function testNestedDirectoriesAreInside(): void
    {
        $root = $this->directory('site/content');
        $nested = $this->directory('site/content/blog/hello');

        self::assertTrue(Path::isInside($root, $nested));
        self::assertFalse(Path::isInside($nested, $root));
    }

    public function testDotDotIsResolvedBeforeComparing(): void
    {
        $root = $this->directory('site/content');
        $nested = $this->directory('site/content/blog');

        self::assertTrue(Path::isInside(
            $root,
            $nested . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'blog',
        ));
        self::assertFalse(Path::isInside(
            $root,
            $nested . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'build',
        ));
    }

    public function testSiblingWithASharedPrefixIsNotInside(): void
    {
        $root = $this->directory('site/content');
        $sibling = $this->directory('site/content-archive');

        self::assertFalse(Path::isInside($root, $sibling));
        self::assertFalse(Path::isInside($sibling, $root));
    }

    public function testSeparateTreesAreNotInside(): void
    {
        $content = $this->directory('site/content');
        $output = $this->directory('site/build');

        self::assertFalse(Path::isInside($content, $output));
        self::assertFalse(Path::isInside($output, $content));
    }

    public function testFileIsInsideItsDirectoryButNotTheOtherWayRound(): void
    {
        $root = $this->directory('site/content');
        $file = $this->write('site/content/blog/title.md', 'Home');

        self::assertTrue(Path::isInside($root, $file));
        self::assertFalse(Path::isInside($file, $root));

        $missing = $root . DIRECTORY_SEPARATOR . 'blog' . DIRECTORY_SEPARATOR . 'body.md';

        self::assertTrue(Path::isInside($root, $missing));
    }

    public function testCaseIsFoldedOnWindows(): void
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            self::markTestSkipped('Path case is folded on Windows only.');
        }

        $root = $this->directory('site/content');

        self::assertTrue(Path::isInside(strtoupper($root), $root));
    }

    /**
     * Normalization of a config path (section 2): "." and ".." are collapsed textually, the
     * root and the separator of the platform are kept, a relative path is left as written.
     */
    public function testNormalizeCollapsesDotSegments(): void
    {
        $base = $this->directory('site/content');
        $separator = DIRECTORY_SEPARATOR;

        self::assertSame(
            $base . $separator . 'blog',
            Path::normalize($base . $separator . '.' . $separator . 'blog'),
        );
        self::assertSame($base, Path::normalize($base . $separator . 'blog' . $separator . '..'));
        self::assertSame($base, Path::normalize($base . $separator . 'blog' . $separator . '..' . $separator . '.'));
        self::assertSame($base, Path::normalize($base . $separator));
    }

    public function testNormalizeKeepsRelativePathsAndRoots(): void
    {
        self::assertSame('a/../b', Path::normalize('a/../b'));
        self::assertSame(DIRECTORY_SEPARATOR, Path::normalize(DIRECTORY_SEPARATOR));
    }

    private function directory(string $relative): string
    {
        $directory = $this->path($relative);

        if (!is_dir($directory)) {
            mkdir($directory, 0777, true);
        }

        return $directory;
    }

    private function path(string $relative): string
    {
        return $this->temporaryDirectory() . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
    }
}
