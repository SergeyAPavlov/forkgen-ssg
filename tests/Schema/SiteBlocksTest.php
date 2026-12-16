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
 * Site blocks and the "where" filter of docs/spec.md, section 32: the top-level "blocks"
 * map, its keys and names, and the map with the single "field" key. The messages of a site
 * block say "Site block ...", the messages of a route block keep their wording of section
 * 12.3.
 */
final class SiteBlocksTest extends TestCase
{
    use TempDirectory;

    protected function tearDown(): void
    {
        $this->cleanupTemporaryDirectory();
    }

    public function testSiteBlocksLoadInMapOrder(): void
    {
        $this->write('templates/menu-item.html', '{{ menu|text }}');
        $this->write('templates/site-menu.html', '{{ items }}');
        $this->write('templates/site-head.html', '{{ title|text }}');

        $schema = $this->load(<<<'YAML'
            blocks:
              menu:
                path: "/[]"
                repeat: all
                where: { field: menu }
                template: menu-item
                wrap: site-menu
                sort: menu
                order: desc
                separator: "|"
              head:
                template: site-head

            routes:
              - path: /
                blocks:
                  - { name: hero, template: site-menu }
            YAML);

        self::assertSame(['menu', 'head'], array_keys($schema->blocks));

        $menu = $schema->blocks['menu'];
        $head = $schema->blocks['head'];

        self::assertInstanceOf(BlockDefinition::class, $menu);
        self::assertSame('/', $menu->path);
        self::assertTrue($menu->isList);
        self::assertTrue($menu->repeats);
        self::assertFalse($menu->paginated);
        self::assertSame('menu', $menu->where);
        self::assertSame('menu', $menu->sort);
        self::assertSame('desc', $menu->order);
        self::assertSame('menu-item', $menu->template);
        self::assertSame('site-menu', $menu->wrap);
        self::assertSame('|', $menu->separator);
        self::assertNull($menu->collection);

        self::assertSame('', $head->path);
        self::assertFalse($head->isList);
        self::assertFalse($head->repeats);
        self::assertNull($head->where);
        self::assertSame('site-head', $head->template);
    }

    /**
     * "/" is the content root and "" is the page directory (section 5.3): the two forms stay
     * apart, so a site block can list the directories of the root from any page.
     */
    public function testRootPathIsAbsoluteWhileEmptyPathIsThePage(): void
    {
        $this->write('templates/here.html', '{{ items }}');

        $schema = $this->load(<<<'YAML'
            blocks:
              root:
                path: "/[]"
                repeat: all
                template: here
              here:
                path: "[]"
                repeat: all
                template: here
              directory:
                path: "/"
                template: here
            routes:
              - path: /
                blocks:
                  - { name: body }
            YAML);

        self::assertSame('/', $schema->blocks['root']->path);
        self::assertTrue($schema->blocks['root']->isList);
        self::assertSame('', $schema->blocks['here']->path);
        self::assertTrue($schema->blocks['here']->isList);
        self::assertSame('/', $schema->blocks['directory']->path);
        self::assertFalse($schema->blocks['directory']->isList);
    }

    public function testWhereIsLoadedForARouteBlockToo(): void
    {
        $schema = $this->load(<<<'YAML'
            routes:
              - path: /blog
                blocks:
                  - { name: posts, path: "[]", where: { field: menu }, sort: menu }
            YAML);

        self::assertSame('menu', $schema->routes[0]->blocks[0]->where);
        self::assertTrue($schema->routes[0]->blocks[0]->repeats);
        self::assertSame('menu', $schema->routes[0]->blocks[0]->sort);
    }

    public function testBlocksMustBeAMap(): void
    {
        self::assertStringContainsString(
            sprintf('Schema "%s": "blocks" must be a map.', $this->path('routes.yaml')),
            $this->loadError(<<<'YAML'
                blocks:
                  - { name: menu, template: menu-item }
                routes:
                  - path: /
                    blocks:
                      - { name: body }
                YAML),
        );
    }

    public function testSiteBlockNameMustBeAFieldNameAndNotReserved(): void
    {
        self::assertStringContainsString(
            sprintf('Site block name "site" is reserved in "%s".', $this->path('routes.yaml')),
            $this->loadError(<<<'YAML'
                blocks:
                  site:
                    path: "/"
                routes:
                  - path: /
                    blocks:
                      - { name: body }
                YAML),
        );

        self::assertStringContainsString(
            sprintf('Site block name "block" is reserved in "%s".', $this->path('routes.yaml')),
            $this->loadError(<<<'YAML'
                blocks:
                  block:
                    path: "/"
                routes:
                  - path: /
                    blocks:
                      - { name: body }
                YAML),
        );

        self::assertStringContainsString(
            sprintf('Site block name "data" is reserved in "%s".', $this->path('routes.yaml')),
            $this->loadError(<<<'YAML'
                blocks:
                  data:
                    path: "/"
                routes:
                  - path: /
                    blocks:
                      - { name: body }
                YAML),
        );

        self::assertStringContainsString(
            sprintf('Invalid site block name "Menu" in "%s".', $this->path('routes.yaml')),
            $this->loadError(<<<'YAML'
                blocks:
                  Menu:
                    path: "/"
                routes:
                  - path: /
                    blocks:
                      - { name: body }
                YAML),
        );
    }

