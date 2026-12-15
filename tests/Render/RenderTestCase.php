<?php

declare(strict_types=1);

namespace ForkGen\Tests\Render;

use ForkGen\Config\SiteConfig;
use ForkGen\Content\FieldResolver;
use ForkGen\Content\FieldScope;
use ForkGen\Content\Page;
use ForkGen\Content\SiteTree;
use ForkGen\Content\SiteTreeLoader;
use ForkGen\Render\BlockRenderer;
use ForkGen\Render\PageRenderer;
use ForkGen\Render\TemplateRenderer;
use ForkGen\Schema\Route;
use ForkGen\Schema\Schema;
use ForkGen\Schema\SchemaLoader;
use ForkGen\Tests\Support\TempDirectory;
use PHPUnit\Framework\TestCase;

/**
 * Builds a throwaway site ("site/content", "site/templates", "site/routes.yaml") and wires
 * the 0.2 renderers on top of it.
 *
 * Content, templates and routes are written first, then an accessor boots the site lazily:
 * one config, one schema, one content tree and one renderer set per test.
 */
abstract class RenderTestCase extends TestCase
{
    use TempDirectory;

    private ?SiteConfig $config = null;

    private ?Schema $schema = null;

    private ?SiteTree $tree = null;

    private ?FieldResolver $resolver = null;

    protected function tearDown(): void
    {
        $this->cleanupTemporaryDirectory();
    }

    protected function writeField(string $directory, string $file, string $contents): void
    {
        $prefix = $directory === '' ? '' : $directory . '/';

        $this->write('site/content/' . $prefix . $file, $contents);
    }

    protected function writeTemplate(string $name, string $contents): void
    {
        $this->write('site/templates/' . $name . '.html', $contents);
    }

    /**
     * Creates an empty content directory, for example a page without fields.
     */
    protected function writeDirectory(string $directory): void
    {
        $path = $this->path('site/content/' . $directory);

        if (!is_dir($path)) {
            mkdir($path, 0777, true);
        }
    }

    protected function writeRoutes(string $yaml): void
    {
        $this->write('site/routes.yaml', $yaml);
    }

    /**
     * @param int|null $index position inside a repeater, starting with 1
     * @param int|null $count number of repeater items after "range"
     */
    protected function scope(string $directory, ?string $page = null, ?int $index = null, ?int $count = null): FieldScope
    {
        $blockDirectory = $this->tree()->directory($directory);
        $pageDirectory = $this->tree()->directory($page ?? $directory);

        self::assertNotNull($blockDirectory);
        self::assertNotNull($pageDirectory);

        return new FieldScope($blockDirectory, $pageDirectory, $index, $count);
    }

    protected function route(string $path): Route
    {
        $route = $this->schema()->routeFor($path);

        self::assertNotNull($route);

        return $route;
    }

    /**
     * Route that generates the pages of a collection (docs/spec.md, section 26.4): a value
     * page belongs to it, and routeFor() never returns it because it describes an URL, not a
     * content directory.
     */
    protected function collectionRoute(string $collection): Route
    {
        $route = $this->schema()->collectionRoute($collection);

        self::assertNotNull($route);

        return $route;
    }

    protected function page(string $path): Page
    {
        $page = $this->tree()->page($path);

        self::assertNotNull($page);

        return $page;
    }

    /**
     * Page of a paginated route: page 1 is the directory itself, pages 2+ live under
     * "page/N/" (docs/spec.md, section 19.1).
     */
    protected function pageNumber(string $path, int $number): Page
    {
        foreach ($this->tree()->pagesFor(trim($path, '/')) as $page) {
            if ($page->pagination?->number === $number) {
                return $page;
            }
        }

        self::fail(sprintf('Page "%s" number %d was not generated.', $path, $number));
    }

    protected function templateRenderer(): TemplateRenderer
    {
        return new TemplateRenderer($this->config(), $this->resolver());
    }

    protected function blockRenderer(): BlockRenderer
    {
        return new BlockRenderer($this->config(), $this->tree(), $this->resolver(), $this->templateRenderer());
    }

    protected function pageRenderer(): PageRenderer
    {
        return new PageRenderer($this->blockRenderer(), $this->schema());
    }

    private function config(): SiteConfig
    {
        if ($this->config === null) {
            $this->boot();
        }

        self::assertNotNull($this->config);

        return $this->config;
    }

    private function schema(): Schema
    {
        $this->config();

        self::assertNotNull($this->schema);

        return $this->schema;
    }

    private function tree(): SiteTree
    {
        $this->schema();

        self::assertNotNull($this->tree);

        return $this->tree;
    }

    private function resolver(): FieldResolver
    {
        $this->tree();

        self::assertNotNull($this->resolver);

        return $this->resolver;
    }

    /**
     * Writes the config and the default routes, then loads schema, tree and resolver.
     */
    private function boot(): void
    {
        $content = $this->path('site/content');
        $templates = $this->path('site/templates');

        foreach ([$content, $templates] as $directory) {
            if (!is_dir($directory)) {
                mkdir($directory, 0777, true);
            }
        }

        if (!is_file($this->path('site/routes.yaml'))) {
            $this->writeRoutes(<<<'YAML'
                routes:
                  - path: /**
                    blocks:
                      - { name: body }
                YAML);
        }

        $this->write('site/config.php', <<<'PHP'
            <?php

            return [
                'content_dir' => __DIR__ . '/content',
                'templates_dir' => __DIR__ . '/templates',
                'output_dir' => __DIR__ . '/../build',
            ];
            PHP);

        $this->config = SiteConfig::fromFile($this->path('site/config.php'));
        $this->schema = (new SchemaLoader($this->config))->load();
        $this->tree = (new SiteTreeLoader($this->config))->load($this->schema);
        $this->resolver = new FieldResolver(
            $this->config,
            $this->schema,
            '2026-01-15T00:00:00Z',
            collections: $this->tree->collections,
        );
    }

    private function path(string $relative): string
    {
        return $this->temporaryDirectory() . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
    }
}
