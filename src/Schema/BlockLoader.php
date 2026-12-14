<?php

declare(strict_types=1);

namespace ForkGen\Schema;

use ForkGen\Config\SiteConfig;
use ForkGen\Support\Path;

/**
 * Validates the blocks of a route (docs/spec.md, section 5): names, paths, templates and
 * repeaters, including the "collection" key of a block. Errors are pushed into the shared
 * list of the SchemaLoader, so the messages keep the report order of the rest of the schema.
 */
final class BlockLoader
{
    private const BLOCK_KEYS = [
        'name', 'path', 'template', 'repeat', 'sort', 'order', 'wrap', 'empty', 'separator',
        'collection',
    ];

    private const REPEATER_KEYS = ['sort', 'order', 'wrap', 'empty', 'separator'];

    private const RESERVED_NAMES = ['site', 'dir', 'env', 'now', 'item', 'page'];

    private const DIR_SORT_KEYS = ['dir.name', 'dir.path', 'dir.url', 'dir.mtime'];

    public function __construct(private readonly SiteConfig $config) {}

    /**
     * @param list<mixed>               $blocks
     * @param array<string, Collection> $collections
     * @param list<string>              $errors
     *
     * @return list<BlockDefinition>
     */
    public function blocks(array $blocks, string $routePath, array $collections, array &$errors): array
    {
        if ($blocks === []) {
            $errors[] = sprintf('Route "%s" has no blocks.', $routePath);

            return [];
        }

        $result = [];
        $names = [];

        foreach ($blocks as $index => $data) {
            $number = $index + 1;

            if (!is_array($data) || array_is_list($data)) {
                $errors[] = sprintf('Block #%d in route "%s" must be a map.', $number, $routePath);

                continue;
            }

            $definition = $this->block($data, $number, $routePath, $names, $collections, $errors);

            if ($definition !== null) {
                $result[] = $definition;
            }
        }

        return $result;
    }

    /**
     * "collection" of a block: its items are the records of the current collection page
     * (section 26.6), so the block has no path of its own. The unknown name and the missing
     * "repeat" are reported, but the name is returned as is: the block is unusable, yet the
     * remaining blocks must still be checked.
     *
     * @param array<string, Collection> $collections
     * @param list<string>              $errors
     */
    private function blockCollection(mixed $value, string $display, string $routePath, array $collections, array &$errors): ?string
    {
        if (!is_string($value) || trim($value) === '') {
            $errors[] = sprintf(
                'Block %s in route "%s": "collection" must be a non-empty string.',
                $display,
                $routePath,
            );

            return null;
        }

        $name = trim($value);

        if (!isset($collections[$name])) {
            $errors[] = sprintf(
                'Unknown collection "%s" in block %s of route "%s".',
                $name,
                $display,
                $routePath,
            );
        }

        return $name;
    }

