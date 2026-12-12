<?php

declare(strict_types=1);

namespace ForkGen\Support;

/**
 * Path containment used by the config, the schema, the content tree and the generator
 * (docs/spec.md, sections 2, 5, 10.4 and 11.3).
 *
 * Both sides go through realpath(), so ".." and symlinks cannot hide an overlap, and the
 * comparison folds case on Windows. A path that does not exist yet is compared as
 * written, which is enough for the config checks that run before anything is created.
 */
final class Path
{
    /**
     * Whether $path is $parent or lies inside it.
     */
    public static function isInside(string $parent, string $path): bool
    {
        $parent = self::comparable($parent);
        $path = self::comparable($path);

        if ($path === $parent) {
            return true;
        }

        return str_starts_with($path, rtrim($parent, '/') . '/');
    }

    /**
     * Normalized form for comparison: realpath, forward slashes, no trailing slash,
     * lowercase on Windows, "/" for the filesystem root. A path that does not exist yet
     * is collapsed textually, so ".." in a future directory still compares as written.
     */
    public static function comparable(string $path): string
    {
        $real = realpath($path);

        $path = self::collapse(str_replace('\\', '/', $real !== false ? $real : $path));
        $path = rtrim($path, '/');

        if ($path === '') {
            return '/';
        }

        return DIRECTORY_SEPARATOR === '\\' ? strtolower($path) : $path;
    }

    /**
     * Whether the path is absolute: "/x", "C:\x", "C:/x" or a UNC path "\\server\share".
     * Relative paths are resolved by the caller — the config file directory (section 2) or
     * the current directory ("--output-dir", section 13).
     */
    public static function isAbsolute(string $path): bool
    {
        return str_starts_with($path, '/')
            || str_starts_with($path, '\\')
            || preg_match('#^[A-Za-z]:[\\\\/]#', $path) === 1;
    }

    /**
     * Collapses "." and ".." of an absolute path textually, keeping the root ("/" or "C:\")
     * and the separator style of the platform. Symlinks are not resolved and a relative path
     * is returned as written: a config path may not exist yet (section 2), and resolving it
     * would hide a typo in the directory structure. A UNC path "\\server\share" is kept as
     * written, because ".." above the share has no meaning to collapse.
     */
    public static function normalize(string $path): string
    {
        if (!self::isAbsolute($path)) {
            return $path;
        }

        $unified = str_replace('\\', '/', $path);

        if (str_starts_with($unified, '//')) {
            return $path;
        }

        $prefix = '';

        if (preg_match('#^[A-Za-z]:#', $unified) === 1) {
            $prefix = substr($unified, 0, 2);
            $unified = substr($unified, 2);
        }

        $segments = [];

        foreach (explode('/', $unified) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            if ($segment === '..') {
                array_pop($segments);

                continue;
            }

            $segments[] = $segment;
        }

        $normalized = $prefix . '/' . implode('/', $segments);

        return DIRECTORY_SEPARATOR === '\\' ? str_replace('/', '\\', $normalized) : $normalized;
    }

    /**
     * Collapses "." and ".." of an absolute path; relative paths are kept as written.
     */
    private static function collapse(string $path): string
    {
        if (!str_starts_with($path, '/') && preg_match('#^[A-Za-z]:/#', $path) !== 1) {
            return $path;
        }

        $prefix = '';

        if (preg_match('#^[A-Za-z]:#', $path) === 1) {
            $prefix = substr($path, 0, 2);
            $path = substr($path, 2);
        }

        $segments = [];

        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            if ($segment === '..') {
                array_pop($segments);
                continue;
            }

            $segments[] = $segment;
        }

        return $prefix . '/' . implode('/', $segments);
    }
}
