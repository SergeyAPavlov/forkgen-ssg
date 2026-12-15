<?php

declare(strict_types=1);

namespace ForkGen\Render;

use ForkGen\Config\SiteConfig;
use ForkGen\Content\ContentDirectory;
use ForkGen\Content\FieldResolver;
use ForkGen\Content\FieldScope;
use ForkGen\Content\Page;
use ForkGen\Content\SiteTree;
use ForkGen\Content\SourcePath;
use ForkGen\Content\Subdirectories;
use ForkGen\Exceptions\ForkGenException;
use ForkGen\Schema\BlockDefinition;
use ForkGen\Schema\Route;
use SergeyAPavlov\PhpForkJoin\Result\ForkKey;

/**
 * Renders one block of a route or a site block (docs/spec.md, sections 5, 7, 9 and 32).
 *
 * A block without "template" is the field named after the block; with it, the block is a
 * text template. A repeater collects the direct subdirectories of its source directory,
 * keeps the items that match the "where" filter, sorts them, applies "range" or the slice
 * of the current pagination page, and renders every item with its own scope; the fragments
 * are joined by "separator" and wrapped by "wrap", or replaced by "empty" for an empty list.
 *
 * A repeater with "children" renders a submenu below every item (docs/spec.md, section 35):
 * the submenu is a repeater of its own, based at the item directory, whose HTML is available
 * to the item template as "{{ children }}". Inside the submenu the page directory is the
 * item, so its "wrap" and "empty" templates read the fields of the group ("{{ menu }}",
 * "{{ href }}") while its item template reads the fields of the sub-item. Errors of a
 * submenu are reported under the block that declares it.
 *
 * Failures never escape as plain messages: every error becomes a BlockRenderException
 * carrying the block number, the block name, the item path, the include chain and the
 * source, so the build report points at the broken block (section 12.2).
 */
final class BlockRenderer
{
    public function __construct(
        private readonly SiteConfig $config,
        private readonly SiteTree $tree,
        private readonly FieldResolver $resolver,
        private readonly TemplateRenderer $templates,
    ) {}

    /**
     * @param int          $number block number in the route, starting with 1
     * @param ForkKey|null $fork   fork of the page; includes become its children
     */
    public function render(Route $route, BlockDefinition $block, Page $page, int $number, ?ForkKey $fork = null): string
    {
        return $this->renderFor($route, $block, $page, $number, $fork);
    }

    /**
     * Renders a site block of the top-level "blocks" map (docs/spec.md, section 32) in the
     * context of the page: the path is resolved from the page directory, "where" filters the
     * items the same way as in a route block, and the result becomes "block.<name>". A site
     * block has no route, so the messages say "Site block ..."; the schema rejects the keys
     * that would need one ("collection", "repeat: page").
     *
     * @param int          $number block number in the map, starting with 1
     * @param ForkKey|null $fork   fork of the page; includes become its children
     */
    public function renderSiteBlock(BlockDefinition $block, Page $page, int $number, ?ForkKey $fork = null): string
    {
        return $this->renderFor(null, $block, $page, $number, $fork);
    }

    private function renderFor(?Route $route, BlockDefinition $block, Page $page, int $number, ?ForkKey $fork): string
    {
        try {
            return $block->repeats
                ? $this->renderRepeater($route, $block, $page, $number, $fork)
                : $this->renderBlock($route, $block, $page, $number, $fork);
        } catch (BlockRenderException $error) {
            throw $error;
        } catch (ForkGenException $error) {
            throw new BlockRenderException($number, $block->name, reason: $error->getMessage());
        }
    }

    private function renderBlock(
        ?Route $route,
        BlockDefinition $block,
        Page $page,
        int $number,
        ?ForkKey $fork,
    ): string {
        $directory = $this->directory($route, $block, $page);
        $scope = self::scope($directory, $this->pageDirectory($page), $page);

        if ($block->template !== null) {
            return $this->template($block->template, $scope, $number, $block, fork: $fork);
        }

        try {
            return $this->resolver->html($block->name, $scope);
        } catch (ForkGenException $error) {
            throw new BlockRenderException(
                blockNumber: $number,
                blockName: $block->name,
                source: $this->fieldSource($directory, $block->name, $scope->lang()),
                reason: $error->getMessage(),
            );
        }
    }

