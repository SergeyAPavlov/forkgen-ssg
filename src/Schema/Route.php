<?php

declare(strict_types=1);

namespace ForkGen\Schema;

/**
 * A route from routes.yaml: a directory pattern and the blocks rendered for it.
 *
 * Patterns (docs/spec.md, section 4.3) are absolute and anchored:
 *   /          the content root;
 *   /about     exactly /about;
 *   /blog/*    exactly one segment after /blog;
 *   /blog/**   zero or more segments after /blog, allowed only as the last segment.
 *
 * "perPage" comes from "paginate": the route yields one page per slice of its
 * collection (section 19.1); null means the route is not paginated.
 *
 * "pageFile" comes from "page_file" (section 24.1): the page is written to that file of the
 * output root instead of "<directory>/index.html", so "404.html" and "feed.xml" become pages
 * like any other. null means the directory layout of section 10.1.
 *
 * "collection" comes from "collection" (section 26.4): the route generates the pages of one
 * collection value each ("/tags/*"), and its path is the form of the value. Such a route
 * never matches a directory, so a page per value is built from the index only.
 */
final class Route
{
    public readonly string $path;

    /** @var list<BlockDefinition> */
    public readonly array $blocks;

    private readonly string $pattern;

    /**
     * @param list<BlockDefinition> $blocks
     */
    public function __construct(
        string $path,
        array $blocks,
        public readonly ?int $perPage = null,
        public readonly ?string $pageFile = null,
        public readonly ?string $collection = null,
    ) {
        $this->path = self::normalizePath($path);
        $this->blocks = $blocks;
        $this->pattern = self::compile($this->path);
    }

    /**
     * "/blog/" and "/blog" are the same route; "/" stays the root.
     */
    public static function normalizePath(string $path): string
    {
        $segments = array_values(array_filter(
            explode('/', $path),
            static fn (string $segment): bool => $segment !== ''
        ));

        return $segments === [] ? '/' : '/' . implode('/', $segments);
    }

    /**
     * @return list<string>
     */
    public static function segments(string $path): array
    {
        $trimmed = trim(self::normalizePath($path), '/');

        return $trimmed === '' ? [] : explode('/', $trimmed);
    }

    /**
     * Returns the reason why the pattern is invalid, or null when it is valid.
     */
    public static function pathError(string $path): ?string
    {
        if (trim($path) === '') {
            return 'must not be empty';
        }

        if (!str_starts_with($path, '/')) {
            return 'must start with "/"';
        }

        $segments = self::segments($path);
        $last = count($segments) - 1;

        foreach ($segments as $index => $segment) {
            if ($segment === '**') {
                if ($index !== $last) {
                    return '"**" is allowed only as the last segment';
                }

                continue;
            }

            if ($segment === '*') {
                continue;
            }

            if (str_contains($segment, '*')) {
                return '"*" must be a whole segment';
            }

            if (!self::isDirectoryName($segment)) {
                return sprintf('segment "%s" is not a valid directory name', $segment);
            }
        }

        return null;
    }

    /**
     * Directory names follow docs/spec.md, section 3.1: lowercase letters, digits, "-"
     * and "_"; a leading "_" marks a service directory, which routes never match anyway.
     */
    public static function isDirectoryName(string $name): bool
    {
        return preg_match('/^[\p{Ll}_][\p{Ll}\p{Nd}_-]*$/u', $name) === 1;
    }

    /**
     * Returns the reason why "page_file" is not a usable file name, or null when it is.
     * The name is a single segment of the output root: no separators, no ".." and no
     * leading dot, so a page cannot be written outside "output_dir" (sections 11 and 24.1).
     * Lowercase only, like directory names (3.1) and "assets_dir" (10.3): an uppercase name
     * would land on a case-insensitive file system as the same file as its lowercase twin.
     */
    public static function pageFileError(string $name): ?string
    {
        if (trim($name) === '') {
            return 'must not be empty';
        }

        if (preg_match('/^[a-z0-9][a-z0-9._-]*$/', $name) !== 1) {
            return 'only lowercase letters, digits, ".", "-" and "_" are allowed, and the name must start with a lowercase letter or a digit';
        }

        return null;
    }

    /**
     * @param string $directory directory path relative to the content root, "/" for the root
     */
    public function matches(string $directory): bool
    {
        return preg_match($this->pattern, self::normalizePath($directory)) === 1;
    }

    private static function compile(string $path): string
    {
        $pattern = '';

        foreach (self::segments($path) as $segment) {
            $pattern .= match ($segment) {
                '**' => '(?:/.*)?',
                '*' => '/[^/]+',
                default => '/' . preg_quote($segment, '#'),
            };
        }

        return '#^' . ($pattern === '' ? '/' : $pattern) . '$#uD';
    }
}
