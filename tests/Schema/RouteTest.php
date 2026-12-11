<?php

declare(strict_types=1);

namespace ForkGen\Tests\Schema;

use ForkGen\Schema\BlockDefinition;
use ForkGen\Schema\Route;
use PHPUnit\Framework\TestCase;

final class RouteTest extends TestCase
{
    public function testNormalizesTrailingSlashesAndTheRoot(): void
    {
        self::assertSame('/', Route::normalizePath('/'));
        self::assertSame('/blog', Route::normalizePath('/blog/'));
        self::assertSame('/blog/hello', Route::normalizePath('/blog//hello/'));
    }

    public function testValidPatternsHaveNoError(): void
    {
        foreach (['/', '/about', '/blog/*', '/blog/**', '/shop/a-b_c/**', '/_shared/x'] as $path) {
            self::assertNull(Route::pathError($path), $path);
        }
    }

    public function testInvalidPatternsExplainWhatIsWrong(): void
    {
        $cases = [
            '' => 'must not be empty',
            'blog/*' => 'must start with "/"',
            '/blog/**/x' => '"**" is allowed only as the last segment',
            '/blog*' => '"*" must be a whole segment',
            '/Blog' => 'not a valid directory name',
            '/blog/{x}' => 'not a valid directory name',
            '/blog/:x' => 'not a valid directory name',
        ];

        foreach ($cases as $path => $expected) {
            $error = Route::pathError($path);

            self::assertIsString($error, $path);
            self::assertStringContainsString($expected, $error, $path);
        }
    }

    public function testMatchesAccordingToTheSpecTable(): void
    {
        $cases = [
            ['/', ['/'], ['/about']],
            ['/about', ['/about'], ['/about/team', '/']],
            ['/blog/*', ['/blog/hello'], ['/blog', '/blog/a/b']],
            ['/blog/**', ['/blog', '/blog/hello', '/blog/a/b'], ['/', '/about']],
        ];

        foreach ($cases as [$pattern, $matches, $misses]) {
            $route = new Route($pattern, []);

            foreach ($matches as $directory) {
                self::assertTrue($route->matches($directory), $pattern . ' must match ' . $directory);
            }

            foreach ($misses as $directory) {
                self::assertFalse($route->matches($directory), $pattern . ' must not match ' . $directory);
            }
        }
    }

    public function testKeepsBlocksAndNormalizedPath(): void
    {
        $definition = new BlockDefinition('head');
        $route = new Route('/blog/', [$definition]);

        self::assertSame('/blog', $route->path);
        self::assertSame([$definition], $route->blocks);
        self::assertNull($route->perPage);
    }

    public function testStoresPerPageOfAPaginatedRoute(): void
    {
        $route = new Route('/blog/', [new BlockDefinition('posts')], 2);

        self::assertSame(2, $route->perPage);
    }
}
