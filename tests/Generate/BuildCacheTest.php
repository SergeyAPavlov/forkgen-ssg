<?php

declare(strict_types=1);

namespace ForkGen\Tests\Generate;

use ForkGen\Generate\BuildCache;
use ForkGen\Log\LogLevel;
use ForkGen\Log\Logger;
use ForkGen\Tests\Support\TempDirectory;
use PHPUnit\Framework\TestCase;

/**
 * The cache file of the incremental build (docs/spec.md, sections 19.3 and 25.2): the page
 * keys and the "divs" section of the fenced div cache, their tolerances and pruning.
 */
final class BuildCacheTest extends TestCase
{
    use TempDirectory;

    protected function tearDown(): void
    {
        $this->cleanupTemporaryDirectory();
    }

    public function testWritesAndReadsTheDivSection(): void
    {
        $cache = BuildCache::load($this->path('var'));
        $cache->remember('blog/hello/body.md', 10, 1700000000, ['note', 'warning']);
        $cache->remember('about/body.md', 4, 1700000001, []);
        $cache->keepDivs();
        $cache->keep(['/' => 'key-home']);
        $cache->save();

        self::assertFileExists($this->cacheFile());

        $json = $this->json();

        self::assertSame(BuildCache::VERSION, $json['version']);
        self::assertSame(['/' => 'key-home'], $json['pages']);
        self::assertSame(
            [
                'about/body.md' => ['size' => 4, 'mtime' => 1700000001, 'names' => []],
                'blog/hello/body.md' => ['size' => 10, 'mtime' => 1700000000, 'names' => ['note', 'warning']],
            ],
            $json['divs'],
        );

        $reloaded = BuildCache::load($this->path('var'));

        self::assertSame('key-home', $reloaded->key('/'));
        self::assertSame(['note', 'warning'], $reloaded->names('blog/hello/body.md', 10, 1700000000));
        self::assertSame([], $reloaded->names('about/body.md', 4, 1700000001));
        // another size or another mtime is a miss: the file is parsed again
        self::assertNull($reloaded->names('blog/hello/body.md', 11, 1700000000));
        self::assertNull($reloaded->names('blog/hello/body.md', 10, 1700000001));
        self::assertNull($reloaded->names('missing/body.md', 10, 1700000000));
    }

    public function testKeepDivsDropsTheFilesThisBuildDidNotValidate(): void
    {
        $cache = BuildCache::load($this->path('var'));
        $cache->remember('a.md', 1, 1700000000, []);
        $cache->remember('b.md', 2, 1700000000, ['note']);
        $cache->keepDivs();
        $cache->keep(['/' => 'key']);
        $cache->save();

        // the next build sees only "b.md": the file of "a.md" was deleted or renamed
        $next = BuildCache::load($this->path('var'));
        $next->names('b.md', 2, 1700000000);
        $next->keepDivs();
        $next->keep(['/' => 'key']);
        $next->save();

        $divs = $this->json()['divs'];

        self::assertIsArray($divs);
        self::assertSame(['b.md'], array_keys($divs));
    }

    public function testCacheWithoutTheDivSectionReadsAsEmpty(): void
    {
        $this->write('var/cache.json', $this->encode([
            'version' => 1,
            'pages' => ['/' => 'key-home'],
        ]));

        $cache = BuildCache::load($this->path('var'));

        self::assertSame('key-home', $cache->key('/'));
        self::assertNull($cache->names('body.md', 6, 1700000000));
    }

    public function testForeignVersionIsAnEmptyCache(): void
    {
        $this->write('var/cache.json', $this->encode([
            'version' => 2,
            'pages' => ['/' => 'key-home'],
            'divs' => ['body.md' => ['size' => 6, 'mtime' => 1700000000, 'names' => ['note']]],
        ]));

        $cache = BuildCache::load($this->path('var'));

        self::assertNull($cache->key('/'));
        self::assertNull($cache->names('body.md', 6, 1700000000));
    }

