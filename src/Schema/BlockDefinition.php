<?php

declare(strict_types=1);

namespace ForkGen\Schema;

/**
 * A block of a route: which directory it reads, which template renders it and, when it
 * repeats, how the list is sorted and wrapped (docs/spec.md, section 5).
 *
 * The defaults are the documented ones: the path points to the page directory (""),
 * a repeater is sorted by "dir.name" ascending and separates fragments with "\n".
 * A "paginated" repeater renders the items of the current pagination page only
 * (section 19.1). A repeater with "collection" takes its items from the records of the
 * collection value the page belongs to, so it has no path (section 26.6).
 *
 * "where" is the field name of the filter of section 32: a repeater keeps only the items
 * whose directory has that field with a non-empty value. The same definition type
 * describes a route block and a site block (the top-level "blocks" map of routes.yaml).
 *
 * "children" is the submenu of a repeater (section 35): a block of its own, based at the
 * directory of the item and rendered below every item into the placeholder "children" of
 * the item template. It keeps the name of the block it belongs to, so every diagnostic
 * points at the block the author wrote, and it has no "collection" and no "repeat: page"
 * (a submenu has no route and repeats the subdirectories of an item).
 */
final class BlockDefinition
{
    /**
     * @param string                     $path   normalized source path; "" is the page directory,
     *                                            "/x" is absolute from the content root,
     *                                            "../x" is relative to the page directory
     * @param bool                       $isList the path ends with "[]": items are subdirectories
     * @param bool                       $repeats the block renders every item of the list
     * @param array{0: int, 1: int}|null $range  1-based inclusive range; null means all items
     * @param bool                       $paginated "repeat: page": the items of the current page
     * @param string|null                $collection name of the collection whose records are the
     *                                               items; mutually exclusive with the path
     * @param string|null                $where    field name of the "where" filter (section 32)
     * @param self|null                  $children submenu of a repeater (section 35); its name
     *                                              is the name of this block
     */
    public function __construct(
        public readonly string $name,
        public readonly string $path = '',
        public readonly bool $isList = false,
        public readonly ?string $template = null,
        public readonly bool $repeats = false,
        public readonly ?array $range = null,
        public readonly string $sort = 'dir.name',
        public readonly string $order = 'asc',
        public readonly ?string $wrap = null,
        public readonly ?string $empty = null,
        public readonly string $separator = "\n",
        public readonly bool $paginated = false,
        public readonly ?string $collection = null,
        public readonly ?string $where = null,
        public readonly ?self $children = null,
    ) {}
}
