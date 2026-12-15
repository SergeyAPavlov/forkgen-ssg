<?php

declare(strict_types=1);

namespace ForkGen\Tests\Schema;

use ForkGen\Config\SiteConfig;
use ForkGen\Exceptions\ForkGenException;
use ForkGen\Schema\BlockDefinition;
use ForkGen\Schema\Schema;
use ForkGen\Schema\SchemaLoader;
use ForkGen\Tests\Support\TempDirectory;
use PHPUnit\Framework\TestCase;

/**
 * The "children" submenu of docs/spec.md, section 35: a repeater of its own, based at the
 * directory of the item, allowed in a site block and in a route block and nested as deep as
 * the schema says. Its diagnostics keep the name of the block the author wrote and name the
 * options "children.<key>".
 */
final class ChildrenBlockTest extends TestCase
{
    use TempDirectory;

    protected function tearDown(): void
    {
        $this->cleanupTemporaryDirectory();
    }

    public function testChildrenIsLoadedWithItsOwnDefaultsAndNested(): void
    {
        $this->write('templates/menu-item.html', '{{ children }}');
        $this->write('templates/menu-link.html', '<a href="{{ href|text }}">{{ menu|text }}</a>');
        $this->write('templates/menu-group.html', '<details>{{ items }}</details>');

        $schema = $this->load(<<<'YAML'
            blocks:
              menu:
                path: "/_menu[]"
                repeat: all
                where: { field: menu }
                template: menu-item
                children:
                  template: menu-link
                  where: { field: menu }
                  sort: order
                  order: desc
                  wrap: menu-group
                  empty: menu-link
                  separator: "|"
                  children:
                    template: menu-link
            routes:
              - path: /
                blocks:
                  - { name: body }
            YAML);

        $menu = $schema->blocks['menu'];
        $children = $menu->children;

        self::assertInstanceOf(BlockDefinition::class, $children);
        self::assertInstanceOf(BlockDefinition::class, $children->children);

        // the submenu points at the item directory: "" with the list flag forced
        self::assertSame('menu', $children->name);
        self::assertSame('', $children->path);
        self::assertTrue($children->isList);
        self::assertTrue($children->repeats);
        self::assertFalse($children->paginated);
        self::assertNull($children->collection);
        self::assertSame('menu-link', $children->template);
        self::assertSame('menu-group', $children->wrap);
        self::assertSame('menu-link', $children->empty);
        self::assertSame('order', $children->sort);
        self::assertSame('desc', $children->order);
        self::assertSame('menu', $children->where);
        self::assertSame('|', $children->separator);

        // the nested submenu repeats the directories of a sub-item with the defaults
        $nested = $children->children;
        self::assertSame('menu', $nested->name);
        self::assertSame('', $nested->path);
        self::assertTrue($nested->repeats);
        self::assertSame('dir.name', $nested->sort);
        self::assertSame('asc', $nested->order);
        self::assertNull($nested->where);
        self::assertNull($nested->wrap);
        self::assertNull($nested->empty);
        self::assertSame("\n", $nested->separator);
        self::assertNull($nested->children);
    }

    public function testChildrenIsAllowedInARouteBlockAndNamesThePath(): void
    {
        $this->write('templates/menu-item.html', '{{ children }}');
        $this->write('templates/menu-link.html', '{{ menu|text }}');

        $schema = $this->load(<<<'YAML'
            routes:
              - path: /docs
                blocks:
                  - name: toc
                    path: "[]"
                    repeat: all
                    template: menu-item
                    children:
                      path: "items[]"
                      template: menu-link
            YAML);

        $children = $schema->routes[0]->blocks[0]->children;

        self::assertInstanceOf(BlockDefinition::class, $children);
        self::assertSame('toc', $children->name);
        self::assertSame('items', $children->path);
        self::assertTrue($children->isList);
        self::assertTrue($children->repeats);
    }

    public function testChildrenRequiresARepeatBlock(): void
    {
        $this->write('templates/menu-link.html', '{{ menu|text }}');

        self::assertStringContainsString(
            'Site block "nav": "children" requires a repeat block.',
            $this->loadError(<<<'YAML'
                blocks:
                  nav:
                    children:
                      template: menu-link
                routes:
                  - path: /
                    blocks:
                      - { name: body }
                YAML),
        );

        self::assertStringContainsString(
            'Block "nav" in route "/": "children" requires a repeat block.',
            $this->loadError(<<<'YAML'
                routes:
                  - path: /
                    blocks:
                      - name: nav
                        children:
                          template: menu-link
                YAML),
        );
    }

    public function testChildrenMustBeAMap(): void
    {
        $this->write('templates/menu-link.html', '{{ menu|text }}');

        self::assertStringContainsString(
            'Site block "menu": "children" must be a map.',
            $this->loadError(<<<'YAML'
                blocks:
                  menu:
                    path: "/[]"
                    repeat: all
                    template: menu-link
                    children: menu-link
                routes:
                  - path: /
                    blocks:
                      - { name: body }
                YAML),
        );

        self::assertStringContainsString(
            'Site block "menu": "children" must be a map.',
            $this->loadError(<<<'YAML'
                blocks:
                  menu:
                    path: "/[]"
                    repeat: all
                    template: menu-link
                    children:
                      - template: menu-link
                routes:
                  - path: /
                    blocks:
                      - { name: body }
                YAML),
        );
    }

