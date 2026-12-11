<?php

declare(strict_types=1);

namespace ForkGen\Content;

/**
 * Items of a repeater: the direct subdirectories of the source directory, without
 * recursion; service ("_") directories are never items (docs/spec.md, section 9.1).
 *
 * A block may still point at a service directory; then its subdirectories are items.
 * The renderer and the content tree share this lookup, so a paginated collection is
 * sliced from exactly the directories the repeater would have rendered.
 *
 * A directory only lists items of its own language (section 27.4): the root of the
 * default language does not list the mirror "en", and a mirror lists its own version of
 * the subdirectories instead of the base ones.
 */
final class Subdirectories
{
    /**
     * @return list<ContentDirectory>
     */
    public static function of(SiteTree $tree, ContentDirectory $base): array
    {
        $prefix = $base->relative === '' ? '' : $base->relative . '/';
        $items = [];

        foreach ($tree->directories as $relative => $directory) {
            if ($relative === '' || $directory->lang !== $base->lang || str_starts_with($directory->name(), '_')) {
                continue;
            }

            if ($prefix === '') {
                if (!str_contains($relative, '/')) {
                    $items[] = $directory;
                }

                continue;
            }

            if (str_starts_with($relative, $prefix) && !str_contains(substr($relative, strlen($prefix)), '/')) {
                $items[] = $directory;
            }
        }

        return $items;
    }
}
