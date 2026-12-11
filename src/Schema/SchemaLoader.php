<?php

declare(strict_types=1);

namespace ForkGen\Schema;

use ForkGen\Config\SiteConfig;
use ForkGen\Exceptions\ForkGenException;
use ForkGen\Render\TemplateScanner;
use ForkGen\Support\Path;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Reads and validates routes.yaml (docs/spec.md, sections 4 and 5).
 *
 * Every problem is collected and thrown as one ForkGenException with one message per
 * line, so a broken schema is fixed in a single pass. Templates are checked here too:
 * a typo in a template name must fail the build, not silently render an empty block.
 * Every include of every template is resolved as well (section 19.2), so a missing
 * partial fails the build before the first page is rendered.
 */
final class SchemaLoader
{
    private const TOP_LEVEL_KEYS = ['vars', 'collections', 'routes'];

    private const ROUTE_KEYS = ['path', 'paginate', 'blocks', 'page_file', 'collection'];

    private const BLOCK_KEYS = [
        'name', 'path', 'template', 'repeat', 'sort', 'order', 'wrap', 'empty', 'separator',
        'collection',
    ];

    private const COLLECTION_KEYS = ['source', 'field', 'group'];

    private const REPEATER_KEYS = ['sort', 'order', 'wrap', 'empty', 'separator'];

    private const RESERVED_NAMES = ['site', 'dir', 'env', 'now', 'item', 'page'];

    /**
     * Top-level var names owned by built-in values (docs/spec.md, section 8): a var
     * "base_path" would be shadowed by "site.base_path", so it is rejected instead.
     */
    private const RESERVED_VARS = ['base_path', 'assets_url'];

    private const DIR_SORT_KEYS = ['dir.name', 'dir.path', 'dir.url', 'dir.mtime'];

    /** @var list<string> */
    private array $errors = [];

    /** @var list<string> */
    private array $warnings = [];

    /** @var array<string, true> collections already used by a route (section 26.4) */
    private array $collectionRoutes = [];

    public function __construct(private readonly SiteConfig $config)
    {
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
        $this->collectionRoutes = [];

        $vars = [];
        $routes = [];
        $collections = [];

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
                ? $this->collections($data['collections'], $file)
                : [];
            $routes = $this->routes($data['routes'] ?? null, $file, $collections);
        }

        $this->checkIncludes();

        if ($this->errors !== []) {
            throw new ForkGenException(implode(PHP_EOL, $this->errors));
        }

