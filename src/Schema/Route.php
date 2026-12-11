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
    public function __construct(string $path, array $blocks, public readonly ?int $perPage = null)
    {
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
