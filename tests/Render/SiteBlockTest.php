<?php

declare(strict_types=1);

namespace ForkGen\Tests\Render;

use ForkGen\Render\BlockRenderException;

/**
 * Site blocks and the "where" filter of docs/spec.md, section 32: a site block renders once
 * per page before the route blocks, every template sees it as "block.<name>", and a
 * repeater keeps only the items whose directory has the filter field.
 */
final class SiteBlockTest extends RenderTestCase
{
    public function testSiteBlockIsRenderedOncePerPageAndVisibleEverywhere(): void
    {
        $this->writeField('', 'title.md', 'Home');
        $this->writeField('about', 'title.md', 'About');
        $this->writeField('about', 'menu.md', 'About menu');
        $this->writeField('blog', 'title.md', 'Blog');
        $this->writeField('blog', 'menu.md', 'Blog menu');
        $this->writeField('feed', 'title.md', 'Feed');
        $this->writeTemplate('menu-item', '<a href="{{ dir.url }}{{ page.index }}">{{ menu|text }}</a>');
        $this->writeTemplate('site-menu', '<nav>{{ items }}</nav>');
        $this->writeTemplate('partials/nav', '[{{ block.menu }}]');
        $this->writeTemplate('page', '{{ block.menu }}|{{ title|text }}|{{ include "partials/nav" }}');
        $this->writeRoutes(<<<'YAML'
            blocks:
              menu:
                path: "/[]"
                repeat: all
                where: { field: menu }
                template: menu-item
                wrap: site-menu
                separator: ";"
            routes:
              - path: /**
                blocks:
                  - { name: hero, template: page }
            YAML);

        $menu = '<nav><a href="/about/">About menu</a>;<a href="/blog/">Blog menu</a></nav>';
        $renderer = $this->pageRenderer();

        self::assertSame(
            $menu . '|About|[' . $menu . ']',
            $renderer->render($this->route('/about'), $this->page('/about')),
        );

        // the same list on a page that is not in the menu itself
        self::assertSame(
            $menu . '|Feed|[' . $menu . ']',
            $renderer->render($this->route('/feed'), $this->page('/feed')),
        );

        // the root is a candidate too: it has no "menu" field, so it is not an item
        self::assertSame(
            $menu . '|Home|[' . $menu . ']',
            $renderer->render($this->route('/'), $this->page('/')),
        );
    }

    public function testWhereFiltersBeforeSortAndRange(): void
    {
        $this->writeField('blog/three', 'title.md', 'Aardvark');
        $this->writeField('blog/two', 'title.md', 'Alpha');
        $this->writeField('blog/two', 'menu.md', 'Two');
        $this->writeField('blog/one', 'title.md', 'Bravo');
        $this->writeField('blog/one', 'menu.md', 'One');
        $this->writeField('blog/four', 'title.md', 'Charlie');
        $this->writeField('blog/four', 'menu.md', 'Four');
        $this->writeTemplate('entry', '{{ dir.name }}:{{ title|text }}');
        $this->writeRoutes(<<<'YAML'
            routes:
              - path: /blog
                blocks:
                  - name: posts
                    path: "[]"
                    where: { field: menu }
                    sort: title
                    repeat: range[1:2]
                    template: entry
                    separator: ", "
            YAML);

        $route = $this->route('/blog');

        // "three" sorts first by title but has no "menu" field: the filter runs before the
        // sort and before "range", so it neither renders nor takes a slot of the range
        self::assertSame(
            'two:Alpha, one:Bravo',
            $this->blockRenderer()->render($route, $route->blocks[0], $this->page('/blog'), 1),
        );
    }

    public function testWhereFieldMayBeAFencedDivAndAnEmptyFieldIsSkipped(): void
    {
        $this->writeField('nav/one', 'body.md', "# One\n\n::: menu\nMenu one\n:::\n");
        $this->writeField('nav/two', 'menu.md', "\n");
        $this->writeField('nav/three', 'menu.md', 'Menu three');
        $this->writeTemplate('entry', '{{ menu|text }}');
        $this->writeRoutes(<<<'YAML'
            routes:
              - path: /nav
                blocks:
                  - name: links
                    path: "[]"
                    where: { field: menu }
                    template: entry
                    separator: ", "
            YAML);

        $route = $this->route('/nav');

        self::assertSame(
            'Menu one, Menu three',
            $this->blockRenderer()->render($route, $route->blocks[0], $this->page('/nav'), 1),
        );
    }

    /**
     * A virtual directory of a collection value has no fields (section 26.6), so a filtered
     * repeater over values finds nothing and renders its "empty" template.
     */
    public function testWhereSkipsVirtualDirectoriesOfACollection(): void
    {
        $this->writeField('blog/hello', 'tags.md', 'php');
        $this->writeField('tags', 'title.md', 'Tags');
        $this->writeTemplate('tag-item', '{{ dir.value }}:{{ dir.count }}');
        $this->writeTemplate('tag-list', '<ul>{{ items }}</ul>');
        $this->writeTemplate('tag-empty', 'empty:{{ count }}');
        $this->writeRoutes(<<<'YAML'
            collections:
              tags:
                source: /blog/*
                field: tags
            routes:
              - path: /tags
                blocks:
                  - name: values
                    path: "[]"
                    repeat: all
                    where: { field: menu }
                    template: tag-item
                    wrap: tag-list
                    empty: tag-empty
            YAML);

        $route = $this->route('/tags');

        self::assertSame(
            'empty:0',
            $this->blockRenderer()->render($route, $route->blocks[0], $this->page('/tags'), 1),
        );
    }

    public function testUndefinedSiteBlockNamesTheDefinedOnes(): void
    {
        $this->writeField('about', 'title.md', 'About');
        $this->writeField('about', 'menu.md', 'About menu');
        $this->writeTemplate('menu-item', '{{ menu|text }}');
        $this->writeTemplate('page', '{{ block.nope }}');
        $this->writeRoutes(<<<'YAML'
            blocks:
              menu:
                path: "/[]"
                repeat: all
                where: { field: menu }
                template: menu-item
            routes:
              - path: /**
                blocks:
                  - { name: hero, template: page }
            YAML);

        try {
            $this->pageRenderer()->render($this->route('/about'), $this->page('/about'));

            self::fail('Expected a BlockRenderException.');
        } catch (BlockRenderException $error) {
            self::assertSame(1, $error->blockNumber);
            self::assertSame('hero', $error->blockName);
            self::assertSame('Undefined site block "block.nope" (known: block.menu).', $error->getMessage());
        }
    }

    public function testPlaceholderWithoutSiteBlocksSaysSo(): void
    {
        $this->writeField('about', 'title.md', 'About');
        $this->writeTemplate('page', '{{ block.menu }}');
        $this->writeRoutes(<<<'YAML'
            routes:
              - path: /**
                blocks:
                  - { name: hero, template: page }
            YAML);

        try {
            $this->pageRenderer()->render($this->route('/about'), $this->page('/about'));

            self::fail('Expected a BlockRenderException.');
        } catch (BlockRenderException $error) {
            self::assertSame(
                'Undefined site block "block.menu" (routes.yaml defines no site blocks).',
                $error->getMessage(),
            );
        }
    }

    public function testSiteBlockSeesOnlyTheBlocksDefinedAboveIt(): void
    {
        $this->writeField('about', 'title.md', 'About');
        $this->writeTemplate('nav', '{{ block.foot }}');
        $this->writeTemplate('foot', 'F');
        $this->writeTemplate('page', '{{ block.nav }}');
        $this->writeRoutes(<<<'YAML'
            blocks:
              nav:
                template: nav
              foot:
                template: foot
            routes:
              - path: /**
                blocks:
                  - { name: hero, template: page }
            YAML);

        try {
            $this->pageRenderer()->render($this->route('/about'), $this->page('/about'));

            self::fail('Expected a BlockRenderException.');
        } catch (BlockRenderException $error) {
            self::assertSame(1, $error->blockNumber);
            self::assertSame('nav', $error->blockName);
            self::assertSame(
                'Site block "foot" is not available here: a site block sees only the ones defined above it.',
                $error->getMessage(),
            );
        }
    }

    public function testSiteBlockSeesTheBlocksDefinedAboveIt(): void
    {
        $this->writeField('about', 'title.md', 'About');
        $this->writeTemplate('nav', '{{ block.foot }}');
        $this->writeTemplate('foot', 'F');
        $this->writeTemplate('page', '{{ block.nav }}');
        $this->writeRoutes(<<<'YAML'
            blocks:
              foot:
                template: foot
              nav:
                template: nav
            routes:
              - path: /**
                blocks:
                  - { name: hero, template: page }
            YAML);

        self::assertSame(
            'F',
            $this->pageRenderer()->render($this->route('/about'), $this->page('/about')),
        );
    }

    public function testSiteBlockPathEscapingTheRootNamesTheBlock(): void
    {
        $this->writeField('about', 'title.md', 'About');
        $this->writeTemplate('here', 'here');
        $this->writeRoutes(<<<'YAML'
            blocks:
              menu:
                path: ../..
                template: here
            routes:
              - path: /about
                blocks:
                  - { name: title }
            YAML);

        try {
            $this->pageRenderer()->render($this->route('/about'), $this->page('/about'));

            self::fail('Expected a BlockRenderException.');
        } catch (BlockRenderException $error) {
            self::assertSame(1, $error->blockNumber);
            self::assertSame('menu', $error->blockName);
            self::assertSame(
                'Site block "menu": path "../.." escapes the content root.',
                $error->getMessage(),
            );
        }
    }

    public function testFailedSiteBlockNamesItsTemplateAndBlock(): void
    {
        $this->writeField('about', 'title.md', 'About');
        $this->writeTemplate('menu-item', '{{ missing }}');
        $this->writeRoutes(<<<'YAML'
            blocks:
              menu:
                path: "/[]"
                repeat: all
                template: menu-item
            routes:
              - path: /about
                blocks:
                  - { name: title }
            YAML);

        try {
            $this->pageRenderer()->render($this->route('/about'), $this->page('/about'));

            self::fail('Expected a BlockRenderException.');
        } catch (BlockRenderException $error) {
            self::assertSame(1, $error->blockNumber);
            self::assertSame('menu', $error->blockName);
            self::assertSame('/about', $error->itemPath);
            self::assertSame('templates/menu-item.html', $error->source);
            self::assertStringContainsString('Unknown placeholder "missing"', $error->getMessage());
        }
    }
}