    /**
     * Source of a field block for the report: the field file — the translation when the page
     * is rendered in another language — or the file the field would have had
     * (docs/spec.md, section 12.2 shows "content/blog/hello/body.md").
     */
    private function fieldSource(ContentDirectory $directory, string $name, ?string $lang): string
    {
        $field = ($lang === null ? null : $directory->translation($name, $lang)) ?? $directory->field($name);

        if ($field !== null) {
            return $this->resolver->displayFile($field->file);
        }

        // A language version shows the path below the real directory, not the prefix it is
        // served from: the hint names a file the author could create (section 27.6).
        $base = $this->tree->directory(ltrim($directory->routePath(), '/')) ?? $directory;

        return $this->displayDirectory($base) . '/' . $name . ($lang === null ? '' : '.' . $lang) . '.md';
    }

    /**
     * @param array<string, string> $extra
     */
    private function template(
        string $template,
        FieldScope $scope,
        int $number,
        BlockDefinition $block,
        ?string $itemPath = null,
        ?string $role = null,
        array $extra = [],
        ?ForkKey $fork = null,
    ): string {
        try {
            return $this->templates->render($template, $scope, $extra, $fork);
        } catch (BlockRenderException $error) {
            throw $error;
        } catch (IncludeRenderException $error) {
            $chain = $error->chain;

            throw new BlockRenderException(
                blockNumber: $number,
                blockName: $block->name,
                itemPath: $itemPath,
                role: $role,
                source: $this->templates->display($chain[count($chain) - 1]),
                includeChain: $chain,
                reason: $error->getMessage(),
            );
        } catch (ForkGenException $error) {
            throw new BlockRenderException(
                blockNumber: $number,
                blockName: $block->name,
                itemPath: $itemPath,
                role: $role,
                source: $this->templates->display($template),
                reason: $error->getMessage(),
            );
        }
    }

    /**
     * "$base" is the directory the list repeats and "$context" the directory its "wrap" and
     * "empty" templates read: both are null for the block itself (the source directory of the
     * block and the page directory) and are the item directory of a "children" submenu
     * (docs/spec.md, section 35).
     */
    private function renderRepeater(
        ?Route $route,
        BlockDefinition $block,
        Page $page,
        int $number,
        ?ForkKey $fork,
        ?ContentDirectory $base = null,
        ?ContentDirectory $context = null,
    ): string {
        $pageDirectory = $context ?? $this->pageDirectory($page);
        $items = $block->collection === null
            ? Subdirectories::of($this->tree, $base ?? $this->directory($route, $block, $page))
            : $this->collectionRecords($this->requireRoute($route, $block), $block, $page);
        $items = $this->filter($items, $block, $pageDirectory, $page, $number);
        $items = $this->sort($items, $block, $pageDirectory, $number, $page->lang);
        $items = $block->paginated
            ? self::pageSlice($items, $this->requireRoute($route, $block), $page, $block)
            : self::slice($items, $block->range);
        $count = count($items);

        if ($count === 0) {
            return $block->empty === null
                ? ''
                : $this->template(
                    $block->empty,
                    self::scope($pageDirectory, $pageDirectory, $page),
                    $number,
                    $block,
                    role: BlockRenderException::ROLE_EMPTY,
                    extra: ['count' => '0'],
                    fork: $fork,
                );
        }

        $fragments = [];

        foreach ($items as $position => $item) {
            $scope = self::scope($item, $pageDirectory, $page, $position + 1, $count);
            $extra = $block->children === null ? [] : [
                'children' => $this->renderRepeater(
                    $route,
                    $block->children,
                    $page,
                    $number,
                    $fork,
                    $this->directoryBelow($route, $block->children, $item->relative),
                    $item,
                ),
            ];

            $fragments[] = $block->template === null
                ? $this->itemField($block, $item, $scope, $number)
                : $this->template($block->template, $scope, $number, $block, $item->path(), extra: $extra, fork: $fork);
        }

        $joined = implode($block->separator, $fragments);

        if ($block->wrap === null) {
            return $joined;
        }

        return $this->template(
            $block->wrap,
            self::scope($pageDirectory, $pageDirectory, $page),
            $number,
            $block,
            role: BlockRenderException::ROLE_WRAPPER,
            extra: ['items' => $joined, 'count' => (string) $count],
            fork: $fork,
        );
    }

    /**
     * What a template sees: the block directory, the page directory, the item position
     * and the pagination page of the route (docs/spec.md, sections 8 and 19.1). The page
     * itself is passed in for the values that belong to it as a whole (section 26.6).
     */
    private static function scope(
        ContentDirectory $directory,
        ContentDirectory $pageDirectory,
        Page $page,
        ?int $index = null,
        ?int $count = null,
    ): FieldScope {
        return new FieldScope(
            $directory,
            $pageDirectory,
            $index,
            $count,
            $page->pagination,
            $page->url(),
            $page,
            blocks: $page->blocks,
        );
    }