    public function testUnknownKeyInChildrenNamesTheBlock(): void
    {
        $this->write('templates/menu-item.html', '{{ children }}');
        $this->write('templates/menu-link.html', '{{ menu|text }}');

        $message = $this->loadError(<<<'YAML'
            blocks:
              menu:
                path: "/[]"
                repeat: all
                template: menu-item
                children:
                  name: sub
                  collection: tags
                  template: menu-link
            routes:
              - path: /
                blocks:
                  - { name: body }
            YAML);

        self::assertStringContainsString('Unknown key "name" in "children" of site block "menu".', $message);
        self::assertStringContainsString('Unknown key "collection" in "children" of site block "menu".', $message);

        self::assertStringContainsString(
            'Unknown key "name" in "children" of block "menu" of route "/".',
            $this->loadError(<<<'YAML'
                routes:
                  - path: /
                    blocks:
                      - name: menu
                        path: "[]"
                        repeat: all
                        template: menu-item
                        children:
                          name: sub
                          template: menu-link
                YAML),
        );
    }

    public function testChildrenNeedsATemplateOfItsOwnAndABlockTemplate(): void
    {
        $this->write('templates/menu-item.html', '{{ children }}');
        $this->write('templates/menu-link.html', '{{ menu|text }}');

        self::assertStringContainsString(
            'Site block "menu": "children.template" must be a non-empty string.',
            $this->loadError(<<<'YAML'
                blocks:
                  menu:
                    path: "/[]"
                    repeat: all
                    template: menu-item
                    children:
                      wrap: menu-link
                routes:
                  - path: /
                    blocks:
                      - { name: body }
                YAML),
        );

        self::assertStringContainsString(
            'Site block "menu": "children" requires "template".',
            $this->loadError(<<<'YAML'
                blocks:
                  menu:
                    path: "/[]"
                    repeat: all
                    children:
                      template: menu-link
                routes:
                  - path: /
                    blocks:
                      - { name: body }
                YAML),
        );
    }

    public function testChildrenPathIsListOnlyAndRepeatPageIsRejected(): void
    {
        $this->write('templates/menu-item.html', '{{ children }}');
        $this->write('templates/menu-link.html', '{{ menu|text }}');

        self::assertStringContainsString(
            'Site block "menu": "children.path" requires a list path ("[]").',
            $this->loadError(<<<'YAML'
                blocks:
                  menu:
                    path: "/[]"
                    repeat: all
                    template: menu-item
                    children:
                      path: items
                      template: menu-link
                routes:
                  - path: /
                    blocks:
                      - { name: body }
                YAML),
        );

        self::assertStringContainsString(
            'Site block "menu": "repeat: page" is not available in a children block (it repeats the subdirectories of its items).',
            $this->loadError(<<<'YAML'
                blocks:
                  menu:
                    path: "/[]"
                    repeat: all
                    template: menu-item
                    children:
                      repeat: page
                      template: menu-link
                routes:
                  - path: /
                    blocks:
                      - { name: body }
                YAML),
        );
    }

    public function testChildrenOptionsAreNamedInTheDiagnostics(): void
    {
        $this->write('templates/menu-item.html', '{{ children }}');

        $message = $this->loadError(<<<'YAML'
            blocks:
              menu:
                path: "/[]"
                repeat: all
                template: menu-item
                children:
                  template: menu-link
                  path: 1
                  repeat: every
                  sort: ""
                  order: up
                  separator: 1
                  where:
                    field: menu
                    equals: 1
            routes:
              - path: /
                blocks:
                  - { name: body }
            YAML);

        self::assertStringContainsString('Site block "menu": "children.path" must be a string.', $message);
        self::assertStringContainsString(
            'Site block "menu": invalid children.repeat "every", expected "all", "range[start:end]" or "page".',
            $message,
        );
        self::assertStringContainsString('Site block "menu": "children.sort" must be a non-empty string.', $message);
        self::assertStringContainsString(
            'Site block "menu": invalid children.order "up", expected "asc" or "desc".',
            $message,
        );
        self::assertStringContainsString('Site block "menu": "children.separator" must be a string.', $message);
        self::assertStringContainsString(
            'Unknown key "equals" in "children.where" of site block "menu".',
            $message,
        );
        self::assertStringContainsString(
            sprintf('Template "menu-link" was not found in "%s".', $this->path('templates')),
            $message,
        );
    }

    public function testChildrenWhereMustBeAMapWithAFieldName(): void
    {
        $this->write('templates/menu-item.html', '{{ children }}');
        $this->write('templates/menu-link.html', '{{ menu|text }}');

        self::assertStringContainsString(
            'Site block "menu": "children.where" must be a map with a single "field" key.',
            $this->loadError(<<<'YAML'
                blocks:
                  menu:
                    path: "/[]"
                    repeat: all
                    template: menu-item
                    children:
                      template: menu-link
                      where: menu
                routes:
                  - path: /
                    blocks:
                      - { name: body }
                YAML),
        );

        self::assertStringContainsString(
            'Site block "menu": "children.where.field" must be a non-empty string.',
            $this->loadError(<<<'YAML'
                blocks:
                  menu:
                    path: "/[]"
                    repeat: all
                    template: menu-item
                    children:
                      template: menu-link
                      where: { field: "" }
                routes:
                  - path: /
                    blocks:
                      - { name: body }
                YAML),
        );

        self::assertStringContainsString(
            'Filter field "block" is not supported in site block "menu".',
            $this->loadError(<<<'YAML'
                blocks:
                  menu:
                    path: "/[]"
                    repeat: all
                    template: menu-item
                    children:
                      template: menu-link
                      where: { field: block }
                routes:
                  - path: /
                    blocks:
                      - { name: body }
                YAML),
        );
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

    private function loadError(string $yaml): string
    {
        $this->write('routes.yaml', $yaml);

        try {
            (new SchemaLoader($this->config()))->load();
        } catch (ForkGenException $error) {
            return $error->getMessage();
        }

        self::fail('Expected a ForkGenException.');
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
