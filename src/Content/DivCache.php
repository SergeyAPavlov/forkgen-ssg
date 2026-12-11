<?php

declare(strict_types=1);

namespace ForkGen\Content;

/**
 * Cache of the fenced div names of the content tree (docs/spec.md, section 25.2).
 *
 * Validation parses every markdown field on every build; in "serve" that is the only work
 * the incremental build does not reduce, because a page-level cache can only skip pages,
 * not the tree check that runs before the first fork. The loader asks the cache by the path
 * of the file inside the content directory plus its size and modification time, and reads
 * the file itself only on a miss; "Markdown::divNames()" then reports the div errors of the
 * unchanged file from the cached names (section 6.4).
 *
 * An entry is written only after a successful parse: a broken div, ":::" without a name or
 * nesting is reported again on the next build, and the message is reproducible.
 */
interface DivCache
{
    /**
     * Div names of the file in order of appearance, or null when it must be parsed: no
     * entry, another size or another modification time.
     *
     * @return list<string>|null
     */
    public function names(string $key, int $size, int $mtime): ?array;

    /**
     * Remembers a successful parse of the file, replacing an older entry.
     *
     * @param list<string> $names names in order of appearance
     */
    public function remember(string $key, int $size, int $mtime, array $names): void;
}