    /**
     * "where" filter of section 32: an item stays in the list only when its directory has
     * the field in the language of the page and its plain text is not empty. A directory
     * without the field is skipped, not an error: that is the normal case of a page that is
     * not in the menu; a virtual directory of a collection value has no fields at all and is
     * skipped the same way. A broken field of a matching directory fails the block, so a
     * typo in the field name stays visible in the report.
     *
     * @param list<ContentDirectory> $items
     *
     * @return list<ContentDirectory>
     */
    private function filter(
        array $items,
        BlockDefinition $block,
        ContentDirectory $pageDirectory,
        Page $page,
        int $number,
    ): array {
        if ($block->where === null) {
            return $items;
        }

        $field = $block->where;
        $kept = [];

        foreach ($items as $item) {
            $scope = new FieldScope($item, $pageDirectory, lang: $page->lang);

            try {
                if (!$this->resolver->has($field, $scope)) {
                    continue;
                }

                if ($this->resolver->plainText($field, $scope) === '') {
                    continue;
                }
            } catch (ForkGenException $error) {
                throw new BlockRenderException(
                    blockNumber: $number,
                    blockName: $block->name,
                    itemPath: $item->path(),
                    source: $this->displayDirectory($item),
                    reason: $error->getMessage(),
                );
            }

            $kept[] = $item;
        }

        return $kept;
    }

    /**
     * Route context of a repeater that needs one; a site block has no route, and the schema
     * rejects the two keys that would use it (section 32).
     */
    private function requireRoute(?Route $route, BlockDefinition $block): Route
    {
        if ($route === null) {
            throw new ForkGenException(sprintf(
                'Site block "%s" cannot use "collection" or "repeat: page".',
                $block->name,
            ));
        }

        return $route;
    }

    /**
     * Records of the value the page belongs to: a repeater with "collection" repeats the
     * records of the current collection page instead of the subdirectories of a path
     * (docs/spec.md, section 26.6). Sort, slice and the item scope are the same as for a
     * repeater over directories.
     *
     * @return list<ContentDirectory>
     */
    private function collectionRecords(Route $route, BlockDefinition $block, Page $page): array
    {
        $name = (string) $block->collection;

        if ($page->collection === null) {
            throw new ForkGenException(sprintf(
                'Block "%s" of route "%s" uses collection "%s" outside a collection page.',
                $block->name,
                $route->path,
                $name,
            ));
        }

        if ($page->collection !== $name) {
            throw new ForkGenException(sprintf(
                'Block "%s" of route "%s" uses collection "%s", but the page belongs to collection "%s".',
                $block->name,
                $route->path,
                $name,
                $page->collection,
            ));
        }

        // A page of a built tree carries both the index and its slug; a page built by hand
        // without them has nothing to repeat rather than a wrong value to render.
        return $this->tree->collections?->records($name, $page->slug ?? '') ?? [];
    }

    /**
     * Items of the current pagination page. The collection is cut after sorting, so the
     * pages show consecutive slices of one order; item.index and item.count stay local
     * to the page, exactly like they are local to a "range" (docs/spec.md, section 19.1).
     *
     * @param list<ContentDirectory> $items
     *
     * @return list<ContentDirectory>
     */
    private static function pageSlice(
        array $items,
        Route $route,
        Page $page,
        BlockDefinition $block,
    ): array {
        $pagination = $page->pagination;

        if ($pagination === null || $route->perPage === null) {
            throw new ForkGenException(sprintf(
                'Block "%s" in route "%s": "repeat: page" requires "paginate" with "per_page".',
                $block->name,
                $route->path,
            ));
        }

        return array_slice($items, ($pagination->number - 1) * $route->perPage, $route->perPage);
    }

    private function itemField(BlockDefinition $block, ContentDirectory $item, FieldScope $scope, int $number): string
    {
        try {
            return $this->resolver->html($block->name, $scope);
        } catch (ForkGenException $error) {
            throw new BlockRenderException(
                blockNumber: $number,
                blockName: $block->name,
                itemPath: $item->path(),
                source: $this->fieldSource($item, $block->name, $scope->lang()),
                reason: $error->getMessage(),
            );
        }
    }

