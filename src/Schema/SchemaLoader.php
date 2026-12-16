<?php

declare(strict_types=1);

namespace ForkGen\Schema;

use ForkGen\Config\SiteConfig;
use ForkGen\Exceptions\ForkGenException;
use ForkGen\Log\Logger;
use ForkGen\Render\TemplateScanner;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Reads and validates routes.yaml (docs/spec.md, sections 4, 5 and 32).
 *
 * Every problem is collected and thrown as one ForkGenException with one message per
 * line, so a broken schema is fixed in a single pass. Templates are checked here too:
 * a typo in a template name must fail the build, not silently render an empty block.
 * Every include of every template is resolved as well (section 19.2), so a missing
 * partial fails the build before the first page is rendered.
 */
final class SchemaLoader
{
    private const TOP_LEVEL_KEYS = ['vars', 'collections', 'blocks', 'routes'];

    private const ROUTE_KEYS = ['path', 'paginate', 'blocks', 'page_file', 'collection'];

    /**
     * Top-level var names owned by built-in values (docs/spec.md, section 8): a var
     * "base_path" would be shadowed by "site.base_path", so it is rejected instead. "data"
     * is the prefix of the data values of section 37 (2.0): "data.faq" is a built-in value.
     */
    private const RESERVED_VARS = ['base_path', 'assets_url', 'data'];

    /** @var list<string> */
    private array $errors = [];

    /** @var list<string> */
    private array $warnings = [];

    private readonly CollectionLoader $collections;

    private readonly BlockLoader $blocks;

    public function __construct(
        private readonly SiteConfig $config,
        private readonly ?Logger $logger = null,
    ) {
        $this->collections = new CollectionLoader();
        $this->blocks = new BlockLoader($config);
    }

    public function load(): Schema
    {
        $file = $this->config->routesFile;

        if (!is_file($file)) {
            throw new ForkGenException(sprintf('Routes file "%s" was not found.', $file));
        }

        try {
            /** @var mixed $data */
            $data = Yaml::parseFile($file);
        } catch (ParseException $error) {
            throw new ForkGenException(sprintf('Cannot parse "%s": %s', $file, $error->getMessage()));
        }

        $this->errors = [];
        $this->warnings = [];

        $vars = [];
        $routes = [];
        $collections = [];
        $blocks = [];

        if ($data === null) {
            $this->errors[] = sprintf('Schema "%s" requires a non-empty list "routes".', $file);
        } elseif (!is_array($data) || array_is_list($data)) {
            $this->errors[] = sprintf('Schema "%s" must be a map.', $file);
        } else {
            foreach (array_keys($data) as $key) {
                if (!in_array($key, self::TOP_LEVEL_KEYS, true)) {
                    $this->errors[] = sprintf('Unknown key "%s" in "%s".', $key, $file);
                }
            }

            $vars = array_key_exists('vars', $data) ? $this->vars($data['vars'], $file) : [];
            $collections = array_key_exists('collections', $data)
                ? $this->collections->collections($data['collections'], $file, $this->errors)
                : [];
            $blocks = array_key_exists('blocks', $data)
                ? $this->blocks->siteBlocks($data['blocks'], $file, $this->errors)
                : [];
            $routes = $this->routes($data['routes'] ?? null, $file, $collections);
        }

        $this->checkIncludes();

        if ($this->errors !== []) {
            throw new ForkGenException(implode(PHP_EOL, $this->errors));
        }

        $this->logger?->debug(sprintf(
            'schema: %d route(s), %d collection(s), %d site block(s) from "%s"',
            count($routes),
            count($collections),
            count($blocks),
            $file,
        ));

        return new Schema($vars, $routes, $this->warnings, $collections, $blocks);
    }

    /**
     * Resolves every include of every template (section 19.2). A missing partial must
     * fail the build before the first page is rendered, not silently render an empty
     * block; an invalid name is reported here as well, because the renderer would stop
     * with a parse error only when it reaches that template.
     */
    private function checkIncludes(): void
    {
        $directory = $this->config->templatesDir;

        if (!is_dir($directory)) {
            return;
        }

        $templates = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        );

