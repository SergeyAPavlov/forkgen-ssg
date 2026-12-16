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
            array_map(static fn(Page $page): string => $page->path, $tree->pages),
        );
        self::assertSame('blog-hello', $tree->page('/blog/hello')?->forkKey());
        self::assertSame($this->contentDir(), $tree->page('/')?->source);
        self::assertSame(['title'], array_keys($tree->directory('')?->fields ?? []));
        self::assertSame(['blog/hello' => [$this->contentPath('blog/hello/cover.jpg')]], $tree->assets());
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

        self::assertSame(['/'], array_map(static fn(Page $page): string => $page->path, $tree->pages));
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
            $this->contentDir(),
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
                YAML),
        );
    }

    public function testRejectsCyrillicDirectoryName(): void
    {
        $this->write('site/content/Контакты/title.md', 'Контакты');

        self::assertSame(
            ['Invalid name "content/Контакты": only Latin letters are allowed, use "content/kontakty".'],
            $this->errors($this->rootRoute()),
        );
    }

    /**
     * A name starts with a lowercase Latin letter or "_" (docs/spec.md, section 3.1): a
     * digit cannot open a directory or a file, so a gallery frame is "frame-01", not "01".
     */
    public function testRejectsNameStartingWithADigit(): void
    {
        $this->write('site/content/gallery/01/title.md', 'Frame');

        self::assertSame(
            ['Invalid name "content/gallery/01": the name must start with a lowercase letter, use "content/gallery/x-01".'],
            $this->errors($this->rootRoute()),
        );
    }

    public function testRejectsSpaceInFileName(): void
    {
        $this->write('site/content/title.md', 'Home');
        $this->write('site/content/my page.md', 'Page');

        self::assertSame(
            ['Invalid name "content/my page.md": space is not allowed, use "content/my-page.md".'],
            $this->errors($this->rootRoute()),
        );
    }

    public function testRejectsForbiddenCharacter(): void
    {
        $this->write('site/content/a#b.md', 'Page');

        self::assertSame(
            ['Invalid name "content/a#b.md": character "#" is not allowed, use "content/a-b.md".'],
            $this->errors($this->rootRoute()),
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
            $errors[0],
        );
        self::assertSame(
            'Invalid name "content/my page.md": space is not allowed, use "content/my-page.md".',
            $errors[1],
        );
    }

    public function testRejectsDotsInFieldNames(): void
    {
        $this->write('site/content/my.field.md', 'Page');

        self::assertSame(
            ['Invalid name "content/my.field.md": dots are not allowed in field names, use "content/my-field.md".'],
            $this->errors($this->rootRoute()),
        );
    }

    public function testRejectsReservedFieldName(): void
    {
        $this->write('site/content/site.md', 'Page');

        self::assertSame(
            ['Field name "site" is reserved in "content".'],
            $this->errors($this->rootRoute()),
        );
    }

    public function testRejectsDuplicateFieldAcrossFormats(): void
    {
        $this->write('site/content/title.md', 'Home');
        $this->write('site/content/title.html', '<h1>Home</h1>');

        self::assertSame(
            ['Duplicate field "title" in "content".'],
            $this->errors($this->rootRoute()),
        );
    }

    public function testRejectsUnclosedFencedDivBeforeTheBuild(): void
    {
        $this->write('site/content/body.md', "::: note\nText\n");

        self::assertSame(
            ['Unclosed fenced div "note" in "content/body.md" (line 1).'],
            $this->errors($this->rootRoute()),
        );
    }

    public function testRejectsReservedFencedDivName(): void
    {
        $this->write('site/content/body.md', "::: site\nText\n:::\n");

        self::assertSame(
            ['Field name "site" is reserved in "content".'],
            $this->errors($this->rootRoute()),
        );
    }

    /**
     * "data" is the prefix of the data values of section 37 (2.0), so a field file and a
     * fenced div of that name are reserved like "site" and "block" (section 37.5).
     */
    public function testRejectsTheDataFieldNameAndDiv(): void
    {
        $this->write('site/content/data.md', 'Data');
        $this->write('site/content/body.md', "::: data\nText\n:::\n");

        self::assertSame(
            [
                'Field name "data" is reserved in "content".',
                'Field name "data" is reserved in "content".',
            ],
            $this->errors($this->rootRoute()),
        );
    }

    public function testRejectsAFencedDivThatDuplicatesAFieldFile(): void
    {
        $this->write('site/content/note.md', 'Field');
        $this->write('site/content/body.md', "::: note\nDiv\n:::\n");

        self::assertSame(
            ['Duplicate field "note" in "content".'],
            $this->errors($this->rootRoute()),
        );
    }

    public function testRejectsOneFencedDivNameInTwoMarkdownFiles(): void
    {
        $this->write('site/content/body.md', "::: note\nOne\n:::\n");
        $this->write('site/content/intro.md', "::: note\nTwo\n:::\n");

        self::assertSame(
            ['Duplicate field "note" in "content".'],
            $this->errors($this->rootRoute()),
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
            $this->errors($this->rootRoute()),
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
            $entries['divs']['body.md'],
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
            $this->errors($this->rootRoute(), BuildCache::load($this->path('var'))),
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
            $this->errors($this->rootRoute(), $cache),
        );

        // nothing was remembered: the next build parses the file and reports it again
        self::assertNull($cache->names('body.md', 6, 1700000000));
        self::assertSame(
            ['":::" requires a name in "content/body.md" (line 1).'],
            $this->errors($this->rootRoute(), $cache),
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
            $errors[0],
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
            array_map(static fn(Page $page): string => $page->path, $tree->pages),
        );
        self::assertSame(
            ['/', '/blog/', '/blog/page/2/', '/blog/page/3/'],
            array_map(static fn(Page $page): string => $page->url(), $tree->pages),
        );
        self::assertSame(
            ['page', 'blog', 'blog-page-2', 'blog-page-3'],
            array_map(static fn(Page $page): string => $page->forkKey(), $tree->pages),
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
            $this->errors($this->rootRoute()),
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
            $this->errors($this->rootRoute()),
        );
    }

    public function testFilesWithoutFieldFormatAreAssets(): void
    {
        $this->write('site/content/title.md', 'Home');
        $this->write('site/content/body.txt', 'Body');
        $this->write('site/content/raw.html', '<p>Raw</p>');
        $this->write('site/content/readme', 'readme');
        $this->write('site/content/logo.svg', '<svg/>');

        $tree = $this->tree($this->rootRoute());

        self::assertSame(['body', 'raw', 'title'], array_keys($tree->directory('')?->fields ?? []));
        self::assertSame(
            [
                '' => [
                    $this->contentPath('logo.svg'),
                    $this->contentPath('readme'),
                ],
            ],
            $tree->assets(),
        );
    }

    /**
     * A graphic file whose base name is a field name of section 6.1 is an image field
     * (docs/spec.md, section 33) and stays an asset: the page prints the tag of the field
     * and the file is copied next to its HTML.
     */
    public function testImageFieldIsAlsoAnAsset(): void
    {
        $this->write('site/content/title.md', 'Home');
        $this->write('site/content/cover.jpg', 'jpeg');

        $tree = $this->tree($this->rootRoute());
        $directory = $tree->directory('');
        $field = $directory?->field('cover');

        self::assertNotNull($field);
        self::assertSame(['cover', 'title'], array_keys($directory?->fields ?? []));
        self::assertSame('jpg', $field->format);
        self::assertNull($field->lang);
        self::assertTrue($field->isImage());
        self::assertSame($this->contentPath('cover.jpg'), $field->file);
        self::assertSame([$this->contentPath('cover.jpg')], $directory?->assets);
        self::assertSame(['' => [$this->contentPath('cover.jpg')]], $tree->assets());
    }

    /**
     * Only a field name makes a graphic file a field: a dotted name, a reserved word and a
     * language suffix leave the file a plain asset, and "cover.jpg" next to "cover.md" is a
     * duplicate field (docs/spec.md, section 33).
     */
    public function testImageFieldNamesFollowTheFieldRules(): void
    {
        $this->write('site/content/title.md', 'Home');
        $this->write('site/content/cover.de.jpg', 'jpeg');
        $this->write('site/content/my.photo.png', 'png');
        $this->write('site/content/page.png', 'png');
        $this->write('site/content/logo.svg', '<svg/>');

        $tree = $this->tree($this->rootRoute());

        self::assertSame(['title'], array_keys($tree->directory('')?->fields ?? []));
        self::assertSame(
            [
                $this->contentPath('cover.de.jpg'),
                $this->contentPath('logo.svg'),
                $this->contentPath('my.photo.png'),
                $this->contentPath('page.png'),
            ],
            $tree->directory('')?->assets,
        );
    }

    public function testRejectsAnImageAndATextFieldWithTheSameName(): void
    {
        $this->write('site/content/title.md', 'Home');
        $this->write('site/content/cover.jpg', 'jpeg');
        $this->write('site/content/cover.md', 'Cover');
        $this->write('site/content/photo.png', 'png');
        $this->write('site/content/photo.webp', 'webp');

        self::assertSame(
            [
                'Duplicate field "cover" in "content".',
                'Duplicate field "photo" in "content".',
            ],
            $this->errors($this->rootRoute()),
        );
    }

    /**
     * An image is never translated: "cover.de.jpg" is not the German cover and not a field
     * of its own, it stays an asset of the directory (docs/spec.md, sections 27.3 and 33).
     */
    public function testAnImageIsNeverATranslation(): void
    {
        $this->write('site/content/title.md', 'Home');
        $this->write('site/content/cover.jpg', 'jpeg');
        $this->write('site/content/cover.de.jpg', 'jpeg');

        $tree = $this->tree($this->rootRoute(), null, ['en', 'de']);
        $directory = $tree->directory('');

        self::assertSame(['cover', 'title'], array_keys($directory?->fields ?? []));
        self::assertSame([], $directory?->translations ?? []);
        self::assertSame(
            [
                $this->contentPath('cover.de.jpg'),
                $this->contentPath('cover.jpg'),
            ],
            $directory?->assets,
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
            array_map(static fn(Page $page): string => $page->path, $tree->pages),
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
            array_map(static fn(Page $page): string => $page->path, $tree->pages),
        );
        self::assertSame(
            ['/', '/blog/a/', '/blog/b/', '/tags/php/', '/tags/php/page/2/'],
            array_map(static fn(Page $page): string => $page->url(), $tree->pages),
        );
        self::assertSame(
            ['page', 'blog-a', 'blog-b', 'tags-php', 'tags-php-page-2'],
            array_map(static fn(Page $page): string => $page->forkKey(), $tree->pages),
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
            $errors,
        );
    }

    /**
     * A language version of the site lives under "/<code>/": a directory gets a mirror where
     * it has a translated field, and every ancestor of a mirror is a mirror too, so "/de/" is
     * the root of the German site (docs/spec.md, section 27.4).
     */
    public function testTranslatedDirectoriesGetAMirrorUnderTheLanguagePrefix(): void
    {
        $this->write('site/content/title.md', 'Home');
        $this->write('site/content/title.de.md', 'Startseite');
        $this->write('site/content/about/title.md', 'About');
        $this->write('site/content/blog/title.md', 'Blog');
        $this->write('site/content/blog/hello/title.md', 'Hello');
        $this->write('site/content/blog/hello/title.de.md', 'Hallo');

        $tree = $this->tree(<<<'YAML'
            routes:
              - path: /
                blocks:
                  - { name: body }
              - path: /about
                blocks:
                  - { name: body }
              - path: /blog
                blocks:
                  - { name: body }
              - path: /blog/*
                blocks:
                  - { name: body }
            YAML, null, ['en', 'de']);

        self::assertSame(
            ['/', '/about', '/blog', '/blog/hello', '/de', '/de/blog', '/de/blog/hello'],
            array_map(static fn(Page $page): string => $page->path, $tree->pages),
        );

        $page = $tree->page('/de/blog/hello');

        self::assertNotNull($page);
        self::assertSame('de/blog/hello', $page->relative);
        self::assertSame('de/blog/hello', $page->data);
        self::assertSame('/de/blog/hello/', $page->url());
        self::assertSame('/blog/hello', $page->routePath());
        self::assertSame('de', $page->lang);
        self::assertSame('de-blog-hello', $page->forkKey());
        self::assertNull($page->pagination);

        $directory = $tree->directory('de/blog/hello');

        self::assertNotNull($directory);
        self::assertSame('de', $directory->lang);
        self::assertSame('hello', $directory->name());
        self::assertSame('/de/blog/hello', $directory->path());
        self::assertSame('/blog/hello', $directory->routePath());
        self::assertSame($this->contentPath('blog/hello'), $directory->source);
        self::assertSame(['title'], array_keys($directory->fields));
        self::assertSame(['de'], array_keys($directory->translations));
        self::assertSame(
            $this->contentPath('blog/hello/title.de.md'),
            $directory->translation('title', 'de')?->file,
        );

        // "/de/blog" is an ancestor of the mirror and has no translation of its own: it is a
        // page that falls back to "blog/title.md" (section 27.6).
        $parent = $tree->directory('de/blog');

        self::assertNotNull($parent);
        self::assertSame([], $parent->translations);
        self::assertSame(['title'], array_keys($parent->fields));

        // "about" is not translated, so the German site has no version of it
        self::assertSame([], $tree->pagesFor('de/about'));
        self::assertNull($tree->directory('de/about'));

        // a mirror without a route of its own is no loss: only real directories are
        // reported as skipped, so every route of the site still matched something
        self::assertSame([], $tree->skipped);
        self::assertSame([], $tree->warnings);
    }

    /**
     * The translated file of a field never shadows the base file: the default language keeps
     * reading "title.md" while the version reads "title.de.md" (docs/spec.md, section 27.3).
     */
    public function testTranslationsAreKeptApartFromTheBaseFields(): void
    {
        $this->write('site/content/title.md', 'Home');
        $this->write('site/content/title.de.md', 'Startseite');
        $this->write('site/content/body.md', 'Body');

        $tree = $this->tree($this->rootRoute(), null, ['en', 'de']);
        $directory = $tree->directory('');

        self::assertNotNull($directory);
        self::assertSame(['body', 'title'], array_keys($directory->fields));
        self::assertSame($this->contentPath('title.md'), $directory->fields['title']->file);
        self::assertNull($directory->fields['title']->lang);
        self::assertSame(['de'], array_keys($directory->translations));
        self::assertSame('title', $directory->translations['de']['title']->name);
        self::assertSame('de', $directory->translations['de']['title']->lang);
        self::assertSame(
            $this->contentPath('title.de.md'),
            $directory->translations['de']['title']->file,
        );
        self::assertNull($directory->translation('title', 'en'));
        self::assertNull($directory->translation('title', 'fr'));
        self::assertNull($directory->translation('body', 'de'));
    }

    /**
     * The assets of a directory are copied next to the version as well, so "cover.jpg" is
     * reachable below "/de/blog/hello/" too (docs/spec.md, section 27.8).
     */
    public function testAMirrorCopiesTheAssetsOfItsDirectoryUnderThePrefix(): void
    {
        $this->write('site/content/title.md', 'Home');
        $this->write('site/content/blog/hello/title.md', 'Hello');
        $this->write('site/content/blog/hello/title.de.md', 'Hallo');
        $this->write('site/content/blog/hello/cover.jpg', 'jpeg');

        $tree = $this->tree(<<<'YAML'
            routes:
              - path: /
                blocks:
                  - { name: body }
              - path: /blog/*
                blocks:
                  - { name: body }
            YAML, null, ['en', 'de']);

        self::assertSame(
            [
                'blog/hello' => [$this->contentPath('blog/hello/cover.jpg')],
                'de/blog/hello' => [$this->contentPath('blog/hello/cover.jpg')],
            ],
            $tree->assets(),
        );
    }

    /**
     * Two pages are versions of each other when they answer the same route path and the same
     * page number; a page without a version gets an empty entry, so a switcher renders no
     * broken link (docs/spec.md, section 27.9).
     */
    public function testAlternatesPairPagesOfTheSameRouteAndPageNumber(): void
    {
        $this->write('site/content/title.md', 'Home');
        $this->write('site/content/title.de.md', 'Startseite');
        $this->write('site/content/blog/a/title.md', 'A');
        $this->write('site/content/blog/a/title.de.md', 'A DE');
        $this->write('site/content/blog/b/title.md', 'B');

        $tree = $this->tree(<<<'YAML'
            routes:
              - path: /
                blocks:
                  - { name: body }
              - path: /blog
                paginate: { per_page: 1 }
                blocks:
                  - { name: posts, path: "[]", repeat: page }
              - path: /blog/*
                blocks:
                  - { name: body }
            YAML, null, ['en', 'de']);

        self::assertSame(
            ['/blog/', '/blog/page/2/'],
            array_map(static fn(Page $page): string => $page->url(), $tree->pagesFor('blog')),
        );

        self::assertSame(['en' => '/', 'de' => '/de/'], $tree->page('/')?->alternates);
        self::assertSame(['en' => '/', 'de' => '/de/'], $tree->page('/de')?->alternates);

        // only "a" is translated, so the German blog has one page while the English blog has
        // two: the second page has no version in German
        self::assertSame(['en' => '/blog/', 'de' => '/de/blog/'], $tree->page('/blog')?->alternates);
        self::assertSame(['en' => '/blog/page/2/', 'de' => ''], $tree->pagesFor('blog')[1]->alternates);
        self::assertSame(['en' => '/blog/', 'de' => '/de/blog/'], $tree->page('/de/blog')?->alternates);
        self::assertSame(1, $tree->page('/de/blog')?->pagination?->total);

        self::assertSame(['en' => '/blog/a/', 'de' => '/de/blog/a/'], $tree->page('/blog/a')?->alternates);
        self::assertSame(['en' => '/blog/a/', 'de' => '/de/blog/a/'], $tree->page('/de/blog/a')?->alternates);
        self::assertSame(['en' => '/blog/b/', 'de' => ''], $tree->page('/blog/b')?->alternates);
    }

    /**
     * A value of a collection gets a version where at least one of its records is translated:
     * "de/tags/php" lists the German pages of the records, while a value without a translated
     * record has no version (docs/spec.md, section 27.5).
     */
    public function testCollectionValuesGetAVersionWhereARecordIsTranslated(): void
    {
        $this->write('site/content/title.md', 'Home');
        $this->write('site/content/blog/a/title.md', 'A');
        $this->write('site/content/blog/a/title.de.md', 'A DE');
        $this->write('site/content/blog/a/tags.md', 'php');
        $this->write('site/content/blog/b/title.md', 'B');
        $this->write('site/content/blog/b/tags.md', 'tools');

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
            YAML, null, ['en', 'de']);

        self::assertSame(
            ['/', '/blog/a', '/blog/b', '/de', '/de/blog/a', '/de/tags/php', '/tags/php', '/tags/tools'],
            array_map(static fn(Page $page): string => $page->path, $tree->pages),
        );

        $page = $tree->page('/de/tags/php');

        self::assertNotNull($page);
        self::assertSame('de/tags/php', $page->relative);
        self::assertSame('de/tags/php', $page->data);
        self::assertSame('/tags/php', $page->routePath());
        self::assertSame('de', $page->lang);
        self::assertSame('tags', $page->collection);
        self::assertSame('php', $page->slug);
        self::assertNull($tree->page('/de/tags/tools'));

        // no route matches "/blog" itself, so neither the base nor the mirror is a page
        self::assertSame(['/blog/'], $tree->skipped);
    }

    /**
     * "page_file" routes write an artifact of the site ("/feed", "/not-found"), not a page a
     * language could translate (docs/spec.md, section 27.7).
     */
    public function testPageFileRoutesAreNotMirrored(): void
    {
        $this->write('site/content/title.md', 'Home');
        $this->write('site/content/feed/title.md', 'Feed');
        $this->write('site/content/feed/title.de.md', 'Feed DE');

        $tree = $this->tree(<<<'YAML'
            routes:
              - path: /
                blocks:
                  - { name: body }
              - path: /feed
                page_file: feed.xml
                blocks:
                  - { name: body }
            YAML, null, ['en', 'de']);

        self::assertSame(
            ['/', '/de', '/feed'],
            array_map(static fn(Page $page): string => $page->path, $tree->pages),
        );
        self::assertNull($tree->page('/de/feed'));
        self::assertSame(['en' => '/feed.xml', 'de' => ''], $tree->page('/feed')?->alternates);
    }

    public function testRejectsADirectoryThatIsReservedForALanguage(): void
    {
        $this->write('site/content/title.md', 'Home');
        $this->write('site/content/title.de.md', 'Startseite');
        $this->write('site/content/de/title.md', 'Startseite');

        self::assertSame(
            [
                'Directory "content/de" is reserved for the language "de":'
                . ' its pages are built from "<field>.de.<ext>" files.',
            ],
            $this->errors($this->rootRoute(), null, ['en', 'de']),
        );
    }

    public function testRejectsATranslationOfTheDefaultLanguage(): void
    {
        $this->write('site/content/title.md', 'Home');
        $this->write('site/content/title.en.md', 'Home EN');

        self::assertSame(
            [
                'Invalid name "content/title.en.md": "en" is the default language'
                . ' and keeps the base files, use "content/title.md".',
            ],
            $this->errors($this->rootRoute(), null, ['en', 'de']),
        );
    }

    /**
     * A typo of a language code is far more likely than a dotted field name on a site of
     * several languages, so the message names the configured codes (section 27.9).
     */
    public function testRejectsAFieldOfAnUnknownLanguage(): void
    {
        $this->write('site/content/title.fr.md', 'Accueil');

        self::assertSame(
            [
                'Invalid name "content/title.fr.md": "fr" is not a configured language'
                . ' (languages: en, de), use "content/title-fr.md".',
            ],
            $this->errors($this->rootRoute(), null, ['en', 'de']),
        );

        // a site of one language has no language suffix at all: the dots rule of section 3.2
        // reports the name
        self::assertSame(
            [
                'Invalid name "content/title.fr.md": dots are not allowed in field names,'
                . ' use "content/title-fr.md".',
            ],
            $this->errors($this->rootRoute(), null, ['en']),
        );
    }

    public function testRejectsTwoTranslationsOfOneField(): void
    {
        $this->write('site/content/title.md', 'Home');
        $this->write('site/content/title.de.md', 'Startseite');
        $this->write('site/content/title.de.txt', 'Startseite');

        self::assertSame(
            ['Duplicate field "title.de" in "content".'],
            $this->errors($this->rootRoute(), null, ['en', 'de']),
        );
    }

    /**
     * A configured language nobody translated is not an error: the site still builds, and the
     * warning names the code so the config can lose it (docs/spec.md, section 27.2).
     */
    public function testWarnsAboutALanguageWithoutPages(): void
    {
        $this->write('site/content/title.md', 'Home');
        $this->write('site/content/body.md', 'Body');

        $tree = $this->tree(<<<'YAML'
            routes:
              - path: /
                blocks:
                  - { name: body }
              - path: /about
                blocks:
                  - { name: body }
            YAML, null, ['en', 'de', 'ru']);

        self::assertSame(
            [
                'route "/about" matched nothing',
                'language "de" has no pages',
                'language "ru" has no pages',
            ],
            $tree->warnings,
        );
        self::assertSame(['/'], array_map(static fn(Page $page): string => $page->path, $tree->pages));
    }

    private function tree(string $yaml, ?BuildCache $cache = null, array $languages = []): SiteTree
    {
        return $this->loader($cache, $languages)->load($this->schema($yaml));
    }

    /**
     * @param list<string> $languages codes of "languages"; empty for a site of one language
     */
    private function loader(?BuildCache $cache = null, array $languages = []): SiteTreeLoader
    {
        $this->directory('site/content');
        $this->directory('site/templates');

        $lines = [
            "'content_dir' => __DIR__ . '/content',",
            "'templates_dir' => __DIR__ . '/templates',",
            "'output_dir' => __DIR__ . '/../build',",
        ];

        if ($languages !== []) {
            $lines[] = "'languages' => ['" . implode("', '", $languages) . "'],";
        }

        $this->write('site/config.php', "<?php\n\nreturn [\n    " . implode("\n    ", $lines) . "\n];\n");

        return new SiteTreeLoader(SiteConfig::fromFile($this->path('site/config.php')), $cache);
    }

    private function schema(string $yaml): Schema
    {
        $this->write('site/routes.yaml', $yaml);

        return (new SchemaLoader(SiteConfig::fromFile($this->path('site/config.php'))))->load();
    }

    /**
     * @param list<string> $languages codes of "languages"
     *
     * @return list<string>
     */
    private function errors(string $yaml, ?BuildCache $cache = null, array $languages = []): array
    {
        try {
            $this->tree($yaml, $cache, $languages);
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
        return $this->path('site/content');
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
