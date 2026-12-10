<?php

declare(strict_types=1);

namespace ForkGen\Render;

use ForkGen\Config\SiteConfig;
use ForkGen\Content\ContentDirectory;
use ForkGen\Content\FieldResolver;
use ForkGen\Content\FieldScope;
use ForkGen\Content\Page;
use ForkGen\Content\SiteTree;
use ForkGen\Exceptions\ForkGenException;
use ForkGen\Schema\BlockDefinition;
use ForkGen\Schema\Route;

/**
 * Renders one block of a route (docs/spec.md, sections 5, 7 and 9).
 *
 * A block without "template" is the field named after the block; with it, the block is a
 * text template. A repeater collects the direct subdirectories of its source directory,
 * sorts them, applies "range" and renders every item with its own scope; the fragments
 * are joined by "separator" and wrapped by "wrap", or replaced by "empty" for an empty
 * list.
 *
 * Failures never escape as plain messages: every error becomes a BlockRenderException
 * carrying the block number, the block name, the item path and the source, so the build
 * report points at the broken block (section 12.2).
 */
final class BlockRenderer
{
    public function __construct(
        private readonly SiteConfig $config,
        private readonly SiteTree $tree,
        private readonly FieldResolver $resolver,
        private readonly TemplateRenderer $templates,
    ) {
    }

    /**
     * @param int $number block number in the route, starting with 1
     */
    public function render(Route $route, BlockDefinition $block, Page $page, int $number): string
    {
        try {
            return $block->repeats
                ? $this->renderRepeater($route, $block, $page, $number)
                : $this->renderBlock($route, $block, $page, $number);
        } catch (BlockRenderException $error) {
            throw $error;
        } catch (ForkGenException $error) {
            throw new BlockRenderException($number, $block->name, reason: $error->getMessage());
        }
    }

    private function renderBlock(Route $route, BlockDefinition $block, Page $page, int $number): string
    {
        $directory = $this->directory($route, $block, $page);
        $scope = new FieldScope($directory, $this->pageDirectory($page));

        if ($block->template !== null) {
            return $this->template($block->template, $scope, $number, $block);
        }

        try {
            return $this->resolver->html($block->name, $scope);
        } catch (ForkGenException $error) {
            throw new BlockRenderException(
                blockNumber: $number,
                blockName: $block->name,
                source: $this->fieldSource($directory, $block->name),
                reason: $error->getMessage(),
            );
        }
    }

    /**
     * Source of a field block for the report: the field file, or the file the field would
     * have had (docs/spec.md, section 12.2 shows "content/blog/hello/body.md").
     */
    private function fieldSource(ContentDirectory $directory, string $name): string
    {
        $field = $directory->field($name);

        return $field === null
            ? $this->displayDirectory($directory) . '/' . $name . '.md'
            : $this->resolver->displayFile($field->file);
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
    ): string {
        try {
            return $this->templates->render($template, $scope, $extra);
        } catch (BlockRenderException $error) {
            throw $error;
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

    private function renderRepeater(Route $route, BlockDefinition $block, Page $page, int $number): string
    {
        $pageDirectory = $this->pageDirectory($page);
        $base = $this->directory($route, $block, $page);
        $items = self::slice($this->sort($this->children($base), $block, $pageDirectory, $number), $block->range);
        $count = count($items);

        if ($count === 0) {
            return $block->empty === null
                ? ''
                : $this->template(
                    $block->empty,
                    new FieldScope($pageDirectory, $pageDirectory),
                    $number,
                    $block,
                    role: BlockRenderException::ROLE_EMPTY,
                    extra: ['count' => '0'],
                );
        }

        $fragments = [];

        foreach ($items as $position => $item) {
            $scope = new FieldScope($item, $pageDirectory, $position + 1, $count);

            $fragments[] = $block->template === null
                ? $this->itemField($block, $item, $scope, $number)
                : $this->template($block->template, $scope, $number, $block, $item->path());
        }

        $joined = implode($block->separator, $fragments);

        if ($block->wrap === null) {
            return $joined;
        }

        return $this->template(
            $block->wrap,
            new FieldScope($pageDirectory, $pageDirectory),
            $number,
            $block,
            role: BlockRenderException::ROLE_WRAPPER,
            extra: ['items' => $joined, 'count' => (string) $count],
        );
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
                source: $this->fieldSource($item, $block->name),
                reason: $error->getMessage(),
            );
        }
    }

    /**
     * Items of a repeater: the direct subdirectories of the source directory, without
     * recursion; service ("_") directories are never items (docs/spec.md, section 9.1).
     * A block may still point at a service directory; then its subdirectories are items.
     *
     * @return list<ContentDirectory>
     */
    private function children(ContentDirectory $base): array
    {
        $prefix = $base->relative === '' ? '' : $base->relative . '/';
        $items = [];

        foreach ($this->tree->directories as $relative => $directory) {
            if ($relative === '' || str_starts_with($directory->name(), '_')) {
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

    /**
     * Items sorted by the sort key; ties are resolved by "dir.name" ascending, so the
     * order never depends on the file system (docs/spec.md, section 9.3).
     *
     * @param list<ContentDirectory> $items
     *
     * @return list<ContentDirectory>
     */
    private function sort(array $items, BlockDefinition $block, ContentDirectory $pageDirectory, int $number): array
    {
        $keys = [];

        foreach ($items as $item) {
            $keys[$item->source] = $this->sortValue($block->sort, $item, $pageDirectory, $block, $number);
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

        $scope = new FieldScope($item, $pageDirectory);

        try {
            if (!$this->resolver->has($key, $scope)) {
                throw new ForkGenException(sprintf(
                    'Undefined sort key "%s" for item "%s".',
                    $key,
                    $item->path()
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

    private function directory(Route $route, BlockDefinition $block, Page $page): ContentDirectory
    {
        $relative = self::relativePath($page->relative, $block->path);

        if ($relative === null) {
            throw new ForkGenException(sprintf(
                'Block "%s" in route "%s": path "%s" escapes the content root.',
                $block->name,
                $route->path,
                $block->path
            ));
        }

        $directory = $this->tree->directory($relative);

        if ($directory === null) {
            throw new ForkGenException(sprintf(
                'Directory "%s" does not exist.',
                $this->displayDirectory($relative)
            ));
        }

        return $directory;
    }

    /**
     * The directory a block reads: "" is the page itself, "/x" starts at the content root,
     * "x" and "../x" start at the page directory (docs/spec.md, section 5.3). Returns null
     * when ".." goes above the content root.
     */
    private static function relativePath(string $pageRelative, string $blockPath): ?string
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

    private function pageDirectory(Page $page): ContentDirectory
    {
        $directory = $this->tree->directory($page->relative);

        if ($directory === null) {
            throw new ForkGenException(sprintf(
                'Directory "%s" does not exist.',
                $this->displayDirectory($page->relative)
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

