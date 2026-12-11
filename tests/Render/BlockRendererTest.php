<?php

declare(strict_types=1);

namespace ForkGen\Tests\Render;

use ForkGen\Content\Page;
use ForkGen\Render\BlockRenderException;

/**
 * Blocks and repeaters of docs/spec.md, sections 5, 7 and 9: field blocks, template
 * blocks, path forms, sorting, range, separator, wrap, empty and the failed-block report.
 */
final class BlockRendererTest extends RenderTestCase
{
    public function testFieldBlockRendersTheFieldOfThePageDirectory(): void
    {
        $this->writeField('blog/hello', 'body.md', "# Hello\n");
        $route = $this->route('/blog/hello');

        self::assertSame(
            "<h1>Hello</h1>\n",
            $this->blockRenderer()->render($route, $route->blocks[0], $this->page('/blog/hello'), 1)
        );
    }

    public function testRelativePathUsesThePageDirectory(): void
    {
        $this->writeField('blog/hello', 'title.md', 'Hello');
        $this->writeField('blog/_shared', 'body.md', "# Shared\n");
        $this->writeRoutes(<<<'YAML'
            routes:
              - path: /blog/**
                blocks:
                  - { name: body, path: ../_shared }
            YAML);

        $route = $this->route('/blog/hello');

        self::assertSame(
            "<h1>Shared</h1>\n",
            $this->blockRenderer()->render($route, $route->blocks[0], $this->page('/blog/hello'), 1)
        );
    }

    public function testAbsolutePathStartsAtTheContentRoot(): void
    {
        $this->writeField('blog/hello', 'title.md', 'Hello');
        $this->writeField('_shared', 'intro.md', "Shared intro\n");
        $this->writeRoutes(<<<'YAML'
            routes:
              - path: /blog/**
                blocks:
                  - { name: intro, path: /_shared }
            YAML);

        $route = $this->route('/blog/hello');

        self::assertSame(
            "<p>Shared intro</p>\n",
            $this->blockRenderer()->render($route, $route->blocks[0], $this->page('/blog/hello'), 1)
        );
    }

    public function testTemplateBlockSeesTheFieldsOfTheBlockDirectory(): void
    {
        $this->writeField('blog/hello', 'title.md', 'Hello');
        $this->writeTemplate('site-head', '<h1>{{ title|text }}</h1>');
        $this->writeRoutes(<<<'YAML'
            routes:
              - path: /blog/**
                blocks:
                  - { name: head, template: site-head }
            YAML);

        $route = $this->route('/blog/hello');

        self::assertSame(
            '<h1>Hello</h1>',
            $this->blockRenderer()->render($route, $route->blocks[0], $this->page('/blog/hello'), 1)
        );
    }

    /**
     * The fields of a page come from its data directory, while "page.url" follows the model
     * path: the pair that a language version will use (docs/spec.md, section 26.1).
     */
    public function testPageRendersTheDataDirectoryAndKeepsTheModelUrl(): void
    {
        $this->writeField('blog/hello', 'title.md', 'Hello');
        $this->writeTemplate('pair', '{{ title|text }} {{ page.url }}');
        $this->writeRoutes(<<<'YAML'
            vars:
              base_url: https://example.test
            routes:
              - path: /blog/**
                blocks:
                  - { name: pair, template: pair }
            YAML);

        $route = $this->route('/blog/hello');
        $page = new Page('/en/blog/hello', 'en/blog/hello', 'content/blog/hello', data: 'blog/hello');

        self::assertSame(
            'Hello https://example.test/en/blog/hello/',
            $this->blockRenderer()->render($route, $route->blocks[0], $page, 1)
        );
    }

    public function testPathEscapingTheContentRootThrows(): void
    {
        $this->writeField('blog/hello', 'title.md', 'Hello');
        $this->writeRoutes(<<<'YAML'
            routes:
              - path: /blog/**
                blocks:
                  - { name: body, path: ../../../shared }
            YAML);

        $route = $this->route('/blog/hello');

        try {
            $this->blockRenderer()->render($route, $route->blocks[0], $this->page('/blog/hello'), 1);

            self::fail('Expected a BlockRenderException.');
        } catch (BlockRenderException $error) {
            self::assertSame(1, $error->blockNumber);
            self::assertSame('body', $error->blockName);
            self::assertSame(
                'Block "body" in route "/blog/**": path "../../../shared" escapes the content root.',
                $error->getMessage()
            );
        }
    }

    public function testRepeaterRendersSubdirectoriesInNameOrder(): void
    {
        $this->writeField('blog/hello', 'title.md', 'Hello');
        $this->writeField('blog/bye', 'title.md', 'Bye');
        $this->writeTemplate('post-item', '<a href="{{ dir.url }}">{{ title|text }}</a>');
        $this->writeRoutes(<<<'YAML'
            routes:
              - path: /blog/**
                blocks:
                  - { name: posts, path: "[]", repeat: all, template: post-item }
            YAML);

        $route = $this->route('/blog');

        self::assertSame(
            '<a href="/blog/bye/">Bye</a>' . "\n" . '<a href="/blog/hello/">Hello</a>',
            $this->blockRenderer()->render($route, $route->blocks[0], $this->page('/blog'), 1)
        );
    }

    public function testSeparatorJoinsFragmentsAndWrapperReceivesItemsAndCount(): void
    {
        $this->writeField('blog/hello', 'title.md', 'Hello');
        $this->writeField('blog/bye', 'title.md', 'Bye');
        $this->writeTemplate('post-item', '{{ title|text }}');
        $this->writeTemplate('post-list', '<ul data-count="{{ count }}" data-page="{{ page.dir.name }}">{{ items }}</ul>');
        $this->writeRoutes(<<<'YAML'
            routes:
              - path: /blog/**
                blocks:
                  - { name: posts, path: "[]", repeat: all, template: post-item, separator: ", ", wrap: post-list }
            YAML);

        $route = $this->route('/blog');

        self::assertSame(
            '<ul data-count="2" data-page="blog">Bye, Hello</ul>',
            $this->blockRenderer()->render($route, $route->blocks[0], $this->page('/blog'), 1)
        );
    }

    public function testEmptyListRendersNothingWithoutEmptyTemplate(): void
    {
        $this->writeField('blog/hello', 'title.md', 'Hello');
        $this->writeTemplate('post-item', '{{ title|text }}');
        $this->writeRoutes(<<<'YAML'
            routes:
              - path: /blog/**
                blocks:
                  - { name: posts, path: "[]", repeat: all, template: post-item }
            YAML);

        $route = $this->route('/blog/hello');

        self::assertSame(
            '',
            $this->blockRenderer()->render($route, $route->blocks[0], $this->page('/blog/hello'), 1)
        );
    }

    public function testEmptyListRendersTheEmptyTemplateWithCountZero(): void
    {
        $this->writeField('blog/hello', 'title.md', 'Hello');
        $this->writeTemplate('post-item', '{{ title|text }}');
        $this->writeTemplate('post-list', '<ul>{{ items }}</ul>');
        $this->writeTemplate('post-empty', '<p>No posts yet: {{ count }}</p>');
        $this->writeRoutes(<<<'YAML'
            routes:
              - path: /blog/**
                blocks:
                  - { name: posts, path: "[]", repeat: all, template: post-item, wrap: post-list, empty: post-empty }
            YAML);

        $route = $this->route('/blog/hello');

        self::assertSame(
            '<p>No posts yet: 0</p>',
            $this->blockRenderer()->render($route, $route->blocks[0], $this->page('/blog/hello'), 1)
        );
    }

    public function testRangeIsOneBasedInclusiveAndClamped(): void
    {
        foreach (['p1', 'p2', 'p3'] as $item) {
            $this->writeField('blog/' . $item, 'title.md', $item);
        }

        $this->writeTemplate('post-item', '{{ dir.name }}');
        $this->writeRoutes(<<<'YAML'
            routes:
              - path: /blog/**
                blocks:
                  - { name: posts, path: "[]", repeat: "range[2:99]", template: post-item, separator: "," }
                  - { name: none, path: "[]", repeat: "range[3:1]", template: post-item }
            YAML);

        $route = $this->route('/blog');
        $renderer = $this->blockRenderer();
        $page = $this->page('/blog');

        self::assertSame('p2,p3', $renderer->render($route, $route->blocks[0], $page, 1));
        self::assertSame('', $renderer->render($route, $route->blocks[1], $page, 2));
    }

    public function testOrderDescReversesTheSortKey(): void
    {
        $this->writeField('blog/hello', 'date.md', '2026-01-02');
        $this->writeField('blog/bye', 'date.md', '2026-02-03');
        $this->writeTemplate('post-item', '{{ dir.name }}');
        $this->writeRoutes(<<<'YAML'
            routes:
              - path: /blog/**
                blocks:
                  - { name: posts, path: "[]", repeat: all, sort: date, order: desc, template: post-item, separator: "," }
            YAML);

        $route = $this->route('/blog');

        self::assertSame(
            'bye,hello',
            $this->blockRenderer()->render($route, $route->blocks[0], $this->page('/blog'), 1)
        );
    }

    public function testNumericSortKeysCompareAsNumbers(): void
    {
        $this->writeField('blog/a', 'weight.md', '9');
        $this->writeField('blog/b', 'weight.md', '10');
        $this->writeTemplate('post-item', '{{ dir.name }}');
        $this->writeRoutes(<<<'YAML'
            routes:
              - path: /blog/**
                blocks:
                  - { name: posts, path: "[]", repeat: all, sort: weight, template: post-item, separator: "," }
            YAML);

        $route = $this->route('/blog');

        self::assertSame(
            'a,b',
            $this->blockRenderer()->render($route, $route->blocks[0], $this->page('/blog'), 1)
        );
    }

    public function testTiesAreBrokenByDirectoryNameAscending(): void
    {
        $this->writeField('blog/a', 'date.md', '2026-01-02');
        $this->writeField('blog/b', 'date.md', '2026-01-02');
        $this->writeTemplate('post-item', '{{ dir.name }}');
        $this->writeRoutes(<<<'YAML'
            routes:
              - path: /blog/**
                blocks:
                  - { name: posts, path: "[]", repeat: all, sort: date, order: desc, template: post-item, separator: "," }
            YAML);

        $route = $this->route('/blog');

        self::assertSame(
            'a,b',
            $this->blockRenderer()->render($route, $route->blocks[0], $this->page('/blog'), 1)
        );
    }

    public function testServiceDirectoriesAreNeverItems(): void
    {
        $this->writeField('blog/a', 'title.md', 'A');
        $this->writeField('blog/_drafts', 'title.md', 'Draft');
        $this->writeTemplate('post-item', '{{ dir.name }}');
        $this->writeRoutes(<<<'YAML'
            routes:
              - path: /blog/**
                blocks:
                  - { name: posts, path: "[]", repeat: all, template: post-item }
            YAML);

        $route = $this->route('/blog');

        self::assertSame(
            'a',
            $this->blockRenderer()->render($route, $route->blocks[0], $this->page('/blog'), 1)
        );
    }

    public function testItemBuiltinsInsideTheRepeater(): void
    {
        $this->writeField('blog/a', 'title.md', 'A');
        $this->writeField('blog/b', 'title.md', 'B');
        $this->writeTemplate('post-item', '{{ item.index }}:{{ dir.name }}|{{ item.first }}|{{ item.last }}');
        $this->writeRoutes(<<<'YAML'
            routes:
              - path: /blog/**
                blocks:
                  - { name: posts, path: "[]", repeat: all, template: post-item }
            YAML);

        $route = $this->route('/blog');

        self::assertSame(
            "1:a|true|false\n2:b|false|true",
            $this->blockRenderer()->render($route, $route->blocks[0], $this->page('/blog'), 1)
        );
    }

    public function testMissingFieldBlockReportsTheFieldFile(): void
    {
        $this->writeField('blog/hello', 'title.md', 'Hello');
        $this->writeRoutes(<<<'YAML'
            routes:
              - path: /blog/**
                blocks:
                  - { name: intro }
            YAML);

        $route = $this->route('/blog/hello');

        try {
            $this->blockRenderer()->render($route, $route->blocks[0], $this->page('/blog/hello'), 1);

            self::fail('Expected a BlockRenderException.');
        } catch (BlockRenderException $error) {
            self::assertSame(1, $error->blockNumber);
            self::assertSame('intro', $error->blockName);
            self::assertNull($error->itemPath);
            self::assertNull($error->role);
            self::assertSame('content/blog/hello/intro.md', $error->source);
            self::assertSame(
                'Undefined field "intro" in "content/blog/hello" (known: title, dir.*, now, page.*).',
                $error->getMessage()
            );
        }
    }

    public function testRepeaterItemFieldErrorCarriesTheItemPath(): void
    {
        $this->writeField('blog/a', 'body.md', "A body\n");
        $this->writeField('blog/b', 'title.md', 'B');
        $this->writeRoutes(<<<'YAML'
            routes:
              - path: /blog/**
                blocks:
                  - { name: body, path: "[]", repeat: all }
            YAML);

        $route = $this->route('/blog');

        try {
            $this->blockRenderer()->render($route, $route->blocks[0], $this->page('/blog'), 1);

            self::fail('Expected a BlockRenderException.');
        } catch (BlockRenderException $error) {
            self::assertSame('/blog/b', $error->itemPath);
            self::assertSame('content/blog/b/body.md', $error->source);
            self::assertSame(
                'Undefined field "body" in "content/blog/b" (known: title, dir.*, page.dir.*, now, item.*, page.*).',
                $error->getMessage()
            );
        }
    }

    public function testRepeaterItemTemplateErrorCarriesTheItemPath(): void
    {
        $this->writeField('blog/a', 'title.md', 'A');
        $this->writeTemplate('post-item', '<li>{{ nope }}</li>');
        $this->writeRoutes(<<<'YAML'
            routes:
              - path: /blog/**
                blocks:
                  - { name: posts, path: "[]", repeat: all, template: post-item }
            YAML);

        $route = $this->route('/blog');

        try {
            $this->blockRenderer()->render($route, $route->blocks[0], $this->page('/blog'), 1);

            self::fail('Expected a BlockRenderException.');
        } catch (BlockRenderException $error) {
            self::assertSame('/blog/a', $error->itemPath);
            self::assertNull($error->role);
            self::assertSame('templates/post-item.html', $error->source);
            self::assertSame(
                'Unknown placeholder "nope" in "templates/post-item.html" (known: title, dir.*, page.dir.*, now, item.*, page.*).',
                $error->getMessage()
            );
        }
    }

    public function testWrapperErrorCarriesTheWrapperRole(): void
    {
        $this->writeField('blog', 'title.md', 'Blog');
        $this->writeField('blog/a', 'title.md', 'A');
        $this->writeTemplate('post-item', '{{ title|text }}');
        $this->writeTemplate('post-list', '<ul>{{ missing }}</ul>');
        $this->writeRoutes(<<<'YAML'
            routes:
              - path: /blog/**
                blocks:
                  - { name: posts, path: "[]", repeat: all, template: post-item, wrap: post-list }
            YAML);

        $route = $this->route('/blog');

        try {
            $this->blockRenderer()->render($route, $route->blocks[0], $this->page('/blog'), 1);

            self::fail('Expected a BlockRenderException.');
        } catch (BlockRenderException $error) {
            self::assertNull($error->itemPath);
            self::assertSame(BlockRenderException::ROLE_WRAPPER, $error->role);
            self::assertSame('templates/post-list.html', $error->source);
            self::assertSame(
                'Unknown placeholder "missing" in "templates/post-list.html" (known: title, dir.*, now, page.*, count, items).',
                $error->getMessage()
            );
        }
    }

    public function testEmptyErrorCarriesTheEmptyRole(): void
    {
        $this->writeField('blog/hello', 'title.md', 'Hello');
        $this->writeTemplate('post-item', '{{ title|text }}');
        $this->writeTemplate('post-empty', '<p>{{ nope }}</p>');
        $this->writeRoutes(<<<'YAML'
            routes:
              - path: /blog/**
                blocks:
                  - { name: posts, path: "[]", repeat: all, template: post-item, empty: post-empty }
            YAML);

        $route = $this->route('/blog/hello');

        try {
            $this->blockRenderer()->render($route, $route->blocks[0], $this->page('/blog/hello'), 1);

            self::fail('Expected a BlockRenderException.');
        } catch (BlockRenderException $error) {
            self::assertSame(BlockRenderException::ROLE_EMPTY, $error->role);
            self::assertSame('templates/post-empty.html', $error->source);
            self::assertSame(
                'Unknown placeholder "nope" in "templates/post-empty.html" (known: title, dir.*, now, page.*, count).',
                $error->getMessage()
            );
        }
    }

    public function testUndefinedSortKeyThrows(): void
    {
        $this->writeField('blog/a', 'date.md', '2026-01-02');
        $this->writeField('blog/b', 'title.md', 'B');
        $this->writeTemplate('post-item', '{{ dir.name }}');
        $this->writeRoutes(<<<'YAML'
            routes:
              - path: /blog/**
                blocks:
                  - { name: posts, path: "[]", repeat: all, sort: date, template: post-item }
            YAML);

        $route = $this->route('/blog');

        try {
            $this->blockRenderer()->render($route, $route->blocks[0], $this->page('/blog'), 1);

            self::fail('Expected a BlockRenderException.');
        } catch (BlockRenderException $error) {
            self::assertSame('/blog/b', $error->itemPath);
            self::assertSame('content/blog/b', $error->source);
            self::assertSame('Undefined sort key "date" for item "/blog/b".', $error->getMessage());
        }
    }

    public function testPageRepeaterRendersTheSliceOfTheCurrentPage(): void
    {
        foreach (['a', 'b', 'c', 'd', 'e'] as $name) {
            $this->writeField('blog/' . $name, 'title.md', strtoupper($name));
        }

        $this->writeTemplate('post-item', '{{ title|text }}{{ item.index }}');
        $this->writeRoutes(<<<'YAML'
            routes:
              - path: /blog
                paginate: { per_page: 2 }
                blocks:
                  - { name: posts, path: "[]", repeat: page, template: post-item }
            YAML);

        $route = $this->route('/blog');
        $block = $route->blocks[0];

        self::assertSame(
            "A1\nB2",
            $this->blockRenderer()->render($route, $block, $this->pageNumber('/blog', 1), 1)
        );
        self::assertSame(
            "C1\nD2",
            $this->blockRenderer()->render($route, $block, $this->pageNumber('/blog', 2), 1)
        );
        self::assertSame(
            'E1',
            $this->blockRenderer()->render($route, $block, $this->pageNumber('/blog', 3), 1)
        );
    }

    public function testPageBuiltinsAreVisibleInBlockTemplates(): void
    {
        $this->writeField('blog/a', 'title.md', 'A');
        $this->writeField('blog/b', 'title.md', 'B');
        $this->writeField('blog/c', 'title.md', 'C');
        $this->writeTemplate('pager', '{{ page.number }}/{{ page.total }} [{{ page.prev_url }}] [{{ page.next_url }}]');
        $this->writeRoutes(<<<'YAML'
            routes:
              - path: /blog
                paginate: { per_page: 1 }
                blocks:
                  - { name: pager, template: pager }
                  - { name: posts, path: "[]", repeat: page }
            YAML);

        $route = $this->route('/blog');

        self::assertSame(
            '1/3 [] [/blog/page/2/]',
            $this->blockRenderer()->render($route, $route->blocks[0], $this->pageNumber('/blog', 1), 1)
        );
        self::assertSame(
            '2/3 [/blog/] [/blog/page/3/]',
            $this->blockRenderer()->render($route, $route->blocks[0], $this->pageNumber('/blog', 2), 1)
        );
        self::assertSame(
            '3/3 [/blog/page/2/] []',
            $this->blockRenderer()->render($route, $route->blocks[0], $this->pageNumber('/blog', 3), 1)
        );
    }

    public function testPageBuiltinsOutsideAPaginatedRouteFail(): void
    {
        $this->writeField('blog/a', 'title.md', 'A');
        $this->writeTemplate('pager', '{{ page.number }}');
        $this->writeRoutes(<<<'YAML'
            routes:
              - path: /blog
                blocks:
                  - { name: pager, template: pager }
            YAML);

        $route = $this->route('/blog');

        try {
            $this->blockRenderer()->render($route, $route->blocks[0], $this->page('/blog'), 1);

            self::fail('Expected a BlockRenderException.');
        } catch (BlockRenderException $error) {
            self::assertStringContainsString(
                'Built-in value "page.number" is available only on a paginated route.',
                $error->getMessage()
            );
        }
    }
}