        foreach ($templates as $template) {
            if (!$template instanceof SplFileInfo || !$template->isFile() || $template->getExtension() !== 'html') {
                continue;
            }

            $name = self::relativeTemplateName($template->getPathname(), $directory);
            $source = (string) file_get_contents($template->getPathname());

            foreach (TemplateScanner::includes($source) as $include) {
                if (!TemplateScanner::isIncludeName($include)) {
                    $this->errors[] = sprintf('Invalid include "%s" in template "%s".', $include, $name);

                    continue;
                }

                if (!is_file($this->config->templateFile($include))) {
                    $this->errors[] = sprintf('Unknown include template "%s" (from "%s").', $include, $name);
                }
            }
        }
    }

    private static function relativeTemplateName(string $path, string $directory): string
    {
        $path = str_replace('\\', '/', $path);
        $base = rtrim(str_replace('\\', '/', (string) (realpath($directory) ?: $directory)), '/');
        $name = str_starts_with($path, $base . '/') ? substr($path, strlen($base) + 1) : basename($path);

        return str_ends_with($name, '.html') ? substr($name, 0, -5) : $name;
    }

    /**
     * Vars are flattened to dotted names; scalars only, lists and null are rejected.
     *
     * @return array<string, string|int|float|bool>
     */
    private function vars(mixed $value, string $file): array
    {
        if (!is_array($value) || array_is_list($value)) {
            $this->errors[] = sprintf('Schema "%s": "vars" must be a map.', $file);

            return [];
        }

        $flat = [];
        $this->flattenVars($value, '', $file, $flat);

        return $flat;
    }

    /**
     * @param array<mixed>                        $vars
     * @param array<string, string|int|float|bool> $flat
     */
    private function flattenVars(array $vars, string $prefix, string $file, array &$flat): void
    {
        foreach ($vars as $key => $leaf) {
            if (!is_string($key) || !self::isFieldName($key)) {
                $this->errors[] = sprintf('Invalid var name "%s" in "%s".', (string) $key, $file);

                continue;
            }

            $path = $prefix === '' ? $key : $prefix . '.' . $key;

            if ($prefix === '' && in_array($key, self::RESERVED_VARS, true)) {
                $this->errors[] = $key === 'data'
                    ? sprintf('Variable "data" in "%s" is reserved by the built-in values "data.*".', $file)
                    : sprintf(
                        'Variable "%s" in "%s" is reserved by the built-in value "site.%s".',
                        $key,
                        $file,
                        $key,
                    );

                continue;
            }

            if (is_array($leaf)) {
                if (array_is_list($leaf)) {
                    $this->errors[] = sprintf('Var "%s" in "%s" must be a scalar, lists are not allowed.', $path, $file);

                    continue;
                }

                $this->flattenVars($leaf, $path, $file, $flat);

                continue;
            }

            if ($leaf === null) {
                $this->errors[] = sprintf('Var "%s" in "%s" must not be null.', $path, $file);

                continue;
            }

            if (!is_scalar($leaf)) {
                $this->errors[] = sprintf('Var "%s" in "%s" must be a scalar.', $path, $file);

                continue;
            }

            $flat[$path] = $leaf;
        }
    }

    /**
     * @param array<string, Collection> $collections
     *
     * @return list<Route>
     */
    private function routes(mixed $value, string $file, array $collections): array
    {
        if ($value === null) {
            $this->errors[] = sprintf('Schema "%s" requires a non-empty list "routes".', $file);

            return [];
        }

        if (!is_array($value) || !array_is_list($value)) {
            $this->errors[] = sprintf('Schema "%s": "routes" must be a list.', $file);

            return [];
        }

        if ($value === []) {
            $this->errors[] = sprintf('Schema "%s" requires a non-empty list "routes".', $file);

            return [];
        }

        $routes = [];
        $seen = [];

        foreach ($value as $index => $entry) {
            $route = $this->route($entry, $index + 1, $file, $collections);

            if ($route === null) {
                continue;
            }

            if (isset($seen[$route->path])) {
                $this->warnings[] = sprintf(
                    'duplicate route "%s": the second definition is unreachable',
                    $route->path,
                );
            } else {
                $seen[$route->path] = true;
            }

            $routes[] = $route;
        }

        return $routes;
    }

    /**
     * @param array<string, Collection> $collections
     */
    private function route(mixed $entry, int $number, string $file, array $collections): ?Route
    {
        if (!is_array($entry) || array_is_list($entry)) {
            $this->errors[] = sprintf('Route #%d in "%s" must be a map.', $number, $file);

            return null;
        }

        $pathValue = $entry['path'] ?? null;
        $path = null;

        if (!is_string($pathValue) || trim($pathValue) === '') {
            $this->errors[] = sprintf('Route #%d in "%s" requires a non-empty string "path".', $number, $file);
        } else {
            $reason = Route::pathError($pathValue);

            if ($reason !== null) {
                $this->errors[] = sprintf('Invalid route path "%s": %s.', $pathValue, $reason);
            } else {
                $path = Route::normalizePath($pathValue);
            }
        }

        $label = $path === null ? sprintf('"#%d"', $number) : sprintf('"%s"', $path);

        foreach (array_keys($entry) as $key) {
            if (!in_array($key, self::ROUTE_KEYS, true)) {
                $this->errors[] = sprintf('Unknown key "%s" in route %s.', $key, $label);
            }
        }

        $paginate = array_key_exists('paginate', $entry);
        $perPage = $paginate ? $this->perPage($entry['paginate'], $label) : null;

        $collection = array_key_exists('collection', $entry)
            ? $this->collections->routeCollection($entry['collection'], $label, $path, $collections, $this->errors)
            : null;

        $pageFile = $this->pageFile($entry, $label, $paginate, $collection);

        if ($path === null) {
            return null;
        }

        $blocks = $this->routeBlocks($entry, $path, $collections);

        $this->checkPagination($paginate, $blocks, $path);

        return new Route($path, $blocks, $perPage, $pageFile, $collection);
    }

    /**
     * "page_file": a single file name of the output root, so "404.html" and "feed.xml"
     * are pages too (section 24.1). A paginated route writes one directory per page and
     * cannot name its output file; the combination is rejected instead of silently
     * ignoring one of the keys. A collection route writes one file per value, so it cannot
     * name one file either (section 26.4). Returns null when the key is absent or broken.
     *
     * @param array<mixed> $entry
     */
    private function pageFile(array $entry, string $label, bool $paginate, ?string $collection): ?string
    {
        if (!array_key_exists('page_file', $entry)) {
            return null;
        }

        $value = $entry['page_file'];

        if (!is_string($value) || trim($value) === '') {
            $this->errors[] = sprintf('Route %s: "page_file" must be a non-empty string.', $label);

            return null;
        }

        $name = trim($value);
        $reason = Route::pageFileError($name);

        if ($reason !== null) {
            $this->errors[] = sprintf('Invalid "page_file" "%s" in route %s: %s.', $name, $label, $reason);

            return null;
        }

        if ($paginate) {
            $this->errors[] = sprintf(
                'Route %s: "page_file" cannot be combined with "paginate" (a paginated route writes one directory per page).',
                $label,
            );

            return null;
        }

        if ($collection !== null) {
            $this->errors[] = sprintf(
                'Route %s generates collection "%s" and must not have "page_file".',
                $label,
                $collection,
            );

            return null;
        }

        return $name;
    }

    /**
     * @param array<mixed>              $entry
     * @param array<string, Collection> $collections
     *
     * @return list<BlockDefinition>
     */
    private function routeBlocks(array $entry, string $path, array $collections): array
    {
        if (!array_key_exists('blocks', $entry)) {
            $this->errors[] = sprintf('Route "%s" has no blocks.', $path);

            return [];
        }

        $blocksValue = $entry['blocks'];

        if (!is_array($blocksValue) || !array_is_list($blocksValue)) {
            $this->errors[] = sprintf('Route "%s": "blocks" must be a list.', $path);

            return [];
        }

        return $this->blocks->blocks($blocksValue, $path, $collections, $this->errors);
    }

    /**
     * "paginate": a map with a single key "per_page" (section 19.1). Returns null when the
     * value is broken; the error is already recorded.
     */
    private function perPage(mixed $value, string $label): ?int
    {
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            $this->errors[] = sprintf('Route %s: "paginate" must be a map.', $label);

            return null;
        }

        foreach (array_keys($value) as $key) {
            if ($key !== 'per_page') {
                $this->errors[] = sprintf('Unknown key "%s" in paginate of route %s.', (string) $key, $label);
            }
        }

        if (!array_key_exists('per_page', $value)) {
            $this->errors[] = sprintf('Route %s: "paginate" requires "per_page".', $label);

            return null;
        }

        $perPage = $value['per_page'];

        if (!is_int($perPage) || $perPage < 1) {
            $this->errors[] = 'Invalid pagination: per_page must be a positive integer.';

            return null;
        }

        return $perPage;
    }

    /**
     * "paginate" and "repeat: page" come in pairs: one collection, one page repeater
     * (section 19.1).
     *
     * @param list<BlockDefinition> $blocks
     */
    private function checkPagination(bool $paginate, array $blocks, string $routePath): void
    {
        $pageBlocks = [];

        foreach ($blocks as $block) {
            if ($block->paginated) {
                $pageBlocks[] = $block->name;
            }
        }

        if (!$paginate) {
            foreach ($pageBlocks as $name) {
                $this->errors[] = sprintf(
                    'Block "%s" in route "%s": repeat: page requires paginate.',
                    $name,
                    $routePath,
                );
            }

            return;
        }

        if ($pageBlocks === []) {
            $this->errors[] = sprintf(
                'Route "%s": paginate requires exactly one block with repeat: page.',
                $routePath,
            );

            return;
        }

        foreach (array_slice($pageBlocks, 1) as $name) {
            $this->errors[] = sprintf(
                'Duplicate repeat: page block "%s" in route "%s".',
                $name,
                $routePath,
            );
        }
    }

    /**
     * Field and block names follow docs/spec.md, section 6.1: a lowercase Latin letter,
     * then lowercase Latin letters, digits, "-" and "_".
     */
    public static function isFieldName(string $name): bool
    {
        return preg_match('/^[a-z][a-z0-9_-]*$/', $name) === 1;
    }
}
