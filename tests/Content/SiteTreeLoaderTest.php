<?php

declare(strict_types=1);

namespace ForkGen\Tests\Content;

use ForkGen\Config\SiteConfig;
use ForkGen\Content\Page;
use ForkGen\Content\SiteTree;
use ForkGen\Content\SiteTreeLoader;
use ForkGen\Exceptions\ForkGenException;
use ForkGen\Generate\BuildCache;
use ForkGen\Schema\Schema;
use ForkGen\Schema\SchemaLoader;
use ForkGen\Tests\Support\TempDirectory;
use PHPUnit\Framework\TestCase;

final class SiteTreeLoaderTest extends TestCase
{
    use TempDirectory;

    protected function tearDown(): void
    {
        $this->cleanupTemporaryDirectory();
    }

    public function testMatchesDirectoriesAndOrdersPages(): void
    {
        $this->write('site/content/title.md', 'Home');
        $this->write('site/content/about/title.md', 'About');
        $this->write('site/content/blog/hello/title.md', 'Hello');
        $this->write('site/content/blog/hello/cover.jpg', 'jpeg');
        $this->write('site/content/blog/bye/title.md', 'Bye');

        $tree = $this->tree(<<<'YAML'
            routes:
              - path: /
                blocks:
                  - { name: body }
              - path: /about
                blocks:
                  - { name: body }
              - path: /blog/*
                blocks:
                  - { name: body }
            YAML);

        self::assertSame(
            ['/', '/about', '/blog/bye', '/blog/hello'],
            array_map(static fn (Page $page): string => $page->path, $tree->pages)
        );
        self::assertSame('blog-hello', $tree->page('/blog/hello')?->forkKey());
        self::assertSame($this->contentDir(), $tree->page('/')?->source);
        self::assertSame(['title'], array_keys($tree->directory('')?->fields ?? []));
        self::assertSame([$this->contentPath('blog/hello/cover.jpg')], $tree->assets());
        self::assertSame([], $tree->warnings);
        self::assertSame(['/blog/'], $tree->skipped);
    }

    public function testReportsUnmatchedDirectoriesAsSkipped(): void
    {
        $this->write('site/content/title.md', 'Home');
        $this->write('site/content/drafts/title.md', 'Draft');
        $this->write('site/content/drafts/deep/title.md', 'Deep');

        $tree = $this->tree(<<<'YAML'
            routes:
              - path: /
                blocks:
                  - { name: body }
            YAML);

        self::assertSame(['/drafts/', '/drafts/deep/'], $tree->skipped);
    }

    public function testServiceDirectoriesAreNotRoutedButKeepFields(): void
    {
        $this->write('site/content/title.md', 'Home');
        $this->write('site/content/_shared/title.md', 'Shared');
        $this->write('site/content/_drafts/future/title.md', 'Future');

        $tree = $this->tree(<<<'YAML'
            routes:
              - path: /
                blocks:
                  - { name: body }
              - path: /blog/**
                blocks:
                  - { name: body }
            YAML);

        self::assertSame(['/'], array_map(static fn (Page $page): string => $page->path, $tree->pages));
        self::assertSame([], $tree->skipped);
        self::assertTrue($tree->directory('_shared')?->service);
        self::assertSame(['title'], array_keys($tree->directory('_shared')?->fields ?? []));
        self::assertTrue($tree->directory('_drafts/future')?->service);
        self::assertSame(['route "/blog/**" matched nothing'], $tree->warnings);
    }

    public function testHiddenEntriesAreIgnored(): void
    {
        $this->write('site/content/.env', 'SECRET=1');
        $this->write('site/content/.hidden.md', 'Nope');
        $this->write('site/content/.git/config', 'config');
        $this->write('site/content/title.md', 'Home');
        $this->write('site/content/about/.draft.md', 'Draft');
        $this->write('site/content/about/title.md', 'About');

        $tree = $this->tree(<<<'YAML'
            routes:
              - path: /
                blocks:
                  - { name: body }
              - path: /about
                blocks:
                  - { name: body }
            YAML);

        self::assertSame([], $tree->directory('')?->assets ?? []);
        self::assertSame(['title'], array_keys($tree->directory('about')?->fields ?? []));
        self::assertSame([], $tree->assets());
        self::assertCount(2, $tree->pages);
    }

    public function testWarnsWhenRouteMatchesNothing(): void
    {
        $this->write('site/content/title.md', 'Home');

        $tree = $this->tree(<<<'YAML'
            routes:
              - path: /
                blocks:
                  - { name: body }
              - path: /shop/**
                blocks:
                  - { name: body }
            YAML);

        self::assertSame(['route "/shop/**" matched nothing'], $tree->warnings);
    }

    public function testEmptyContentThrows(): void
    {
        $this->write('site/content/.gitkeep', '');

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage(sprintf(
            'No pages found in "%s": no directory matches any route.',
            $this->contentDir()
        ));

        $this->tree(<<<'YAML'
            routes:
              - path: /shop/**
                blocks:
                  - { name: body }
            YAML);
    }

    public function testMissingContentDirectoryThrows(): void
    {
        $loader = $this->loader();
        rmdir($this->path('site/content'));

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage(sprintf('Directory "%s" does not exist.', $this->contentDir()));

        $loader->load($this->schema(<<<'YAML'
            routes:
              - path: /
                blocks:
                  - { name: body }
            YAML));
    }

    public function testRejectsUppercaseDirectoryName(): void
    {
        $this->write('site/content/Blog/title.md', 'Blog');

        self::assertSame(
            ['Invalid name "content/Blog": uppercase is not allowed, use "content/blog".'],
            $this->errors(<<<'YAML'
                routes:
                  - path: /blog/**
                    blocks:
                      - { name: body }
                YAML)
        );
    }

    public function testRejectsSpaceInFileName(): void
    {
        $this->write('site/content/title.md', 'Home');
        $this->write('site/content/my page.md', 'Page');

        self::assertSame(
            ['Invalid name "content/my page.md": space is not allowed, use "content/my-page.md".'],
            $this->errors($this->rootRoute())
        );
    }

    public function testRejectsForbiddenCharacter(): void
    {
        $this->write('site/content/a#b.md', 'Page');

        self::assertSame(
            ['Invalid name "content/a#b.md": character "#" is not allowed, use "content/a-b.md".'],
            $this->errors($this->rootRoute())
        );
    }

    public function testCollectsAllNameErrorsAtOnce(): void
    {
        $this->write('site/content/title.md', 'Home');
        $this->write('site/content/my page.md', 'Page');
        $this->write('site/content/about/Bad.md', 'Bad');

        $errors = $this->errors($this->rootRoute());

        self::assertCount(2, $errors);
        self::assertSame(
            'Invalid name "content/about/Bad.md": uppercase is not allowed, use "content/about/bad.md".',
            $errors[0]
        );
        self::assertSame(
            'Invalid name "content/my page.md": space is not allowed, use "content/my-page.md".',
            $errors[1]
        );
    }

    public function testRejectsDotsInFieldNames(): void
    {
        $this->write('site/content/my.field.md', 'Page');

        self::assertSame(
            ['Invalid name "content/my.field.md": dots are not allowed in field names, use "content/my-field.md".'],
            $this->errors($this->rootRoute())
        );
    }

    public function testRejectsReservedFieldName(): void
    {
        $this->write('site/content/site.md', 'Page');

        self::assertSame(
            ['Field name "site" is reserved in "content".'],
            $this->errors($this->rootRoute())
        );
    }

    public function testRejectsDuplicateFieldAcrossFormats(): void
    {
        $this->write('site/content/title.md', 'Home');
        $this->write('site/content/title.html', '<h1>Home</h1>');

        self::assertSame(
            ['Duplicate field "title" in "content".'],
            $this->errors($this->rootRoute())
        );
    }

    public function testRejectsUnclosedFencedDivBeforeTheBuild(): void
    {
        $this->write('site/content/body.md', "::: note\nText\n");

        self::assertSame(
            ['Unclosed fenced div "note" in "content/body.md" (line 1).'],
            $this->errors($this->rootRoute())
        );
    }

    public function testRejectsReservedFencedDivName(): void
    {
        $this->write('site/content/body.md', "::: site\nText\n:::\n");

        self::assertSame(
            ['Field name "site" is reserved in "content".'],
            $this->errors($this->rootRoute())
        );
    }

    public function testRejectsAFencedDivThatDuplicatesAFieldFile(): void
    {
        $this->write('site/content/note.md', 'Field');
        $this->write('site/content/body.md', "::: note\nDiv\n:::\n");

        self::assertSame(
            ['Duplicate field "note" in "content".'],
            $this->errors($this->rootRoute())
        );
    }

    public function testRejectsOneFencedDivNameInTwoMarkdownFiles(): void
    {
        $this->write('site/content/body.md', "::: note\nOne\n:::\n");
        $this->write('site/content/intro.md', "::: note\nTwo\n:::\n");

        self::assertSame(
            ['Duplicate field "note" in "content".'],
            $this->errors($this->rootRoute())
        );
    }

    public function testCollectsFencedDivErrorsWithNameErrors(): void
    {
        $this->write('site/content/title.md', 'Home');
        $this->write('site/content/Bad.md', 'Bad');
        $this->write('site/content/about/body.md', "::: note\nText\n");

        self::assertSame(
            [
                'Invalid name "content/Bad.md": uppercase is not allowed, use "content/bad.md".',
                'Unclosed fenced div "note" in "content/about/body.md" (line 1).',
            ],
            $this->errors($this->rootRoute())
        );
    }

    public function testTheDivCacheSkipsTheParseOfAnUnchangedFile(): void
    {
        $this->write('site/content/title.md', 'Home');
        $body = $this->write('site/content/body.md', "abc\n\n\n");
        touch($body, 1700000000);
        clearstatcache(true, $body);

        $cache = BuildCache::load($this->path('var'));

        self::assertCount(1, $this->tree($this->rootRoute(), $cache)->pages);

        $cache->keepDivs();
        $cache->save();

        $entries = json_decode((string) file_get_contents($this->path('var/cache.json')), true);

        self::assertIsArray($entries);
        self::assertSame(
            ['size' => (int) filesize($body), 'mtime' => 1700000000, 'names' => []],
            $entries['divs']['body.md']
        );

        // the same size and the same mtime, but the content is now a broken div: the entry
        // wins, so the file is not parsed and the tree still loads
        $this->write('site/content/body.md', ":::\n\n\n");
        touch($body, 1700000000);
        clearstatcache(true, $body);

        self::assertCount(1, $this->tree($this->rootRoute(), BuildCache::load($this->path('var')))->pages);
    }

    public function testTheDivCacheReParsesTheFileAfterAnMtimeChange(): void
    {
        $this->write('site/content/title.md', 'Home');
        $body = $this->write('site/content/body.md', "abc\n\n\n");
        touch($body, 1700000000);
        clearstatcache(true, $body);

        $cache = BuildCache::load($this->path('var'));
        $this->tree($this->rootRoute(), $cache);
        $cache->keepDivs();
        $cache->save();

        $this->write('site/content/body.md', ":::\n\n\n");
        touch($body, 1700000001);
        clearstatcache(true, $body);

        self::assertSame(
            ['":::" requires a name in "content/body.md" (line 1).'],
            $this->errors($this->rootRoute(), BuildCache::load($this->path('var')))
        );
    }

    public function testABrokenDivIsNotCached(): void
    {
        $body = $this->write('site/content/body.md', ":::\n\n\n");
        touch($body, 1700000000);
        clearstatcache(true, $body);

        $cache = BuildCache::load($this->path('var'));

        self::assertSame(
            ['":::" requires a name in "content/body.md" (line 1).'],
            $this->errors($this->rootRoute(), $cache)
        );

        // nothing was remembered: the next build parses the file and reports it again
        self::assertNull($cache->names('body.md', 6, 1700000000));
        self::assertSame(
            ['":::" requires a name in "content/body.md" (line 1).'],
            $this->errors($this->rootRoute(), $cache)
        );
    }

    public function testRejectsForkKeyCollision(): void
    {
        $this->write('site/content/blog/hello/title.md', 'Hello');
        $this->write('site/content/blog-hello/title.md', 'Hello again');

        $errors = $this->errors(<<<'YAML'
            routes:
              - path: /blog/*
                blocks:
                  - { name: body }
              - path: /blog-hello
                blocks:
                  - { name: body }
            YAML);

        self::assertCount(1, $errors);
        self::assertStringContainsString(
            'share the fork key "blog-hello"; rename one of the directories.',
            $errors[0]
        );
    }

    public function testPaginatedRouteMultipliesPages(): void
    {
        $this->write('site/content/title.md', 'Home');

        foreach (['a', 'b', 'c', 'd', 'e'] as $name) {
            $this->write('site/content/blog/' . $name . '/title.md', strtoupper($name));
        }

        $tree = $this->tree(<<<'YAML'
            routes:
              - path: /
                blocks:
                  - { name: body }
              - path: /blog
                paginate: { per_page: 2 }
                blocks:
                  - name: posts
                    path: "[]"
                    repeat: page
            YAML);

        self::assertSame(
            ['/', '/blog', '/blog', '/blog'],
            array_map(static fn (Page $page): string => $page->path, $tree->pages)
        );
        self::assertSame(
            ['/', '/blog/', '/blog/page/2/', '/blog/page/3/'],
            array_map(static fn (Page $page): string => $page->url(), $tree->pages)
        );
        self::assertSame(
            ['page', 'blog', 'blog-page-2', 'blog-page-3'],
            array_map(static fn (Page $page): string => $page->forkKey(), $tree->pages)
        );
        self::assertCount(3, $tree->pagesFor('blog'));
        self::assertSame(1, $tree->page('/blog')?->pagination?->number);

        $last = $tree->pages[3]->pagination;

        self::assertNotNull($last);
        self::assertSame(3, $last->number);
        self::assertSame(3, $last->total);
        self::assertTrue($last->isLast());
    }

    public function testEmptyCollectionYieldsOnePage(): void
    {
        $this->write('site/content/title.md', 'Home');
        $this->directory('site/content/blog');

        $tree = $this->tree(<<<'YAML'
            routes:
              - path: /
                blocks:
                  - { name: body }
              - path: /blog
                paginate: { per_page: 2 }
                blocks:
                  - name: posts
                    path: "[]"
                    repeat: page
            YAML);

        $pagination = $tree->page('/blog')?->pagination;

        self::assertNotNull($pagination);
        self::assertSame(1, $pagination->number);
        self::assertSame(1, $pagination->total);
        self::assertSame('/blog/', $pagination->url());
    }

    public function testGeneratedPageCollidesWithAForkKeyOfARealDirectory(): void
    {
        foreach (['a', 'b', 'c'] as $name) {
            $this->write('site/content/blog/' . $name . '/title.md', strtoupper($name));
        }

        $this->directory('site/content/blog-page-2');

        $errors = $this->errors(<<<'YAML'
            routes:
              - path: /blog
                paginate: { per_page: 1 }
                blocks:
                  - name: posts
                    path: "[]"
                    repeat: page
              - path: /blog-page-2
                blocks:
                  - { name: body }
            YAML);

        self::assertCount(1, $errors);
        self::assertStringContainsString('share the fork key "blog-page-2"', $errors[0]);
    }

    public function testSymlinkedDirectoryIsRejected(): void
    {
        $this->write('site/content/title.md', 'Home');
        mkdir($this->path('site/content/real'), 0777, true);

        if (!@symlink($this->path('site/content/real'), $this->path('site/content/shared'))) {
            self::markTestSkipped('Symlinks are not available on this system.');
        }

        self::assertSame(
            ['symlinked directory "shared" is not supported'],
            $this->errors($this->rootRoute())
        );
    }

    public function testSymlinkedFileInsideTheContentRootIsRead(): void
    {
        $this->write('site/content/title.md', 'Home');
        $target = $this->write('site/content/target.txt', 'Target');
        $link = $this->path('site/content/link.txt');

        if (!@symlink($target, $link)) {
            self::markTestSkipped('Symlinks are not available on this system.');
        }

        $tree = $this->tree($this->rootRoute());

        self::assertSame(['link', 'target', 'title'], array_keys($tree->directory('')?->fields ?? []));
    }

    public function testSymlinkedFileOutsideTheContentRootIsRejected(): void
    {
        $this->write('site/content/title.md', 'Home');
        $target = $this->write('outside/secret.md', 'Secret');
        $link = $this->path('site/content/secret.md');

        if (!@symlink($target, $link)) {
            self::markTestSkipped('Symlinks are not available on this system.');
        }

        self::assertSame(
            ['symlink "content/secret.md" escapes the content root'],
            $this->errors($this->rootRoute())
        );
    }

    public function testFilesWithoutFieldFormatAreAssets(): void
    {
        $this->write('site/content/title.md', 'Home');
        $this->write('site/content/body.txt', 'Body');
        $this->write('site/content/raw.html', '<p>Raw</p>');
        $this->write('site/content/cover.jpg', 'jpeg');
        $this->write('site/content/readme', 'readme');
        $this->write('site/content/logo.svg', '<svg/>');

        $tree = $this->tree($this->rootRoute());

        self::assertSame(['body', 'raw', 'title'], array_keys($tree->directory('')?->fields ?? []));
        self::assertSame(
            [
                $this->contentPath('cover.jpg'),
                $this->contentPath('logo.svg'),
                $this->contentPath('readme'),
            ],
            $tree->assets()
        );
    }

    public function testServiceFilesAreNotFieldsAndServiceAssetsAreNotCopied(): void
    {
        $this->write('site/content/title.md', 'Home');
        $this->write('site/content/_notes.md', 'Notes');
        $this->write('site/content/_shared/body.md', 'Shared body');
        $this->write('site/content/_shared/cover.jpg', 'jpeg');

        $tree = $this->tree($this->rootRoute());

        self::assertSame(['title'], array_keys($tree->directory('')?->fields ?? []));
        self::assertSame(['body'], array_keys($tree->directory('_shared')?->fields ?? []));
        self::assertSame([], $tree->assets());
    }

    /**
     * A collection yields one page per value, and its virtual directory joins the tree under
     * the model path, so an index page lists it like a real subdirectory
     * (docs/spec.md, section 26.5).
     */
    public function testCollectionValuesBecomePagesAndVirtualDirectories(): void
    {
        $this->write('site/content/title.md', 'Home');
        $this->write('site/content/tags/title.md', 'Tags');
        $this->write('site/content/blog/a/title.md', 'A');
        $this->write('site/content/blog/a/tags.md', 'PHP, tools');
        $this->write('site/content/blog/b/title.md', 'B');
        $this->write('site/content/blog/b/tags.md', 'php');
        $this->write('site/templates/item.html', '{{ title|text }}');

        $tree = $this->tree(<<<'YAML'
            collections:
              tags:
                source: /blog/*
                field: tags
            routes:
              - path: /
                blocks:
                  - { name: body }
              - path: /blog/*
                blocks:
                  - { name: body }
              - path: /tags
                blocks:
                  - { name: values, path: "[]", repeat: all, template: item }
              - path: /tags/*
                collection: tags
                blocks:
                  - { name: posts, collection: tags, repeat: all }
            YAML);

        self::assertSame(
            ['/', '/blog/a', '/blog/b', '/tags', '/tags/php', '/tags/tools'],
            array_map(static fn (Page $page): string => $page->path, $tree->pages)
        );

        $page = $tree->page('/tags/php');

        self::assertNotNull($page);
        self::assertSame('tags/php', $page->relative);
        self::assertSame('tags/php', $page->data);
        self::assertSame('/tags/php/', $page->url());
        self::assertSame('tags-php', $page->forkKey());
        self::assertSame('tags', $page->collection);
        self::assertSame('php', $page->slug);
        self::assertSame('PHP', $page->value);
        self::assertNull($page->pagination);

        $directory = $tree->directory('tags/php');

        self::assertNotNull($directory);
        self::assertTrue($directory->virtual);
        self::assertSame('PHP', $directory->value);
        self::assertSame(2, $directory->count);
        self::assertSame([], $directory->fields);
        self::assertSame([], $directory->assets);
        self::assertSame([], $tree->warnings);
    }

    /**
     * The timestamp of a virtual directory is the newest one of its records, not the
     * timestamp of some generated path, so a fresh clone does not look changed
     * (docs/spec.md, section 26.8).
     */
    public function testVirtualDirectoryMtimeIsTheNewestRecord(): void
    {
        $this->write('site/content/title.md', 'Home');
        $this->write('site/content/blog/a/tags.md', 'php');
        $this->write('site/content/blog/b/tags.md', 'php');

        touch($this->contentPath('blog/a'), 1000000000);

        $tree = $this->tree(<<<'YAML'
            collections:
              tags:
                source: /blog/*
                field: tags
            routes:
              - path: /
                blocks:
                  - { name: body }
              - path: /blog/*
                blocks:
                  - { name: body }
              - path: /tags/*
                collection: tags
                blocks:
                  - { name: posts, collection: tags, repeat: all }
            YAML);

        $newest = gmdate('Y-m-d\TH:i:s\Z', (int) filemtime($this->contentPath('blog/b')));

        self::assertSame($newest, $tree->directory('tags/php')?->mtime());
    }

    /**
     * A value is a directory like any other, so "paginate" cuts the records of one value
     * (docs/spec.md, section 26.5).
     */
    public function testPaginatedCollectionValueMultipliesPages(): void
    {
        $this->write('site/content/title.md', 'Home');
        $this->write('site/content/blog/a/tags.md', 'php');
        $this->write('site/content/blog/b/tags.md', 'php');
        $this->write('site/templates/item.html', '{{ title|text }}');

        $tree = $this->tree(<<<'YAML'
            collections:
              tags:
                source: /blog/*
                field: tags
            routes:
              - path: /
                blocks:
                  - { name: body }
              - path: /blog/*
                blocks:
                  - { name: body }
              - path: /tags/*
                collection: tags
                paginate: { per_page: 1 }
                blocks:
                  - { name: posts, collection: tags, repeat: page, template: item }
            YAML);

        self::assertSame(
            ['/', '/blog/a', '/blog/b', '/tags/php', '/tags/php'],
            array_map(static fn (Page $page): string => $page->path, $tree->pages)
        );
        self::assertSame(
            ['/', '/blog/a/', '/blog/b/', '/tags/php/', '/tags/php/page/2/'],
            array_map(static fn (Page $page): string => $page->url(), $tree->pages)
        );
        self::assertSame(
            ['page', 'blog-a', 'blog-b', 'tags-php', 'tags-php-page-2'],
            array_map(static fn (Page $page): string => $page->forkKey(), $tree->pages)
        );
        self::assertCount(2, $tree->pagesFor('tags/php'));
        self::assertSame(2, $tree->pagesFor('tags/php')[1]->pagination?->total);
    }

    public function testValueDirectoryThatExistsInTheContentRootThrows(): void
    {
        $this->write('site/content/blog/a/tags.md', 'php');
        $this->write('site/content/tags/php/title.md', 'P');

        $errors = $this->errors(<<<'YAML'
            collections:
              tags:
                source: /blog/*
                field: tags
            routes:
              - path: /blog/*
                blocks:
                  - { name: body }
              - path: /tags/*
                collection: tags
                blocks:
                  - { name: posts, collection: tags, repeat: all }
            YAML);

        self::assertContains(
            'Directory "tags/php" is generated by collection "tags" and exists in the content root.',
            $errors
        );
    }

    private function tree(string $yaml, ?BuildCache $cache = null): SiteTree
    {
        return $this->loader($cache)->load($this->schema($yaml));
    }

    private function loader(?BuildCache $cache = null): SiteTreeLoader
    {
        $this->directory('site/content');
        $this->directory('site/templates');
        $this->write('site/config.php', <<<'PHP'
            <?php

            return [
                'content_dir' => __DIR__ . '/content',
                'templates_dir' => __DIR__ . '/templates',
                'output_dir' => __DIR__ . '/../build',
            ];
            PHP);

        return new SiteTreeLoader(SiteConfig::fromFile($this->path('site/config.php')), $cache);
    }

    private function schema(string $yaml): Schema
    {
        $this->write('site/routes.yaml', $yaml);

        return (new SchemaLoader(SiteConfig::fromFile($this->path('site/config.php'))))->load();
    }

    /**
     * @return list<string>
     */
    private function errors(string $yaml, ?BuildCache $cache = null): array
    {
        try {
            $this->tree($yaml, $cache);
        } catch (ForkGenException $error) {
            return explode(PHP_EOL, $error->getMessage());
        }

        self::fail('Expected ForkGenException.');
    }

    private function rootRoute(): string
    {
        return <<<'YAML'
            routes:
              - path: /
                blocks:
                  - { name: body }
            YAML;
    }

    private function contentDir(): string
    {
        return $this->path('site') . '/content';
    }

    private function contentPath(string $relative): string
    {
        return $this->contentDir() . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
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