    public function testMalformedEntriesAreIgnored(): void
    {
        $this->write('var/cache.json', $this->encode([
            'version' => 1,
            'pages' => ['/' => 'key-home'],
            'divs' => [
                'list.md' => ['note'],
                'size.md' => ['size' => '6', 'mtime' => 1700000000, 'names' => []],
                'mtime.md' => ['size' => 6, 'names' => []],
                'names.md' => ['size' => 6, 'mtime' => 1700000000, 'names' => 'note'],
                'map.md' => ['size' => 6, 'mtime' => 1700000000, 'names' => ['note' => true]],
                'typed.md' => ['size' => 6, 'mtime' => 1700000000, 'names' => [1]],
                'good.md' => ['size' => 6, 'mtime' => 1700000000, 'names' => ['note']],
            ],
        ]));

        $cache = BuildCache::load($this->path('var'));

        self::assertSame('key-home', $cache->key('/'));
        self::assertSame(['note'], $cache->names('good.md', 6, 1700000000));

        foreach (['list.md', 'size.md', 'mtime.md', 'names.md', 'map.md', 'typed.md'] as $key) {
            self::assertNull($cache->names($key, 6, 1700000000), $key);
        }
    }

    public function testAnEmptyDivSectionIsLeftOutOfTheFile(): void
    {
        $cache = BuildCache::load($this->path('var'));
        $cache->remember('body.md', 6, 1700000000, []);
        $cache->keepDivs();
        $cache->keep(['/' => 'key-home']);
        $cache->save();

        self::assertArrayHasKey('divs', $this->json());

        // the only markdown file is gone: the next build keeps nothing and drops the section
        $next = BuildCache::load($this->path('var'));
        $next->keepDivs();
        $next->keep(['/' => 'key-home']);
        $next->save();

        self::assertArrayNotHasKey('divs', $this->json());
    }

    public function testUnchangedCacheIsNotRewritten(): void
    {
        $cache = BuildCache::load($this->path('var'));
        $cache->remember('body.md', 6, 1700000000, ['note']);
        $cache->keepDivs();
        $cache->keep(['/' => 'key-home']);
        $cache->save();

        $before = (string) file_get_contents($this->cacheFile());

        // a build with the same keys and the same div entries writes nothing
        $next = BuildCache::load($this->path('var'));
        $next->names('body.md', 6, 1700000000);
        $next->keepDivs();
        $next->keep(['/' => 'key-home']);
        $next->save();

        self::assertSame($before, (string) file_get_contents($this->cacheFile()));
    }

    /**
     * A broken or foreign cache is an empty cache, not an error (section 19.3); with the
     * logger of section 31.2 the author gets a "warning" record instead of a silent rebuild.
     */
    public function testABrokenOrForeignCacheIsAWarningRecord(): void
    {
        $cases = [
            'not json' => ['{broken', 'it is not valid JSON'],
            'foreign version' => [$this->encode(['version' => 99, 'pages' => []]), 'unknown version'],
            'no page list' => [$this->encode(['version' => BuildCache::VERSION]), 'it has no page list'],
        ];

        foreach ($cases as $case => [$contents, $reason]) {
            $this->write('var/cache.json', $contents);

            $stream = fopen('php://memory', 'w+');
            self::assertIsResource($stream);

            $cache = BuildCache::load($this->path('var'), new Logger($stream, LogLevel::Debug));

            self::assertNull($cache->key('/'), $case);

            rewind($stream);

            self::assertStringContainsString(
                sprintf('forkgen: Ignoring cache "%s": %s.', $this->cacheFile(), $reason),
                (string) stream_get_contents($stream),
                $case,
            );
        }
    }

    public function testAMissingCacheIsSilent(): void
    {
        $stream = fopen('php://memory', 'w+');
        self::assertIsResource($stream);

        BuildCache::load($this->path('var'), new Logger($stream, LogLevel::Debug));

        rewind($stream);

        self::assertSame('', (string) stream_get_contents($stream));
    }

    private function cacheFile(): string
    {
        return $this->path('var/cache.json');
    }

    /**
     * @return array<mixed>
     */
    private function json(): array
    {
        $data = json_decode((string) file_get_contents($this->cacheFile()), true);

        self::assertIsArray($data);

        return $data;
    }

    /**
     * @param array<mixed> $data
     */
    private function encode(array $data): string
    {
        return (string) json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private function path(string $relative): string
    {
        return $this->temporaryDirectory() . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
    }
}