        return new Schema($vars, $routes, $this->warnings, $collections);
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
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)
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
                $this->errors[] = sprintf(
                    'Variable "%s" in "%s" is reserved by the built-in value "site.%s".',
                    $key,
                    $file,
                    $key
                );

                continue;
            }

            if (is_array($leaf)) {
                if (array_is_list($leaf) || $leaf === []) {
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
     * "collections": a map "name => description" (section 26.4). A collection names the
     * directories that hold records, the field with the values and, optionally, a date
     * group: the same field turns into month or year pages.
     *
     * @return array<string, Collection>
     */
    private function collections(mixed $value, string $file): array
    {
        if (!is_array($value) || array_is_list($value)) {
            $this->errors[] = sprintf('Schema "%s": "collections" must be a map.', $file);

            return [];
        }

        $collections = [];

        foreach ($value as $name => $data) {
            $collection = $this->collection((string) $name, $data, $file);

            if ($collection !== null) {
                $collections[$collection->name] = $collection;
            }
        }

        return $collections;
    }

    private function collection(string $name, mixed $data, string $file): ?Collection
    {
        if (!Route::isDirectoryName($name)) {
            $this->errors[] = sprintf('Invalid collection name "%s" in "%s".', $name, $file);

            return null;
        }

        if (!is_array($data) || ($data !== [] && array_is_list($data))) {
            $this->errors[] = sprintf('Collection "%s" in "%s" must be a map.', $name, $file);

            return null;
        }

        foreach (array_keys($data) as $key) {
            if (!in_array($key, self::COLLECTION_KEYS, true)) {
                $this->errors[] = sprintf('Unknown key "%s" in collection "%s".', (string) $key, $name);
            }
        }

        $source = $this->collectionSource($data['source'] ?? null, $name);
        $field = $this->collectionField($data['field'] ?? null, $name);
        $group = $this->collectionGroup($data, $name);

        if ($source === null || $field === null) {
            return null;
        }

        return new Collection($name, $source, $field, $group);
    }

    /**
     * "source": the pattern of the record directories, the same patterns as a route path
     * (section 4.3). Returns null when the key is absent or broken.
     */
    private function collectionSource(mixed $value, string $name): ?string
    {
        if (!is_string($value) || trim($value) === '') {
            $this->errors[] = sprintf('Collection "%s" must declare "source".', $name);

            return null;
        }

        $reason = Route::pathError($value);

        if ($reason !== null) {
            $this->errors[] = sprintf('Invalid "source" "%s" in collection "%s": %s.', $value, $name, $reason);

            return null;
        }

        return Route::normalizePath($value);
    }

    /**
     * "field": the name of the field whose values build the collections of the records.
     * Returns null when the key is absent or broken.
     */
    private function collectionField(mixed $value, string $name): ?string
    {
        if (!is_string($value) || trim($value) === '') {
            $this->errors[] = sprintf('Collection "%s" must declare "field".', $name);

            return null;
        }

        if (!self::isFieldName(trim($value))) {
            $this->errors[] = sprintf('Invalid field name "%s" in collection "%s".', trim($value), $name);

            return null;
        }

        return trim($value);
    }

    /**
     * "group": "month" or "year" turns the values into date periods; without it a value is
     * a value (tags). Returns null when the key is absent or broken.
     *
     * @param array<mixed> $data
     */
    private function collectionGroup(array $data, string $name): ?string
    {
        if (!array_key_exists('group', $data)) {
            return null;
        }

        $group = $data['group'];

        if ($group === Collection::GROUP_MONTH || $group === Collection::GROUP_YEAR) {
            return $group;
        }

        $this->errors[] = sprintf(
            'Invalid "group" "%s" in collection "%s": expected "month" or "year".',
            is_scalar($group) ? (string) $group : gettype($group),
            $name
        );

        return null;
    }

    /**
     * "collection" of a route: the name of a declared collection. The path of the route is
     * the form of a value, so it must repeat the value in wildcard segments, has no "**"
     * and one collection generates the pages of one route (section 26.4). Returns null when
     * the key is broken.
     *
     * @param array<string, Collection> $collections
     */
    private function routeCollection(mixed $value, string $label, ?string $path, array $collections): ?string
    {
        if (!is_string($value) || trim($value) === '') {
            $this->errors[] = sprintf('Route %s: "collection" must be a non-empty string.', $label);

            return null;
        }

        $name = trim($value);
        $collection = $collections[$name] ?? null;

        if ($collection === null) {
            $this->errors[] = sprintf('Unknown collection "%s" in route %s.', $name, $label);

            return null;
        }

        if ($path !== null) {
            $this->checkCollectionPath($path, $collection);
        }

        if (isset($this->collectionRoutes[$name])) {
            $this->errors[] = sprintf('Collection "%s" is used by more than one route.', $name);
        }

        $this->collectionRoutes[$name] = true;

        return $name;
    }

    /**
     * The path of a collection route is the URL form of a value: one wildcard segment per
     * segment of the value, no "**" (a value is not a tree).
     */
    private function checkCollectionPath(string $path, Collection $collection): void
    {
        $wildcards = 0;

        foreach (Route::segments($path) as $segment) {
            if ($segment === '**') {
                $this->errors[] = sprintf(
                    'Route "%s" generates collection "%s": "**" is not allowed.',
                    $path,
                    $collection->name
                );

                return;
            }

            if ($segment === '*') {
                $wildcards++;
            }
        }

        $expected = $collection->segments();

        if ($wildcards !== $expected) {
            $this->errors[] = sprintf(
                'Route "%s" generates collection "%s"%s and must have %d wildcard segment%s.',
                $path,
                $collection->name,
                $collection->group === null ? '' : sprintf(' with "group: %s"', $collection->group),
                $expected,
                $expected === 1 ? '' : 's'
            );
        }
    }

    /**
     * "collection" of a block: its items are the records of the current collection page
     * (section 26.6), so the block has no path of its own. The unknown name and the missing
     * "repeat" are reported, but the name is returned as is: the block is unusable, yet the
     * remaining blocks must still be checked.
     *
     * @param array<string, Collection> $collections
     */
    private function blockCollection(mixed $value, string $display, string $routePath, array $collections): ?string
    {
        if (!is_string($value) || trim($value) === '') {
            $this->errors[] = sprintf(
                'Block %s in route "%s": "collection" must be a non-empty string.',
                $display,
                $routePath
            );

            return null;
        }

        $name = trim($value);

        if (!isset($collections[$name])) {
            $this->errors[] = sprintf(
                'Unknown collection "%s" in block %s of route "%s".',
                $name,
                $display,
                $routePath
            );
        }

        return $name;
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
                    $route->path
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
            ? $this->routeCollection($entry['collection'], $label, $path, $collections)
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
                $label
            );

            return null;
        }

        if ($collection !== null) {
            $this->errors[] = sprintf(
                'Route %s generates collection "%s" and must not have "page_file".',
                $label,
                $collection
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

        return $this->blocks($blocksValue, $path, $collections);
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
                    $routePath
                );
            }

            return;
        }

        if ($pageBlocks === []) {
            $this->errors[] = sprintf(
                'Route "%s": paginate requires exactly one block with repeat: page.',
                $routePath
            );

            return;
        }

        foreach (array_slice($pageBlocks, 1) as $name) {
            $this->errors[] = sprintf(
                'Duplicate repeat: page block "%s" in route "%s".',
                $name,
                $routePath
            );
        }
    }

    /**
     * @param list<mixed>               $blocks
     * @param array<string, Collection> $collections
     *
     * @return list<BlockDefinition>
     */
    private function blocks(array $blocks, string $routePath, array $collections): array
    {
        if ($blocks === []) {
            $this->errors[] = sprintf('Route "%s" has no blocks.', $routePath);

            return [];
        }

        $result = [];
        $names = [];

        foreach ($blocks as $index => $data) {
            $number = $index + 1;

            if (!is_array($data) || array_is_list($data)) {
                $this->errors[] = sprintf('Block #%d in route "%s" must be a map.', $number, $routePath);

                continue;
            }

            $definition = $this->block($data, $number, $routePath, $names, $collections);

            if ($definition !== null) {
                $result[] = $definition;
            }
        }

        return $result;
    }

    /**
     * @param array<mixed>              $data
     * @param array<string, true>       $names       names already used in this route
     * @param array<string, Collection> $collections
     */
    private function block(array $data, int $number, string $routePath, array &$names, array $collections): ?BlockDefinition
    {
        $name = $data['name'] ?? null;
        $display = sprintf('#%d', $number);
        $validName = false;

        if (!is_string($name) || $name === '') {
            $this->errors[] = sprintf('Block #%d in route "%s" requires a non-empty string "name".', $number, $routePath);
        } else {
            $display = sprintf('"%s"', $name);

            if (in_array($name, self::RESERVED_NAMES, true)) {
                $this->errors[] = sprintf('Block name "%s" is reserved in route "%s".', $name, $routePath);
            } elseif (!self::isFieldName($name)) {
                $this->errors[] = sprintf('Invalid block name "%s" in route "%s".', $name, $routePath);
            } elseif (isset($names[$name])) {
                $this->errors[] = sprintf('Duplicate block name "%s" in route "%s".', $name, $routePath);
            } else {
                $names[$name] = true;
                $validName = true;
            }
        }

        foreach (array_keys($data) as $key) {
            if (!in_array($key, self::BLOCK_KEYS, true)) {
                $this->errors[] = sprintf('Unknown key "%s" in block %s of route "%s".', $key, $display, $routePath);
            }
        }

        [$path, $isList] = $this->blockPath($data['path'] ?? null, $display, $routePath);

        $collection = array_key_exists('collection', $data)
            ? $this->blockCollection($data['collection'], $display, $routePath, $collections)
            : null;

        if ($collection !== null && ($path !== '' || $isList)) {
            $this->errors[] = sprintf(
                'Block %s of route "%s" has "collection" and "path"; choose one.',
                $display,
                $routePath
            );
        }

        $template = array_key_exists('template', $data)
            ? $this->templateName($data['template'], 'template', $display, $routePath)
            : null;

        $wrap = array_key_exists('wrap', $data)
            ? $this->templateName($data['wrap'], 'wrap', $display, $routePath)
            : null;

        $empty = array_key_exists('empty', $data)
            ? $this->templateName($data['empty'], 'empty', $display, $routePath)
            : null;

        [$repeats, $range, $paginated] = $this->repeat(
            $data['repeat'] ?? null,
            $isList || $collection !== null,
            $display,
            $routePath
        );

        if ($collection !== null && !array_key_exists('repeat', $data)) {
            $this->errors[] = sprintf(
                'Block %s of route "%s" has "collection" without "repeat".',
                $display,
                $routePath
            );

            $repeats = false;
        }

        $sort = array_key_exists('sort', $data)
            ? $this->sortKey($data['sort'], $display, $routePath)
            : 'dir.name';

        $order = array_key_exists('order', $data)
            ? $this->order($data['order'], $display, $routePath)
            : 'asc';

        $separator = "\n";

        if (array_key_exists('separator', $data)) {
            if (is_string($data['separator'])) {
                $separator = $data['separator'];
            } else {
                $this->errors[] = sprintf(
                    'Block %s in route "%s": "separator" must be a string.',
                    $display,
                    $routePath
                );
            }
        }

        if (!$repeats) {
            foreach (self::REPEATER_KEYS as $key) {
                if (array_key_exists($key, $data)) {
                    $this->errors[] = sprintf(
                        'Block %s in route "%s": "%s" requires a repeat block.',
                        $display,
                        $routePath,
                        $key
                    );
                }
            }
        }

        if (!$validName) {
            return null;
        }

        return new BlockDefinition(
            name: (string) $name,
            path: $path,
            isList: $isList,
            template: $template,
            repeats: $repeats,
            range: $range,
            sort: $sort,
            order: $order,
            wrap: $wrap,
            empty: $empty,
            separator: $separator,
            paginated: $paginated,
            collection: $collection,
        );
    }

    /**
     * @return array{0: bool, 1: array{0: int, 1: int}|null, 2: bool}
     *         repeats flag, the 1-based range and the "repeat: page" flag
     */
    private function repeat(mixed $value, bool $isList, string $display, string $routePath): array
    {
        if ($value === null) {
            return [$isList, null, false];
        }

        if (!is_string($value)) {
            $this->errors[] = sprintf(
                'Block %s in route "%s": "repeat" must be a string.',
                $display,
                $routePath
            );

            return [$isList, null, false];
        }

        if ($value === 'all') {
            if (!$isList) {
                $this->errors[] = sprintf(
                    'Block %s in route "%s": "repeat" requires a list path ("[]").',
                    $display,
                    $routePath
                );
            }

            return [true, null, false];
        }

        if ($value === 'page') {
            if (!$isList) {
                $this->errors[] = sprintf(
                    'Block %s in route "%s": "repeat" requires a list path ("[]").',
                    $display,
                    $routePath
                );
            }

            return [true, null, true];
        }

        if (preg_match('/^range\[([1-9]\d*):([1-9]\d*)\]$/', $value, $matches) === 1) {
            if (!$isList) {
                $this->errors[] = sprintf(
                    'Block %s in route "%s": "repeat" requires a list path ("[]").',
                    $display,
                    $routePath
                );
            }

            return [true, [(int) $matches[1], (int) $matches[2]], false];
        }

        $this->errors[] = sprintf(
            'Block %s in route "%s": invalid repeat "%s", expected "all", "range[start:end]" or "page".',
            $display,
            $routePath,
            $value
        );

        return [$isList, null, false];
    }

    private function sortKey(mixed $value, string $display, string $routePath): string
    {
        if (!is_string($value) || trim($value) === '') {
            $this->errors[] = sprintf(
                'Block %s in route "%s": "sort" must be a non-empty string.',
                $display,
                $routePath
            );

            return 'dir.name';
        }

        $sort = trim($value);

        if (in_array($sort, self::DIR_SORT_KEYS, true)) {
            return $sort;
        }

        if (self::isFieldName($sort) && !in_array($sort, self::RESERVED_NAMES, true)) {
            return $sort;
        }

        $this->errors[] = sprintf(
            'Sort key "%s" is not supported in block %s of route "%s".',
            $sort,
            $display,
            $routePath
        );

        return 'dir.name';
    }

    private function order(mixed $value, string $display, string $routePath): string
    {
        if ($value === 'asc' || $value === 'desc') {
            return $value;
        }

        $this->errors[] = sprintf(
            'Block %s in route "%s": invalid order "%s", expected "asc" or "desc".',
            $display,
            $routePath,
            is_scalar($value) ? (string) $value : gettype($value)
        );

        return 'asc';
    }

    /**
     * Resolves a template name to "<templates_dir>/<name>.html" and checks the file.
     */
    private function templateName(mixed $value, string $option, string $display, string $routePath): ?string
    {
        if (!is_string($value) || trim($value) === '') {
            $this->errors[] = sprintf(
                'Block %s in route "%s": "%s" must be a non-empty string.',
                $display,
                $routePath,
                $option
            );

            return null;
        }

        $name = trim($value);

        if (str_contains($name, '\\') || str_starts_with($name, '/')) {
            return $this->invalidTemplate($name, $display, $routePath);
        }

        foreach (explode('/', $name) as $segment) {
            if ($segment === '' || $segment[0] === '.') {
                return $this->invalidTemplate($name, $display, $routePath);
            }
        }

        if (str_contains($name, '.')) {
            $this->errors[] = sprintf(
                'Template name must omit the extension: "%s".',
                substr($name, 0, (int) strrpos($name, '.'))
            );

            return null;
        }

        $file = $this->config->templateFile($name);
        $root = realpath($this->config->templatesDir);
        $real = realpath($file);

        if (!is_file($file) || $root === false || $real === false || !Path::isInside($root, $real)) {
            $this->errors[] = sprintf(
                'Template "%s" was not found in "%s".',
                $name,
                $this->config->templatesDir
            );

            return null;
        }

        return $name;
    }

    private function invalidTemplate(string $name, string $display, string $routePath): ?string
    {
        $this->errors[] = sprintf(
            'Invalid template name "%s" in block %s of route "%s".',
            $name,
            $display,
            $routePath
        );

        return null;
    }

    /**
     * @return array{0: string, 1: bool} normalized path and whether it is a list ("[]")
     */
    private function blockPath(mixed $value, string $display, string $routePath): array
    {
        if ($value === null) {
            return ['', false];
        }

        if (!is_string($value)) {
            $this->errors[] = sprintf(
                'Block %s in route "%s": "path" must be a string.',
                $display,
                $routePath
            );

            return ['', false];
        }

        $path = trim($value);
        $isList = str_ends_with($path, '[]');

        if ($isList) {
            $path = substr($path, 0, -2);
        }

        if (str_contains($path, '\\')) {
            $this->errors[] = sprintf(
                'Block %s in route "%s": path "%s" must use "/" as the separator.',
                $display,
                $routePath,
                $value
            );

            return ['', $isList];
        }

        if (str_contains($path, '[') || str_contains($path, ']')) {
            $this->errors[] = sprintf(
                'Block %s in route "%s": "[]" is allowed only at the end of "%s".',
                $display,
                $routePath,
                $value
            );

            return ['', $isList];
        }

        if ($path === '' || $path === '.') {
            return ['', $isList];
        }

        $absolute = str_starts_with($path, '/');
        $segments = [];

        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            if ($segment === '..') {
                $last = $segments === [] ? null : $segments[count($segments) - 1];

                if ($last === null || $last === '..') {
                    if ($absolute) {
                        $this->errors[] = sprintf(
                            'Block %s in route "%s": path "%s" escapes the content root.',
                            $display,
                            $routePath,
                            $value
                        );

                        return ['', $isList];
                    }

                    $segments[] = '..';

                    continue;
                }

                array_pop($segments);

                continue;
            }

            if (!Route::isDirectoryName($segment)) {
                $this->errors[] = sprintf(
                    'Block %s in route "%s": path "%s" contains an invalid directory name "%s".',
                    $display,
                    $routePath,
                    $value,
                    $segment
                );

                return ['', $isList];
            }

            $segments[] = $segment;
        }

        if ($segments === []) {
            return ['', $isList];
        }

        $normalized = implode('/', $segments);

        return [$absolute ? '/' . $normalized : $normalized, $isList];
    }

    /**
     * Field and block names follow docs/spec.md, section 6.1: a lowercase letter, then
     * lowercase letters, digits, "-" and "_".
     */
    private static function isFieldName(string $name): bool
    {
        return preg_match('/^\p{Ll}[\p{Ll}\p{Nd}_-]*$/u', $name) === 1;
    }
}