    /**
     * @param array<mixed>              $data
     * @param array<string, true>       $names       names already used in this route
     * @param array<string, Collection> $collections
     * @param list<string>              $errors
     */
    private function block(array $data, int $number, string $routePath, array &$names, array $collections, array &$errors): ?BlockDefinition
    {
        $name = $data['name'] ?? null;
        $display = sprintf('#%d', $number);
        $validName = false;

        if (!is_string($name) || $name === '') {
            $errors[] = sprintf('Block #%d in route "%s" requires a non-empty string "name".', $number, $routePath);
        } else {
            $display = sprintf('"%s"', $name);

            if (in_array($name, self::RESERVED_NAMES, true)) {
                $errors[] = sprintf('Block name "%s" is reserved in route "%s".', $name, $routePath);
            } elseif (!SchemaLoader::isFieldName($name)) {
                $errors[] = sprintf('Invalid block name "%s" in route "%s".', $name, $routePath);
            } elseif (isset($names[$name])) {
                $errors[] = sprintf('Duplicate block name "%s" in route "%s".', $name, $routePath);
            } else {
                $names[$name] = true;
                $validName = true;
            }
        }

        foreach (array_keys($data) as $key) {
            if (!in_array($key, self::BLOCK_KEYS, true)) {
                $errors[] = sprintf('Unknown key "%s" in block %s of route "%s".', $key, $display, $routePath);
            }
        }

        [$path, $isList] = $this->blockPath($data['path'] ?? null, $display, $routePath, $errors);

        $collection = array_key_exists('collection', $data)
            ? $this->blockCollection($data['collection'], $display, $routePath, $collections, $errors)
            : null;

        if ($collection !== null && ($path !== '' || $isList)) {
            $errors[] = sprintf(
                'Block %s of route "%s" has "collection" and "path"; choose one.',
                $display,
                $routePath,
            );
        }

        $template = array_key_exists('template', $data)
            ? $this->templateName($data['template'], 'template', $display, $routePath, $errors)
            : null;

        $wrap = array_key_exists('wrap', $data)
            ? $this->templateName($data['wrap'], 'wrap', $display, $routePath, $errors)
            : null;

        $empty = array_key_exists('empty', $data)
            ? $this->templateName($data['empty'], 'empty', $display, $routePath, $errors)
            : null;

        [$repeats, $range, $paginated] = $this->repeat(
            $data['repeat'] ?? null,
            $isList || $collection !== null,
            $display,
            $routePath,
            $errors,
        );

        if ($collection !== null && !array_key_exists('repeat', $data)) {
            $errors[] = sprintf(
                'Block %s of route "%s" has "collection" without "repeat".',
                $display,
                $routePath,
            );

            $repeats = false;
        }

        $sort = array_key_exists('sort', $data)
            ? $this->sortKey($data['sort'], $display, $routePath, $errors)
            : 'dir.name';

        $order = array_key_exists('order', $data)
            ? $this->order($data['order'], $display, $routePath, $errors)
            : 'asc';

        $separator = "\n";

        if (array_key_exists('separator', $data)) {
            if (is_string($data['separator'])) {
                $separator = $data['separator'];
            } else {
                $errors[] = sprintf(
                    'Block %s in route "%s": "separator" must be a string.',
                    $display,
                    $routePath,
                );
            }
        }

        if (!$repeats) {
            foreach (self::REPEATER_KEYS as $key) {
                if (array_key_exists($key, $data)) {
                    $errors[] = sprintf(
                        'Block %s in route "%s": "%s" requires a repeat block.',
                        $display,
                        $routePath,
                        $key,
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
     * @param list<string> $errors
     *
     * @return array{0: bool, 1: array{0: int, 1: int}|null, 2: bool}
     *         repeats flag, the 1-based range and the "repeat: page" flag
     */
    private function repeat(mixed $value, bool $isList, string $display, string $routePath, array &$errors): array
    {
        if ($value === null) {
            return [$isList, null, false];
        }

        if (!is_string($value)) {
            $errors[] = sprintf(
                'Block %s in route "%s": "repeat" must be a string.',
                $display,
                $routePath,
            );

            return [$isList, null, false];
        }

        if ($value === 'all') {
            if (!$isList) {
                $errors[] = sprintf(
                    'Block %s in route "%s": "repeat" requires a list path ("[]").',
                    $display,
                    $routePath,
                );
            }

            return [true, null, false];
        }

        if ($value === 'page') {
            if (!$isList) {
                $errors[] = sprintf(
                    'Block %s in route "%s": "repeat" requires a list path ("[]").',
                    $display,
                    $routePath,
                );
            }

            return [true, null, true];
        }

        if (preg_match('/^range\[([1-9]\d*):([1-9]\d*)\]$/', $value, $matches) === 1) {
            if (!$isList) {
                $errors[] = sprintf(
                    'Block %s in route "%s": "repeat" requires a list path ("[]").',
                    $display,
                    $routePath,
                );
            }

            return [true, [(int) $matches[1], (int) $matches[2]], false];
        }

        $errors[] = sprintf(
            'Block %s in route "%s": invalid repeat "%s", expected "all", "range[start:end]" or "page".',
            $display,
            $routePath,
            $value,
        );

        return [$isList, null, false];
    }

    /**
     * @param list<string> $errors
     */
    private function sortKey(mixed $value, string $display, string $routePath, array &$errors): string
    {
        if (!is_string($value) || trim($value) === '') {
            $errors[] = sprintf(
                'Block %s in route "%s": "sort" must be a non-empty string.',
                $display,
                $routePath,
            );

            return 'dir.name';
        }

        $sort = trim($value);

        if (in_array($sort, self::DIR_SORT_KEYS, true)) {
            return $sort;
        }

        if (SchemaLoader::isFieldName($sort) && !in_array($sort, self::RESERVED_NAMES, true)) {
            return $sort;
        }

        $errors[] = sprintf(
            'Sort key "%s" is not supported in block %s of route "%s".',
            $sort,
            $display,
            $routePath,
        );

        return 'dir.name';
    }

    /**
     * @param list<string> $errors
     */
    private function order(mixed $value, string $display, string $routePath, array &$errors): string
    {
        if ($value === 'asc' || $value === 'desc') {
            return $value;
        }

        $errors[] = sprintf(
            'Block %s in route "%s": invalid order "%s", expected "asc" or "desc".',
            $display,
            $routePath,
            is_scalar($value) ? (string) $value : gettype($value),
        );

        return 'asc';
    }

    /**
     * Resolves a template name to "<templates_dir>/<name>.html" and checks the file.
     *
     * @param list<string> $errors
     */
    private function templateName(mixed $value, string $option, string $display, string $routePath, array &$errors): ?string
    {
        if (!is_string($value) || trim($value) === '') {
            $errors[] = sprintf(
                'Block %s in route "%s": "%s" must be a non-empty string.',
                $display,
                $routePath,
                $option,
            );

            return null;
        }

        $name = trim($value);

        if (str_contains($name, '\\') || str_starts_with($name, '/')) {
            $this->invalidTemplate($name, $display, $routePath, $errors);

            return null;
        }

        foreach (explode('/', $name) as $segment) {
            if ($segment === '' || $segment[0] === '.') {
                $this->invalidTemplate($name, $display, $routePath, $errors);

                return null;
            }
        }

        if (str_contains($name, '.')) {
            $errors[] = sprintf(
                'Template name must omit the extension: "%s".',
                substr($name, 0, (int) strrpos($name, '.')),
            );

            return null;
        }

        $file = $this->config->templateFile($name);
        $root = realpath($this->config->templatesDir);
        $real = realpath($file);

        if (!is_file($file) || $root === false || $real === false || !Path::isInside($root, $real)) {
            $errors[] = sprintf(
                'Template "%s" was not found in "%s".',
                $name,
                $this->config->templatesDir,
            );

            return null;
        }

        return $name;
    }

    /**
     * @param list<string> $errors
     */
    private function invalidTemplate(string $name, string $display, string $routePath, array &$errors): void
    {
        $errors[] = sprintf(
            'Invalid template name "%s" in block %s of route "%s".',
            $name,
            $display,
            $routePath,
        );
    }

    /**
     * @param list<string> $errors
     *
     * @return array{0: string, 1: bool} normalized path and whether it is a list ("[]")
     */
    private function blockPath(mixed $value, string $display, string $routePath, array &$errors): array
    {
        if ($value === null) {
            return ['', false];
        }

        if (!is_string($value)) {
            $errors[] = sprintf(
                'Block %s in route "%s": "path" must be a string.',
                $display,
                $routePath,
            );

            return ['', false];
        }

        $path = trim($value);
        $isList = str_ends_with($path, '[]');

        if ($isList) {
            $path = substr($path, 0, -2);
        }

        if (str_contains($path, '\\')) {
            $errors[] = sprintf(
                'Block %s in route "%s": path "%s" must use "/" as the separator.',
                $display,
                $routePath,
                $value,
            );

            return ['', $isList];
        }

        if (str_contains($path, '[') || str_contains($path, ']')) {
            $errors[] = sprintf(
                'Block %s in route "%s": "[]" is allowed only at the end of "%s".',
                $display,
                $routePath,
                $value,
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
                        $errors[] = sprintf(
                            'Block %s in route "%s": path "%s" escapes the content root.',
                            $display,
                            $routePath,
                            $value,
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
                $errors[] = sprintf(
                    'Block %s in route "%s": path "%s" contains an invalid directory name "%s".',
                    $display,
                    $routePath,
                    $value,
                    $segment,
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
}
