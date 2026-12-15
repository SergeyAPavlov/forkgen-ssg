<?php

declare(strict_types=1);

namespace ForkGen\Tests\Render;

use ForkGen\Render\BlockRenderException;

/**
 * The "children" submenu of docs/spec.md, section 35: the submenu is rendered below every
 * item into the placeholder "children" of the item template, a group wraps its sub-items with
 * "wrap" while a leaf renders "empty", the group is the page directory of the submenu, and
 * errors are reported under the block that declares it.
 */
final class ChildrenTest extends RenderTestCase
{
    public function testSubmenuRendersBelowEveryItemAndSeparatesGroupsFromLinks(): void
    {
        $this->writeField('about', 'title.md', 'About');
        $this->writeField('_menu/about', 'menu.md', 'About');
        $this->writeField('_menu/about', 'href.md', '/about/');
        $this->writeField('_menu/docs', 'menu.md', 'Docs');
        $this->writeField('_menu/docs/install', 'menu.md', 'Install');
        $this->writeField('_menu/docs/install', 'href.md', '/docs/install/');
        $this->writeField('_menu/docs/usage', 'menu.md', 'Usage');
        $this->writeField('_menu/docs/usage', 'href.md', '/docs/usage/');
        $this->writeTemplate('menu-item', '{{ children }}');
        $this->writeTemplate('menu-link', '<a href="{{ href|text }}">{{ menu|text }}</a>');
        $this->writeTemplate('menu-group', '<details><summary>{{ menu|text }}</summary>{{ items }}</details>');
        $this->writeTemplate('site-menu', '<nav>{{ items }}</nav>');
        $this->writeTemplate('page', '{{ block.menu }}');
        $this->writeRoutes(<<<'YAML'
            blocks:
              menu:
                path: "/_menu[]"
                repeat: all
                where: { field: menu }
                template: menu-item
                wrap: site-menu
                separator: "|"
                children:
                  template: menu-link
                  wrap: menu-group
                  empty: menu-link
                  separator: ","
            routes:
              - path: /**
                blocks:
                  - { name: hero, template: page }
            YAML);

        self::assertSame(
            '<nav><a href="/about/">About</a>|<details><summary>Docs</summary>'
                . '<a href="/docs/install/">Install</a>,<a href="/docs/usage/">Usage</a></details></nav>',
            $this->pageRenderer()->render($this->route('/about'), $this->page('/about')),
        );
    }

    public function testSubmenuScopeIsTheItemAndItsItemsCountOnTheirOwn(): void
    {
        $this->writeField('about', 'title.md', 'About');
        $this->writeField('_menu/about', 'menu.md', 'About');
        $this->writeField('_menu/about', 'href.md', '/about/');
        $this->writeField('_menu/docs', 'menu.md', 'Docs');
        $this->writeField('_menu/docs/install', 'menu.md', 'Install');
        $this->writeField('_menu/docs/install', 'href.md', '/docs/install/');
        $this->writeField('_menu/docs/usage', 'menu.md', 'Usage');
        $this->writeField('_menu/docs/usage', 'href.md', '/docs/usage/');
        $this->writeTemplate('menu-item', '{{ children|text }}');
        $this->writeTemplate('menu-leaf', '{{ menu|text }}');
        $this->writeTemplate('menu-link', '{{ menu|text }}#{{ item.index }}');
        $this->writeTemplate('menu-group', '[{{ page.dir.path }}:{{ include "partials/group" }}:{{ items }}]');
        $this->writeTemplate('partials/group', '{{ menu|text }}');
        $this->writeTemplate('page', '{{ block.menu }}');
        $this->writeRoutes(<<<'YAML'
            blocks:
              menu:
                path: "/_menu[]"
                repeat: all
                where: { field: menu }
                template: menu-item
                separator: " "
                children:
                  template: menu-link
                  wrap: menu-group
                  empty: menu-leaf
                  separator: ","
            routes:
              - path: /**
                blocks:
                  - { name: hero, template: page }
            YAML);

        // the group is the page directory of the submenu: "page.dir.*" and the include see it,
        // the sub-items are numbered by "item.index" and "|text" strips the tags of the submenu
        self::assertSame(
            'About [/_menu/docs:Docs:Install#1,Usage#2]',
            $this->pageRenderer()->render($this->route('/about'), $this->page('/about')),
        );
    }

    public function testSubmenuFiltersSortsAndSlicesItsCandidates(): void
    {
        $this->writeField('about', 'title.md', 'About');
        $this->writeField('_menu/about', 'menu.md', 'About');
        $this->writeField('_menu/about', 'href.md', '/about/');
        $this->writeField('_menu/shop', 'menu.md', 'Shop');
        $this->writeField('_menu/shop/first', 'menu.md', 'First');
        $this->writeField('_menu/shop/first', 'href.md', '/first/');
        $this->writeField('_menu/shop/first', 'order.md', '2');
        $this->writeField('_menu/shop/second', 'menu.md', 'Second');
        $this->writeField('_menu/shop/second', 'href.md', '/second/');
        $this->writeField('_menu/shop/second', 'order.md', '1');
        $this->writeField('_menu/shop/draft', 'href.md', '/draft/');
        $this->writeField('_menu/shop/draft', 'order.md', '0');
        $this->writeField('_menu/empty', 'menu.md', 'Empty');
        $this->writeField('_menu/empty', 'href.md', '/empty/');
        $this->writeField('_menu/empty/draft', 'title.md', 'Draft');
        $this->writeTemplate('menu-item', '{{ children }}');
        $this->writeTemplate('menu-leaf', '<a href="{{ href|text }}">{{ menu|text }}</a>');
        $this->writeTemplate('menu-group', '<details><summary>{{ menu|text }}</summary>{{ items }}</details>');
        $this->writeTemplate('page', '{{ block.menu }}');
        $this->writeRoutes(<<<'YAML'
            blocks:
              menu:
                path: "/_menu[]"
                repeat: all
                where: { field: menu }
                template: menu-item
                separator: "|"
                children:
                  template: menu-leaf
                  wrap: menu-group
                  empty: menu-leaf
                  where: { field: menu }
                  sort: order
                  repeat: range[1:1]
                  separator: ","
            routes:
              - path: /**
                blocks:
                  - { name: hero, template: page }
            YAML);

        // "draft" has no "menu" field, so it neither renders nor takes a slot of the range;
        // the remaining sub-items are sorted by "order" (numeric: 1 before 2)
        self::assertSame(
            '<a href="/about/">About</a>|<a href="/empty/">Empty</a>'
                . '|<details><summary>Shop</summary><a href="/second/">Second</a></details>',
            $this->pageRenderer()->render($this->route('/about'), $this->page('/about')),
        );
    }

    public function testNestedSubmenusRenderRecursively(): void
    {
        $this->writeField('about', 'title.md', 'About');
        $this->writeField('_menu/about', 'menu.md', 'About');
        $this->writeField('_menu/about', 'href.md', '/about/');
        $this->writeField('_menu/docs', 'menu.md', 'Docs');
        $this->writeField('_menu/docs/guide', 'menu.md', 'Guide');
        $this->writeField('_menu/docs/guide/install', 'menu.md', 'Install');
        $this->writeField('_menu/docs/guide/install', 'href.md', '/install/');
        $this->writeTemplate('menu-item', '{{ children }}');
        $this->writeTemplate('menu-link', '<a href="{{ href|text }}">{{ menu|text }}</a>');
        $this->writeTemplate('menu-group', '<details><summary>{{ menu|text }}</summary>{{ items }}</details>');
        $this->writeTemplate('page', '{{ block.menu }}');
        $this->writeRoutes(<<<'YAML'
            blocks:
              menu:
                path: "/_menu[]"
                repeat: all
                where: { field: menu }
                template: menu-item
                separator: "|"
                children:
                  template: menu-item
                  wrap: menu-group
                  empty: menu-link
                  where: { field: menu }
                  separator: "|"
                  children:
                    template: menu-link
                    wrap: menu-group
                    empty: menu-link
            routes:
              - path: /**
                blocks:
                  - { name: hero, template: page }
            YAML);

        self::assertSame(
            '<a href="/about/">About</a>|<details><summary>Docs</summary>'
                . '<details><summary>Guide</summary><a href="/install/">Install</a></details>'
                . '</details>',
            $this->pageRenderer()->render($this->route('/about'), $this->page('/about')),
        );
    }

    public function testSubmenuPathLooksBelowTheItem(): void
    {
        $this->writeField('about', 'title.md', 'About');
        $this->writeField('_menu/about', 'menu.md', 'About');
        $this->writeField('_menu/about', 'href.md', '/about/');
        $this->writeField('_menu/about/items/one', 'menu.md', 'One');
        $this->writeField('_menu/about/items/one', 'href.md', '/one/');
        $this->writeTemplate('menu-item', '{{ children }}');
        $this->writeTemplate('menu-link', '<a href="{{ href|text }}">{{ menu|text }}</a>');
        $this->writeTemplate('menu-group', '<details>{{ items }}</details>');
        $this->writeTemplate('page', '{{ block.menu }}');
        $this->writeRoutes(<<<'YAML'
            blocks:
              menu:
                path: "/_menu[]"
                repeat: all
                where: { field: menu }
                template: menu-item
                children:
                  template: menu-link
                  wrap: menu-group
                  empty: menu-link
                  path: "items[]"
            routes:
              - path: /**
                blocks:
                  - { name: hero, template: page }
            YAML);

        self::assertSame(
            '<details><a href="/one/">One</a></details>',
            $this->pageRenderer()->render($this->route('/about'), $this->page('/about')),
        );
    }

    public function testChildrenWorksInARouteBlockRepeater(): void
    {
        $this->writeField('library', 'title.md', 'Library');
        $this->writeField('library/books', 'title.md', 'Books');
        $this->writeField('library/books/first', 'title.md', 'First');
        $this->writeField('library/books/second', 'title.md', 'Second');
        $this->writeTemplate('entry', '<li>{{ title|text }}{{ children }}</li>');
        $this->writeTemplate('entry-link', '<a>{{ title|text }}</a>');
        $this->writeTemplate('entry-group', '{{ items }}');
        $this->writeTemplate('list', '<ul>{{ items }}</ul>');
        $this->writeRoutes(<<<'YAML'
            routes:
              - path: /library
                blocks:
                  - name: entries
                    path: "[]"
                    repeat: all
                    template: entry
                    wrap: list
                    separator: ""
                    children:
                      template: entry-link
                      wrap: entry-group
                      empty: entry-link
                      separator: ","
            YAML);

        $route = $this->route('/library');

        self::assertSame(
            '<ul><li>Books<a>First</a>,<a>Second</a></li></ul>',
            $this->blockRenderer()->render($route, $route->blocks[0], $this->page('/library'), 1),
        );
    }

    public function testSubmenuErrorIsReportedUnderTheOuterBlock(): void
    {
        $this->writeField('about', 'title.md', 'About');
        $this->writeField('_menu/about', 'menu.md', 'About');
        $this->writeField('_menu/about/team', 'menu.md', 'Team');
        $this->writeField('_menu/about/team', 'href.md', '/team/');
        $this->writeTemplate('menu-item', '{{ children }}');
        $this->writeTemplate('menu-link', '{{ missing }}');
        $this->writeTemplate('menu-group', '<details>{{ items }}</details>');
        $this->writeTemplate('page', '{{ block.menu }}');
        $this->writeRoutes(<<<'YAML'
            blocks:
              menu:
                path: "/_menu[]"
                repeat: all
                where: { field: menu }
                template: menu-item
                children:
                  template: menu-link
                  wrap: menu-group
                  empty: menu-link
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
            self::assertSame('menu', $error->blockName);
            self::assertSame('/_menu/about/team', $error->itemPath);
            self::assertSame('templates/menu-link.html', $error->source);
            self::assertStringContainsString('Unknown placeholder "missing"', $error->getMessage());
        }
    }

    public function testSubmenuPathEscapingTheRootNamesTheBlock(): void
    {
        $this->writeField('about', 'title.md', 'About');
        $this->writeField('_menu/about', 'menu.md', 'About');
        $this->writeTemplate('menu-item', '{{ children }}');
        $this->writeTemplate('menu-link', 'link');
        $this->writeTemplate('page', '{{ block.menu }}');
        $this->writeRoutes(<<<'YAML'
            blocks:
              menu:
                path: "/_menu[]"
                repeat: all
                where: { field: menu }
                template: menu-item
                children:
                  template: menu-link
                  path: "../../../[]"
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
            self::assertSame('menu', $error->blockName);
            self::assertSame(
                'Site block "menu": path "../../.." escapes the content root.',
                $error->getMessage(),
            );
        }
    }

    public function testMissingSubmenuDirectoryNamesTheDirectory(): void
    {
        $this->writeField('about', 'title.md', 'About');
        $this->writeField('_menu/about', 'menu.md', 'About');
        $this->writeTemplate('menu-item', '{{ children }}');
        $this->writeTemplate('menu-link', 'link');
        $this->writeTemplate('page', '{{ block.menu }}');
        $this->writeRoutes(<<<'YAML'
            blocks:
              menu:
                path: "/_menu[]"
                repeat: all
                where: { field: menu }
                template: menu-item
                children:
                  template: menu-link
                  path: "missing[]"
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
                'Directory "content/_menu/about/missing" does not exist.',
                $error->getMessage(),
            );
        }
    }
}
