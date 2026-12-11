<?php

declare(strict_types=1);

namespace ForkGen\Content;

/**
 * The directory a block reads, resolved from the page directory (docs/spec.md, section 5.3).
 *
 * "" is the page itself, "/x" starts at the content root, "x" and "../x" start at the
 * page directory. Shared by the renderer and by the content tree: both must agree on
 * which directory a block points at (for example, the directory a paginated collection
 * is sliced from).
 */
final class SourcePath
{
    /**
     * Directory path relative to the content root; null when ".." goes above the root.
     */
    public static function resolve(string $pageRelative, string $blockPath): ?string
    {
        if ($blockPath === '') {
            return $pageRelative;
        }

        if (str_starts_with($blockPath, '/')) {
            return trim($blockPath, '/');
        }

        $segments = $pageRelative === '' ? [] : explode('/', $pageRelative);

        foreach (explode('/', $blockPath) as $segment) {
            if ($segment !== '..') {
                $segments[] = $segment;

                continue;
            }

            if ($segments === []) {
                return null;
            }

            array_pop($segments);
        }

        return implode('/', $segments);
    }
}