    public function testSiteBlockMustBeAMap(): void
    {
        self::assertStringContainsString(
            sprintf('Site block "menu" in "%s" must be a map.', $this->path('routes.yaml')),
            $this->loadError(<<<'YAML'
                blocks:
                  menu: menu-item
                routes:
                  - path: /
                    blocks:
                      - { name: body }
                YAML),
        );
    }

    public function testUnknownKeyInSiteBlock(): void
    {
        $message = $this->loadError(<<<'YAML'
            blocks:
              menu:
                name: menu
                collection: tags
                template: menu-item
            routes:
              - path: /
                blocks:
                  - { name: body }
            YAML);

        self::assertStringContainsString('Unknown key "name" in site block "menu".', $message);
        self::assertStringContainsString('Unknown key "collection" in site block "menu".', $message);
        self::assertStringContainsString(
            sprintf('Template "menu-item" was not found in "%s".', $this->path('templates')),
            $message,
        );
    }

    public function testRepeatPageIsRejectedInASiteBlock(): void
    {
        self::assertStringContainsString(
            'Site block "posts": "repeat: page" is not available in a site block (a site block has no route).',
            $this->loadError(<<<'YAML'
                blocks:
                  posts:
                    path: "[]"
                    repeat: page
                routes:
                  - path: /
                    blocks:
                      - { name: body }
                YAML),
        );
    }

    public function testWhereRequiresARepeatBlock(): void
    {
        self::assertStringContainsString(
            'Site block "menu": "where" requires a repeat block.',
            $this->loadError(<<<'YAML'
                blocks:
                  menu:
                    where: { field: menu }
                routes:
                  - path: /
                    blocks:
                      - { name: body }
                YAML),
        );

        self::assertStringContainsString(
            'Block "menu" in route "/": "where" requires a repeat block.',
            $this->loadError(<<<'YAML'
                routes:
                  - path: /
                    blocks:
                      - { name: menu, where: { field: menu } }
                YAML),
        );
    }


    public function testWhereMustBeAMapWithTheSingleFieldKey(): void
    {
        self::assertStringContainsString(
            'Site block "menu": "where" must be a map with a single "field" key.',
            $this->loadError(<<<'YAML'
                blocks:
                  menu:
                    path: "[]"
                    where: menu
                routes:
                  - path: /
                    blocks:
                      - { name: body }
                YAML),
        );

        self::assertStringContainsString(
            'Site block "menu": "where" must be a map with a single "field" key.',
            $this->loadError(<<<'YAML'
                blocks:
                  menu:
                    path: "[]"
                    where: {}
                routes:
                  - path: /
                    blocks:
                      - { name: body }
                YAML),
        );

        self::assertStringContainsString(
            'Unknown key "equals" in "where" of site block "menu".',
            $this->loadError(<<<'YAML'
                blocks:
                  menu:
                    path: "[]"
                    where: { field: menu, equals: 1 }
                routes:
                  - path: /
                    blocks:
                      - { name: body }
                YAML),
        );

        self::assertStringContainsString(
            'Site block "menu": "where.field" must be a non-empty string.',
            $this->loadError(<<<'YAML'
                blocks:
                  menu:
                    path: "[]"
                    where: { field: 1 }
                routes:
                  - path: /
                    blocks:
                      - { name: body }
                YAML),
        );
    }

    public function testWhereFieldFollowsTheFieldRules(): void
    {
        foreach (['site', 'dir', 'env', 'now', 'item', 'page', 'block', 'data', 'Menu'] as $field) {
            self::assertStringContainsString(
                sprintf('Filter field "%s" is not supported in site block "menu".', $field),
                $this->loadError(sprintf(<<<'YAML'
                    blocks:
                      menu:
                        path: "[]"
                        where: { field: "%s" }
                    routes:
                      - path: /
                        blocks:
                          - { name: body }
                    YAML, $field)),
            );
        }
    }

    /**
     * "block" became the prefix of the site blocks of section 32, so a route block named
     * "block" is reserved like "site", "dir", "env", "now", "item" and "page".
     */
    public function testBlockIsAReservedBlockNameNow(): void
    {
        self::assertStringContainsString(
            'Block name "block" is reserved in route "/".',
            $this->loadError(<<<'YAML'
                routes:
                  - path: /
                    blocks:
                      - { name: block }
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
