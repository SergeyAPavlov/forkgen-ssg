<?php

declare(strict_types=1);

namespace ForkGen\Tests\Schema;

use ForkGen\Config\SiteConfig;
use ForkGen\Exceptions\ForkGenException;
use ForkGen\Schema\Schema;
use ForkGen\Schema\SchemaLoader;
use ForkGen\Tests\Support\TempDirectory;
use PHPUnit\Framework\TestCase;

final class SchemaLoaderTest extends TestCase
{
    use TempDirectory;

    protected function tearDown(): void
    {
        $this->cleanupTemporaryDirectory();
    }

    public function testLoadsVarsAndRoutes(): void
    {
        $this->write('templates/page.html', '<h1>{{ page.title }}</h1>');

        $schema = $this->load(<<<'YAML'
            vars:
              title: ForkGen demo
              author:
                name: Sergey
                posts: 3

            routes:
              - path: /
                blocks:
                  - name: head
                  - name: intro
                    template: page
              - path: /blog/**
                blocks:
                  - name: posts
                    path: "[]"
            YAML);

        self::assertSame(
            ['title' => 'ForkGen demo', 'author.name' => 'Sergey', 'author.posts' => 3],
            $schema->vars,
        );
        self::assertCount(2, $schema->routes);

        [$home, $blog] = $schema->routes;

        self::assertSame('/', $home->path);
        self::assertCount(2, $home->blocks);

        [$head, $intro] = $home->blocks;

        self::assertSame('head', $head->name);
        self::assertNull($head->template);
        self::assertSame('', $head->path);
        self::assertFalse($head->repeats);
        self::assertSame('dir.name', $head->sort);
        self::assertSame('asc', $head->order);
        self::assertSame("\n", $head->separator);
        self::assertSame('page', $intro->template);

        self::assertSame('/blog/**', $blog->path);
        self::assertTrue($blog->blocks[0]->isList);
        self::assertTrue($blog->blocks[0]->repeats);
    }

    public function testKeepsScalarTypesOfVars(): void
    {
        $schema = $this->load(<<<'YAML'
            vars:
              count: 3
              ratio: 1.5
              enabled: true
              name: demo
            routes:
              - path: /
                blocks:
                  - name: head
            YAML);

        self::assertSame(['count' => 3, 'ratio' => 1.5, 'enabled' => true, 'name' => 'demo'], $schema->vars);
    }

    public function testVarsMustBeAMap(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('"vars" must be a map');

        $this->load(<<<'YAML'
            vars: demo
            routes:
              - path: /
                blocks:
                  - name: head
            YAML);
    }

    public function testVarListLeafIsRejected(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Var "tags" in');

        $this->load(<<<'YAML'
            vars:
              tags:
                - a
                - b
            routes:
              - path: /
                blocks:
                  - name: head
            YAML);
    }

    public function testVarNullIsRejected(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('must not be null');

        $this->load(<<<'YAML'
            vars:
              title: null
            routes:
              - path: /
                blocks:
                  - name: head
            YAML);
    }

    public function testInvalidVarNameIsRejected(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Invalid var name "Title"');

        $this->load(<<<'YAML'
            vars:
              Title: demo
            routes:
              - path: /
                blocks:
                  - name: head
            YAML);
    }

    public function testVarReservedByABuiltInValueIsRejected(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Variable "base_path" in');

        $this->load(<<<'YAML'
            vars:
              base_path: /my-site/
            routes:
              - path: /
                blocks:
                  - name: head
            YAML);
    }

    /**
     * "site.assets_url" is a built-in value as well, so a var of the same name would be
     * shadowed (docs/spec.md, section 22.4).
     */
    public function testAssetsUrlVarIsReservedEvenWithoutAssetsDir(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Variable "assets_url" in');

        $this->load(<<<'YAML'
            vars:
              assets_url: /cdn/static/
            routes:
              - path: /
                blocks:
                  - name: head
            YAML);
    }

    /**
     * "data" is the prefix of the data values of section 37 (2.0): a var "data" would be
     * shadowed by "data.<path>", so it is rejected with a message of its own.
     */
    public function testDataVarIsReserved(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage(sprintf(
            'Variable "data" in "%s" is reserved by the built-in values "data.*".',
            $this->path('routes.yaml'),
        ));

        $this->load(<<<'YAML'
            vars:
              data:
                faq: text
            routes:
              - path: /
                blocks:
                  - name: head
            YAML);
    }

    public function testUnknownTopLevelKeyIsRejected(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Unknown key "tittle"');

        $this->load(<<<'YAML'
            tittle: Demo
            routes:
              - path: /
                blocks:
                  - name: head
            YAML);
    }

    public function testRoutesAreRequired(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('requires a non-empty list "routes"');

        $this->load('vars:
  title: Demo
');
    }

    public function testRoutesMustBeAList(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('"routes" must be a list');

        $this->load(<<<'YAML'
            routes:
              home: /
            YAML);
    }

    public function testEmptyRoutesAreRejected(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('requires a non-empty list "routes"');

        $this->load(<<<'YAML'
            routes: []
            YAML);
    }

    public function testRouteEntryMustBeAMap(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Route #1 in');

        $this->load(<<<'YAML'
            routes:
              - head
            YAML);
    }

    public function testRouteRequiresPath(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('requires a non-empty string "path"');

        $this->load(<<<'YAML'
            routes:
              - blocks:
                  - name: head
            YAML);
    }

    public function testInvalidRoutePathIsRejected(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Invalid route path "blog/*": must start with "/".');

        $this->load(<<<'YAML'
            routes:
              - path: blog/*
                blocks:
                  - name: head
            YAML);
    }

    public function testRoutePathIsNormalized(): void
    {
        $schema = $this->load(<<<'YAML'
            routes:
              - path: /blog/
                blocks:
                  - name: head
            YAML);

        self::assertSame('/blog', $schema->routes[0]->path);
    }

    public function testUnknownRouteKeyIsRejected(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Unknown key "blocs" in route "/".');

        $this->load(<<<'YAML'
            routes:
              - path: /
                blocs:
                  - name: head
            YAML);
    }

    public function testRouteWithoutBlocksIsRejected(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Route "/blog/**" has no blocks.');

        $this->load(<<<'YAML'
            routes:
              - path: /blog/**
            YAML);
    }

    public function testBlocksMustBeAList(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('"blocks" must be a list');

        $this->load(<<<'YAML'
            routes:
              - path: /
                blocks:
                  name: head
            YAML);
    }

    public function testBlockEntryMustBeAMap(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Block #1 in route "/" must be a map.');

        $this->load(<<<'YAML'
            routes:
              - path: /
                blocks:
                  - head
            YAML);
    }

    public function testBlockRequiresName(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Block #1 in route "/" requires a non-empty string "name".');

        $this->load(<<<'YAML'
            routes:
              - path: /
                blocks:
                  - template: page
            YAML);
    }

    public function testReservedBlockNameIsRejected(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Block name "page" is reserved in route "/".');

        $this->load(<<<'YAML'
            routes:
              - path: /
                blocks:
                  - name: page
            YAML);
    }

    /**
     * "data" is reserved like "page" and "block" (section 37.5): a block of that name would
     * collide with the built-in values "data.<path>".
     */
    public function testDataIsAReservedBlockName(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Block name "data" is reserved in route "/".');

        $this->load(<<<'YAML'
            routes:
              - path: /
                blocks:
                  - name: data
            YAML);
    }

    public function testDuplicateBlockNameIsRejected(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Duplicate block name "head" in route "/".');

        $this->load(<<<'YAML'
            routes:
              - path: /
                blocks:
                  - name: head
                  - name: head
            YAML);
    }

    public function testInvalidBlockNameIsRejected(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Invalid block name "Head" in route "/".');

        $this->load(<<<'YAML'
            routes:
              - path: /
                blocks:
                  - name: Head
            YAML);
    }

    public function testUnknownBlockKeyIsRejected(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Unknown key "templete" in block "head" of route "/blog/**".');

        $this->load(<<<'YAML'
            routes:
              - path: /blog/**
                blocks:
                  - name: head
                    templete: site-head
            YAML);
    }

    public function testBlockPathFormsAreNormalized(): void
    {
        $schema = $this->load(<<<'YAML'
            routes:
              - path: /blog/**
                blocks:
                  - name: same
                  - name: nested
                    path: "./shared/"
                  - name: parent
                    path: "../common"
                  - name: root
                    path: "/_shared"
                  - name: items
                    path: "[]"
            YAML);

        [$same, $nested, $parent, $root, $items] = $schema->routes[0]->blocks;

        self::assertSame('', $same->path);
        self::assertFalse($same->isList);
        self::assertSame('shared', $nested->path);
        self::assertSame('../common', $parent->path);
        self::assertSame('/_shared', $root->path);
        self::assertSame('', $items->path);
        self::assertTrue($items->isList);
        self::assertTrue($items->repeats);
    }

    public function testBlockPathRejectsBackslashes(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('must use "/" as the separator');

        $this->load(<<<'YAML'
            routes:
              - path: /
                blocks:
                  - name: nested
                    path: 'a\b'
            YAML);
    }

    public function testBlockPathCannotEscapeTheContentRoot(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('path "/.." escapes the content root');

        $this->load(<<<'YAML'
            routes:
              - path: /
                blocks:
                  - name: parent
                    path: "/.."
            YAML);
    }

    public function testBlockPathRejectsInvalidDirectoryNames(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('contains an invalid directory name "Bad"');

        $this->load(<<<'YAML'
            routes:
              - path: /
                blocks:
                  - name: nested
                    path: "Bad"
            YAML);
    }

    public function testRepeatRequiresAListPath(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('requires a list path ("[]")');

        $this->load(<<<'YAML'
            routes:
              - path: /blog/**
                blocks:
                  - name: posts
                    path: posts
                    repeat: all
            YAML);
    }

    public function testRepeatRangeIsParsed(): void
    {
        $schema = $this->load(<<<'YAML'
            routes:
              - path: /blog/**
                blocks:
                  - name: posts
                    path: "[]"
                    repeat: "range[2:3]"
            YAML);

        $posts = $schema->routes[0]->blocks[0];

        self::assertTrue($posts->repeats);
        self::assertSame([2, 3], $posts->range);
    }

    public function testInvalidRepeatFormIsRejected(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('invalid repeat "range[0:2]"');

        $this->load(<<<'YAML'
            routes:
              - path: /blog/**
                blocks:
                  - name: posts
                    path: "[]"
                    repeat: "range[0:2]"
            YAML);
    }

    public function testRepeaterKeysRequireRepeat(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('"sort" requires a repeat block');

        $this->load(<<<'YAML'
            routes:
              - path: /blog/**
                blocks:
                  - name: posts
                    sort: date
            YAML);
    }

    /**
     * "page_file" of docs/spec.md, section 24.1: the page is written to that file of the
     * output root, so a feed and a 404 page are pages like any other.
     */
    public function testPageFileIsParsed(): void
    {
        $schema = $this->load(<<<'YAML'
            routes:
              - path: /feed
                page_file: feed.xml
                blocks:
                  - { name: items }
              - path: /not-found
                page_file: 404.html
                blocks:
                  - { name: title }
              - path: /about
                blocks:
                  - { name: title }
            YAML);

        [$feed, $notFound, $about] = $schema->routes;

        self::assertSame('feed.xml', $feed->pageFile);
        self::assertSame('404.html', $notFound->pageFile);
        self::assertNull($about->pageFile);
    }

    public function testPageFileMustBeANonEmptyString(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Route "/feed": "page_file" must be a non-empty string.');

        $this->load(<<<'YAML'
            routes:
              - path: /feed
                page_file: 42
                blocks:
                  - { name: items }
            YAML);
    }

    public function testPageFileMustBeASingleFileName(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage(
            'Invalid "page_file" "../404.html" in route "/not-found": only lowercase letters, digits, ".", "-" and "_" are allowed, and the name must start with a lowercase letter or a digit.',
        );

        $this->load(<<<'YAML'
            routes:
              - path: /not-found
                page_file: ../404.html
                blocks:
                  - { name: title }
            YAML);
    }

    public function testPageFileMustBeLowercase(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Invalid "page_file" "Feed.XML" in route "/feed"');

        $this->load(<<<'YAML'
            routes:
              - path: /feed
                page_file: Feed.XML
                blocks:
                  - { name: items }
            YAML);
    }

    public function testPageFileCannotBeCombinedWithPaginate(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage(
            'Route "/blog": "page_file" cannot be combined with "paginate" (a paginated route writes one directory per page).',
        );

        $this->load(<<<'YAML'
            routes:
              - path: /blog
                page_file: blog.xml
                paginate: { per_page: 2 }
                blocks:
                  - name: posts
                    path: "[]"
                    repeat: page
            YAML);
    }

    public function testPaginateAndRepeatPageAreParsed(): void
    {
        $this->write('templates/post-list.html', '{{ items }}');

        $schema = $this->load(<<<'YAML'
            routes:
              - path: /
                blocks:
                  - name: head
              - path: /blog
                paginate: { per_page: 2 }
                blocks:
                  - name: posts
                    path: "[]"
                    repeat: page
                    sort: date
                    order: desc
                    wrap: post-list
            YAML);

        [$home, $blog] = $schema->routes;

        self::assertNull($home->perPage);
        self::assertSame(2, $blog->perPage);

        $posts = $blog->blocks[0];

        self::assertTrue($posts->repeats);
        self::assertTrue($posts->paginated);
        self::assertNull($posts->range);
        self::assertSame('date', $posts->sort);
        self::assertSame('desc', $posts->order);
        self::assertSame('post-list', $posts->wrap);
    }

    public function testRepeatPageRequiresAPaginate(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Block "posts" in route "/blog": repeat: page requires paginate.');

        $this->load(<<<'YAML'
            routes:
              - path: /blog
                blocks:
                  - name: posts
                    path: "[]"
                    repeat: page
            YAML);
    }

    public function testPaginateRequiresARepeatPageBlock(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Route "/blog": paginate requires exactly one block with repeat: page.');

        $this->load(<<<'YAML'
            routes:
              - path: /blog
                paginate: { per_page: 2 }
                blocks:
                  - name: posts
                    path: "[]"
                    repeat: all
            YAML);
    }

    public function testDuplicateRepeatPageBlockIsRejected(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Duplicate repeat: page block "more" in route "/blog".');

        $this->load(<<<'YAML'
            routes:
              - path: /blog
                paginate: { per_page: 2 }
                blocks:
                  - name: posts
                    path: "[]"
                    repeat: page
                  - name: more
                    path: "[]"
                    repeat: page
            YAML);
    }

    public function testRepeatPageRequiresAListPath(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('requires a list path ("[]")');

        $this->load(<<<'YAML'
            routes:
              - path: /blog
                paginate: { per_page: 2 }
                blocks:
                  - name: posts
                    path: posts
                    repeat: page
            YAML);
    }

    public function testPaginateRequiresPerPage(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Route "/blog": "paginate" requires "per_page".');

        $this->load(<<<'YAML'
            routes:
              - path: /blog
                paginate: {}
                blocks:
                  - name: posts
                    path: "[]"
                    repeat: page
            YAML);
    }

    public function testPerPageMustBeAPositiveInteger(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Invalid pagination: per_page must be a positive integer.');

        $this->load(<<<'YAML'
            routes:
              - path: /blog
                paginate: { per_page: 0 }
                blocks:
                  - name: posts
                    path: "[]"
                    repeat: page
            YAML);
    }

    public function testPaginateMustBeAMap(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Route "/blog": "paginate" must be a map.');

        $this->load(<<<'YAML'
            routes:
              - path: /blog
                paginate: 2
                blocks:
                  - name: posts
                    path: "[]"
                    repeat: page
            YAML);
    }

    public function testUnknownPaginateKeyIsRejected(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Unknown key "limit" in paginate of route "/blog".');

        $this->load(<<<'YAML'
            routes:
              - path: /blog
                paginate: { per_page: 2, limit: 1 }
                blocks:
                  - name: posts
                    path: "[]"
                    repeat: page
            YAML);
    }

    public function testInvalidOrderIsRejected(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('invalid order "up"');

        $this->load(<<<'YAML'
            routes:
              - path: /blog/**
                blocks:
                  - name: posts
                    path: "[]"
                    repeat: all
                    order: up
            YAML);
    }

    public function testInvalidSortKeyIsRejected(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Sort key "item.date" is not supported');

        $this->load(<<<'YAML'
            routes:
              - path: /blog/**
                blocks:
                  - name: posts
                    path: "[]"
                    repeat: all
                    sort: item.date
            YAML);
    }

    public function testSeparatorMustBeAString(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('"separator" must be a string');

        $this->load(<<<'YAML'
            routes:
              - path: /blog/**
                blocks:
                  - name: posts
                    path: "[]"
                    repeat: all
                    separator: 5
            YAML);
    }

    public function testMissingTemplateIsRejected(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Template "nope" was not found in');

        $this->load(<<<'YAML'
            routes:
              - path: /
                blocks:
                  - name: head
                    template: nope
            YAML);
    }

    public function testTemplateExtensionIsRejected(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Template name must omit the extension: "post-item".');

        $this->load(<<<'YAML'
            routes:
              - path: /
                blocks:
                  - name: head
                    template: post-item.html
            YAML);
    }

    public function testNestedTemplateIsAccepted(): void
    {
        $this->write('templates/partials/item.html', '<li>{{ item.title }}</li>');

        $schema = $this->load(<<<'YAML'
            routes:
              - path: /
                blocks:
                  - name: head
                    template: partials/item
            YAML);

        self::assertSame('partials/item', $schema->routes[0]->blocks[0]->template);
    }

    public function testInvalidTemplateNameIsRejected(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Invalid template name "../secret"');

        $this->load(<<<'YAML'
            routes:
              - path: /
                blocks:
                  - name: head
                    template: ../secret
            YAML);
    }

    public function testMissingWrapperTemplateIsRejected(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Template "post-list" was not found in');

        $this->load(<<<'YAML'
            routes:
              - path: /blog/**
                blocks:
                  - name: posts
                    path: "[]"
                    repeat: all
                    wrap: post-list
            YAML);
    }

    public function testMissingIncludeTemplateIsRejected(): void
    {
        $this->write('templates/page.html', '<main>{{ include "partials/site-head" }}</main>');

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Unknown include template "partials/site-head" (from "page").');

        $this->load(<<<'YAML'
            routes:
              - path: /
                blocks:
                  - { name: hero, template: page }
            YAML);
    }

    public function testIncludeWithInvalidNameIsRejected(): void
    {
        $this->write('templates/page.html', '<main>{{ include "../secret" }}</main>');

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Invalid include "../secret" in template "page".');

        $this->load(<<<'YAML'
            routes:
              - path: /
                blocks:
                  - { name: hero, template: page }
            YAML);
    }

    public function testIncludeWithExtensionIsRejected(): void
    {
        $this->write('templates/page.html', '{{ include "partials/site-head.html" }}');

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Invalid include "partials/site-head.html" in template "page".');

        $this->load(<<<'YAML'
            routes:
              - path: /
                blocks:
                  - { name: hero, template: page }
            YAML);
    }

    public function testExistingIncludeTemplateIsAccepted(): void
    {
        $this->write('templates/partials/site-head.html', '<head>{{ site.title }}</head>');
        $this->write('templates/page.html', '{{ include "partials/site-head" }}');

        $schema = $this->load(<<<'YAML'
            routes:
              - path: /
                blocks:
                  - { name: hero, template: page }
            YAML);

        self::assertSame('page', $schema->routes[0]->blocks[0]->template);
    }

    public function testEscapedIncludeIsNotValidated(): void
    {
        $this->write('templates/page.html', '\{{ include "partials/site-head" }}');

        $schema = $this->load(<<<'YAML'
            routes:
              - path: /
                blocks:
                  - { name: hero, template: page }
            YAML);

        self::assertSame('page', $schema->routes[0]->blocks[0]->template);
    }

    public function testMissingRoutesFileIsRejected(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Routes file');

        (new SchemaLoader($this->config()))->load();
    }

    public function testBrokenYamlIsRejected(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Cannot parse');

        $this->load("routes: [\n");
    }

    public function testEmptyBlocksListIsRejected(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Route "/blog/**" has no blocks.');

        $this->load(<<<'YAML'
            routes:
              - path: /blog/**
                blocks: []
            YAML);
    }

    public function testEmptyFileIsRejected(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('requires a non-empty list "routes"');

        $this->load('');
    }

    public function testDuplicateRouteBecomesAWarning(): void
    {
        $schema = $this->load(<<<'YAML'
            routes:
              - path: /blog/
                blocks:
                  - name: head
              - path: /blog
                blocks:
                  - name: intro
            YAML);

        self::assertCount(2, $schema->routes);
        self::assertSame(
            ['duplicate route "/blog": the second definition is unreachable'],
            $schema->warnings,
        );
    }

    public function testCollectsEveryErrorIntoOneMessage(): void
    {
        try {
            $this->load(<<<'YAML'
                routes:
                  - path: /
                    blocks:
                      - name: page
                        templete: x
                YAML);

            self::fail('Expected a ForkGenException.');
        } catch (ForkGenException $error) {
            self::assertStringContainsString('Block name "page" is reserved', $error->getMessage());
            self::assertStringContainsString('Unknown key "templete"', $error->getMessage());
            self::assertCount(2, explode(PHP_EOL, $error->getMessage()));
        }
    }

    /**
     * Collections of docs/spec.md, section 26.4: a map of descriptions, a route that
     * generates one page per value and never matches a directory.
     */
    public function testLoadsCollectionsAndTheirRoutes(): void
    {
        $schema = $this->load(<<<'YAML'
            collections:
              tags:
                source: /blog/*
                field: tags
              archive:
                source: /blog/*
                field: date
                group: month
            routes:
              - path: /tags/*
                collection: tags
                blocks:
                  - { name: posts, collection: tags, repeat: all, sort: date, order: desc }
              - path: /archive/*/*
                collection: archive
                paginate:
                  per_page: 5
                blocks:
                  - { name: posts, collection: archive, repeat: page }
            YAML);

        self::assertSame(['tags', 'archive'], array_keys($schema->collections));
        self::assertSame('/blog/*', $schema->collections['tags']->source);
        self::assertSame('tags', $schema->collections['tags']->field);
        self::assertNull($schema->collections['tags']->group);
        self::assertSame('month', $schema->collections['archive']->group);
        self::assertSame(1, $schema->collections['tags']->segments());
        self::assertSame(2, $schema->collections['archive']->segments());

        [$tags, $archive] = $schema->routes;

        self::assertSame('tags', $tags->collection);
        self::assertNull($tags->perPage);
        self::assertSame('tags', $tags->blocks[0]->collection);
        self::assertTrue($tags->blocks[0]->repeats);
        self::assertSame('archive', $archive->collection);
        self::assertSame(5, $archive->perPage);
        self::assertTrue($archive->blocks[0]->paginated);

        self::assertSame($tags, $schema->collectionRoute('tags'));
        self::assertSame($archive, $schema->collectionRoute('archive'));
        self::assertNull($schema->collectionRoute('missing'));
        self::assertNull($schema->routeFor('/tags/php'));
    }

    public function testUnknownCollectionInARouteIsRejected(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Unknown collection "tagz" in route "/tags/*".');

        $this->load(<<<'YAML'
            collections:
              tags:
                source: /blog/*
                field: tags
            routes:
              - path: /tags/*
                collection: tagz
                blocks:
                  - { name: body }
            YAML);
    }

    public function testUnknownCollectionInABlockIsRejected(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Unknown collection "tagz" in block "posts" of route "/tags/*".');

        $this->load(<<<'YAML'
            collections:
              tags:
                source: /blog/*
                field: tags
            routes:
              - path: /tags/*
                collection: tags
                blocks:
                  - { name: posts, collection: tagz, repeat: all }
            YAML);
    }

    public function testCollectionRequiresField(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Collection "tags" must declare "field".');

        $this->load(<<<'YAML'
            collections:
              tags:
                source: /blog/*
            routes:
              - path: /
                blocks:
                  - { name: body }
            YAML);
    }

    public function testCollectionRequiresSource(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Collection "tags" must declare "source".');

        $this->load(<<<'YAML'
            collections:
              tags:
                field: tags
            routes:
              - path: /
                blocks:
                  - { name: body }
            YAML);
    }

    public function testCollectionWithAnUnknownKeyIsRejected(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Unknown key "colour" in collection "tags".');

        $this->load(<<<'YAML'
            collections:
              tags:
                source: /blog/*
                field: tags
                colour: red
            routes:
              - path: /
                blocks:
                  - { name: body }
            YAML);
    }

    public function testCollectionDeclaresValuesWithoutRecords(): void
    {
        $schema = $this->load(<<<'YAML'
            collections:
              tags:
                source: /blog/*
                field: tags
                values: [Депутаты, 2017]
            routes:
              - path: /tags/*
                collection: tags
                blocks:
                  - { name: posts, collection: tags, repeat: all }
            YAML);

        self::assertSame(['Депутаты', '2017'], $schema->collections['tags']->values);
    }

    public function testValuesWithAGroupAreRejected(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Collection "archive" with "group" cannot declare "values".');

        $this->load(<<<'YAML'
            collections:
              archive:
                source: /blog/*
                field: date
                group: month
                values: [2026]
            routes:
              - path: /archive/*/*
                collection: archive
                blocks:
                  - { name: posts, collection: archive, repeat: all }
            YAML);
    }

    public function testValuesMustBeAList(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Collection "tags": "values" must be a list.');

        $this->load(<<<'YAML'
            collections:
              tags:
                source: /blog/*
                field: tags
                values: php
            routes:
              - path: /tags/*
                collection: tags
                blocks:
                  - { name: posts, collection: tags, repeat: all }
            YAML);
    }

    public function testValuesEntriesMustBeNonEmptyStrings(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Collection "tags": "values" entries must be non-empty strings.');

        $this->load(<<<'YAML'
            collections:
              tags:
                source: /blog/*
                field: tags
                values: [php, " "]
            routes:
              - path: /tags/*
                collection: tags
                blocks:
                  - { name: posts, collection: tags, repeat: all }
            YAML);
    }

    public function testInvalidCollectionGroupIsRejected(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage(
            'Invalid "group" "week" in collection "archive": expected "month" or "year".',
        );

        $this->load(<<<'YAML'
            collections:
              archive:
                source: /blog/*
                field: date
                group: week
            routes:
              - path: /
                blocks:
                  - { name: body }
            YAML);
    }

    public function testInvalidCollectionNameIsRejected(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Invalid collection name "Tags"');

        $this->load(<<<'YAML'
            collections:
              Tags:
                source: /blog/*
                field: tags
            routes:
              - path: /
                blocks:
                  - { name: body }
            YAML);
    }

    /**
     * The number of "*" is the form of the value: one segment for tags and years, two for
     * a month, and a collection route is never a tree (section 26.4).
     */
    public function testCollectionRouteNeedsOneWildcardPerValueSegment(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage(
            'Route "/archive/*" generates collection "archive" with "group: month" and must have 2 wildcard segments.',
        );

        $this->load(<<<'YAML'
            collections:
              archive:
                source: /blog/*
                field: date
                group: month
            routes:
              - path: /archive/*
                collection: archive
                blocks:
                  - { name: posts, collection: archive, repeat: all }
            YAML);
    }

    public function testCollectionRouteRejectsADeepWildcard(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Route "/tags/**" generates collection "tags": "**" is not allowed.');

        $this->load(<<<'YAML'
            collections:
              tags:
                source: /blog/*
                field: tags
            routes:
              - path: /tags/**
                collection: tags
                blocks:
                  - { name: posts, collection: tags, repeat: all }
            YAML);
    }

    public function testCollectionRouteRejectsPageFile(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage(
            'Route "/tags/*" generates collection "tags" and must not have "page_file".',
        );

        $this->load(<<<'YAML'
            collections:
              tags:
                source: /blog/*
                field: tags
            routes:
              - path: /tags/*
                collection: tags
                page_file: tags.html
                blocks:
                  - { name: posts, collection: tags, repeat: all }
            YAML);
    }

    public function testCollectionBlockWithPathIsRejected(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage(
            'Block "posts" of route "/tags/*" has "collection" and "path"; choose one.',
        );

        $this->load(<<<'YAML'
            collections:
              tags:
                source: /blog/*
                field: tags
            routes:
              - path: /tags/*
                collection: tags
                blocks:
                  - { name: posts, collection: tags, path: "[]", repeat: all }
            YAML);
    }

    public function testCollectionBlockWithoutRepeatIsRejected(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Block "posts" of route "/tags/*" has "collection" without "repeat".');

        $this->load(<<<'YAML'
            collections:
              tags:
                source: /blog/*
                field: tags
            routes:
              - path: /tags/*
                collection: tags
                blocks:
                  - { name: posts, collection: tags }
            YAML);
    }

    public function testOneCollectionCannotFeedTwoRoutes(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Collection "tags" is used by more than one route.');

        $this->load(<<<'YAML'
            collections:
              tags:
                source: /blog/*
                field: tags
            routes:
              - path: /tags/*
                collection: tags
                blocks:
                  - { name: posts, collection: tags, repeat: all }
              - path: /labels/*
                collection: tags
                blocks:
                  - { name: posts, collection: tags, repeat: all }
            YAML);
    }

    private function config(): SiteConfig
    {
        $this->directory('content');
        $this->directory('templates');

        return new SiteConfig(
            contentDir: $this->path('content'),
            templatesDir: $this->path('templates'),
            outputDir: $this->path('build'),
            routesFile: $this->path('routes.yaml'),
        );
    }

    private function load(string $yaml): Schema
    {
        $this->write('routes.yaml', $yaml);

        return (new SchemaLoader($this->config()))->load();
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