    /**
     * Items sorted by the sort key; ties are resolved by "dir.name" ascending, so the
     * order never depends on the file system (docs/spec.md, section 9.3).
     *
     * "language" is the language of the page (section 27.6): the items are sorted by the
     * field the page shows, so a German listing is ordered by German titles and not by the
     * default-language ones. Items of a mirror bring their language themselves.
     *
     * @param list<ContentDirectory> $items
     *
     * @return list<ContentDirectory>
     */
    private function sort(
        array $items,
        BlockDefinition $block,
        ContentDirectory $pageDirectory,
        int $number,
        ?string $language = null,
    ): array {
        $keys = [];

        foreach ($items as $item) {
            $keys[$item->source] = $this->sortValue($block->sort, $item, $pageDirectory, $block, $number, $language);
        }

        usort($items, static function (ContentDirectory $left, ContentDirectory $right) use ($keys, $block): int {
            $comparison = self::compare($keys[$left->source], $keys[$right->source]);

            if ($comparison !== 0) {
                return $block->order === 'desc' ? -$comparison : $comparison;
            }

            return strnatcasecmp($left->name(), $right->name());
        });

        return $items;
    }

    private function sortValue(
        string $key,
        ContentDirectory $item,
        ContentDirectory $pageDirectory,
        BlockDefinition $block,
        int $number,
        ?string $language = null,
    ): string {
        $builtin = match ($key) {
            'dir.name' => $item->name(),
            'dir.path' => $item->path(),
            'dir.url' => $item->url(),
            'dir.mtime' => $item->mtime(),
            default => null,
        };

        if ($builtin !== null) {
            return $builtin;
        }

        $scope = new FieldScope($item, $pageDirectory, lang: $language);

        try {
            if (!$this->resolver->has($key, $scope)) {
                throw new ForkGenException(sprintf(
                    'Undefined sort key "%s" for item "%s".',
                    $key,
                    $item->path(),
                ));
            }

            return $this->resolver->plainText($key, $scope);
        } catch (ForkGenException $error) {
            throw new BlockRenderException(
                blockNumber: $number,
                blockName: $block->name,
                itemPath: $item->path(),
                source: $this->displayDirectory($item),
                reason: $error->getMessage(),
            );
        }
    }

    /**
     * 1-based inclusive range: out-of-bounds values are clamped and an inverted range is
     * empty (docs/spec.md, section 9.2).
     *
     * @param list<ContentDirectory>     $items
     * @param array{0: int, 1: int}|null $range
     *
     * @return list<ContentDirectory>
     */
    private static function slice(array $items, ?array $range): array
    {
        if ($range === null) {
            return $items;
        }

        [$start, $end] = $range;

        if ($start > $end || $start > count($items)) {
            return [];
        }

        return array_slice($items, $start - 1, $end - $start + 1);
    }

    /**
     * Numbers compare as numbers ("10" > "9"), everything else naturally and without
     * case, so ISO dates keep working as strings (docs/spec.md, section 9.3).
     */
    private static function compare(string $left, string $right): int
    {
        if (is_numeric($left) && is_numeric($right)) {
            return ($left + 0) <=> ($right + 0);
        }

        return strnatcasecmp($left, $right);
    }

    private function directory(?Route $route, BlockDefinition $block, Page $page): ContentDirectory
    {
        return $this->directoryBelow($route, $block, $page->data);
    }

    /**
     * Directory a block reads below the given relative directory: the page directory for a
     * block, the item directory for a "children" submenu (docs/spec.md, sections 5.3 and 35).
     */
    private function directoryBelow(?Route $route, BlockDefinition $block, string $base): ContentDirectory
    {
        $relative = SourcePath::resolve($base, $block->path);

        if ($relative === null) {
            throw new ForkGenException($route === null
                ? sprintf('Site block "%s": path "%s" escapes the content root.', $block->name, $block->path)
                : sprintf(
                    'Block "%s" in route "%s": path "%s" escapes the content root.',
                    $block->name,
                    $route->path,
                    $block->path,
                ));
        }

        $directory = $this->tree->directory($relative);

        if ($directory === null) {
            throw new ForkGenException(sprintf(
                'Directory "%s" does not exist.',
                $this->displayDirectory($relative),
            ));
        }

        return $directory;
    }

    /**
     * Directory of the page itself: its data directory (section 26.1), which is the page
     * directory unless the page renders another one.
     */
    private function pageDirectory(Page $page): ContentDirectory
    {
        $directory = $this->tree->directory($page->data);

        if ($directory === null) {
            throw new ForkGenException(sprintf(
                'Directory "%s" does not exist.',
                $this->displayDirectory($page->data),
            ));
        }

        return $directory;
    }

    private function displayDirectory(ContentDirectory|string $directory): string
    {
        if ($directory instanceof ContentDirectory) {
            return $this->resolver->displayDirectory($directory);
        }

        $base = basename($this->config->contentDir);

        return $directory === '' ? $base : $base . '/' . $directory;
    }
}
