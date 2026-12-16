<?php

declare(strict_types=1);

namespace ForkGen\Generate;

use ForkGen\Config\SiteConfig;
use ForkGen\Content\CollectionIndex;
use ForkGen\Content\ContentDirectory;
use ForkGen\Content\Data;
use ForkGen\Content\FieldFile;
use ForkGen\Content\Page;
use ForkGen\Content\SiteTree;
use ForkGen\Content\SourcePath;
use ForkGen\Content\Subdirectories;
use ForkGen\Hook\Hooks;
use ForkGen\Render\TemplateScanner;
use ForkGen\Schema\BlockDefinition;
use ForkGen\Schema\Route;
use ForkGen\Schema\Schema;

/**
 * Content key of a page for the incremental build (docs/spec.md, section 19.3).
 *
 * The key is a SHA-256 over sorted dependency lines: the fields of the page directory, of
 * every block source directory and of every repeater item, the block templates with their
 * include closure, and routes.yaml (routes, vars, sort keys, pagination). Paths make the
 * lines unique, contents make the key change as soon as anything the page can read changes.
 * The link addressing of section 22 is part of the material too: switching "url_style" or
 * "base_path", or renaming the assets directory behind "site.assets_url", changes the HTML
 * of every page, so it must change the key as well. The values of the "env" allowlist are
 * part of it for the same reason (section 23.3): "env.NAME" is read by the render, and only
 * the allowlist of the config decides which variables can reach the HTML. Values enter the
 * material as hashes, so a token cannot leak through a dumped key; a variable that is not
 * set is marked "unset", so setting it later changes the key.
 *
 * The dependency set is a superset of what the render actually reads: a repeater
 * contributes every field of every item, so a page may be rebuilt although its HTML would
 * have been identical, but a stale page is never reused.
 *
 * A page whose render depends on the build moment — `now` or a directory mtime in a used
 * template, `sort: dir.mtime` in a repeater — gets no key: such HTML cannot be predicted
 * from content, so the page is rebuilt every time (reason "uses now" in the report).
 *
 * The site blocks of section 32 are material of every page: "block.<name>" can appear in
 * any template, so their templates and the fields they can read belong to the key of every
 * page. Only the named fields are hashed ("where", the sort key, the fields named by the
 * item template), so editing the title of a menu directory rebuilds its own page, while
 * editing the field the menu reads rebuilds the whole site — a site block is rendered on
 * every page and the fingerprint does not analyse per-page usage.
 *
 * A "children" submenu of section 35 repeats the subdirectories of every item, so the
 * candidates of the submenu enter the material like the candidates of the block itself: the
 * named fields of a site block, every field of a route block, the value lines of a virtual
 * directory. Nested submenus recurse; the templates of all levels are the templates of the
 * block (blockTemplates() walks them).
 *
 * The "|links" filter of section 30 prints a link only for a value the collection index
 * knows, so the composition of a collection — not only the field file of the page — decides
 * the HTML. Every value printed with the filter adds a "links" line (section 30.6): "in"
 * with the slug when the index has the value, "out" with the value itself when it does not.
 * A record that joins the collection turns "out" into "in" and rebuilds the pages that
 * printed the value as text.
 *
 * An image field of section 33 is a field of its directory like any other: the tag of the
 * template depends on the size of the file, and the directory fields enter the material with
 * the hash of the file, so replacing the picture or its size changes the key without a line
 * of its own. The description of the "alt" attribute (section 33.3) is the text field
 * "<name>-alt" or "alt" of the same directory: a route block hashes every field of its
 * directories already, and a site block — which hashes only the fields it names — adds those
 * two names for every image field its item template prints.
 *
 * The number of subdirectories ("dir.count" of section 8) changes with an empty directory
 * that has no field to hash, so a page whose templates print "dir.count" or "page.dir.count"
 * adds a "children <path> <names>" line per directory it counts. The line is added only when
 * the template closure of the page prints the value: a page that never counts its
 * subdirectories keeps its key when a subdirectory appears.
 *
 * The hooks of section 36 are material of every page: "hook field_text <sha|->" and "hook
 * page_rendered <sha|->" carry the hashes of the hook files, "-" without a hook, so editing a
 * hook file rebuilds the site. "after_build" has no line: it changes nothing a page contains.
 * The data files of section 37 add "data <name> <sha>" for every file of data_dir: any page
 * may print "data.<path>", so every page depends on all of them.
 */
final class PageFingerprint
{
    /**
     * Version of the material; raising it invalidates every cached key. 12 — the hooks of
     * section 36 (their files are material of every page) and the data files of section 37;
     * 11 — the "children" submenus of section 35 (their candidates and templates are material
     * of every page); 10 — the attributes and the "alt" chain of image fields (section 33.3)
     * and the "children" lines of "dir.count" (section 8); 9 — the image fields of section 33
     * (a graphic file is a field of its directory and enters the material as a field); 8 — the
     * "links" lines of section 30.6; 7 — the site blocks of section 32; 6 — the spelling of a
     * collection value (section 26.4: a declared value has no records, so "page.value" needs
     * its own material line); 5 — the language versions of section 27 (languages,
     * translations, alternates); 4 — the records of a collection value (section 26.8); 3 —
     * the "env" allowlist values of section 23.3; 2 — the link addressing of section 22.
     */
    public const VERSION = 12;

    /**
     * Include nesting limit of section 19.2; a cycle stops at the same depth.
     */
    private const MAX_DEPTH = 16;

    /** @var array<string, string|null> absolute path => contents, null when unreadable */
    private array $contents = [];

    /** @var array<string, bool> absolute path of a template => renders the build moment */
    private array $buildTime = [];

    /** @var array<string, array{key: string, cacheable: bool}> */
    private array $memo = [];

    /** @var array<string, array<string, true>> template name => field names it prints with "|links" */
    private array $links = [];

    /** @var array<string, bool> template name => prints "dir.count" or "page.dir.count" in its closure */
    private array $directoryCounts = [];

    /**
     * @param array<string, BlockDefinition> $siteBlocks site blocks of routes.yaml (section 32)
     * @param Schema|null                    $schema     the collections of the site, needed by
     *                                                    the "|links" material of section 30.6;
     *                                                    null means the filter has no collection
     * @param Hooks|null                     $hooks      the hooks of section 36: their hashes are
     *                                                    material of every page (36.7)
     * @param Data|null                      $data       the data files of section 37: all of them
     *                                                    are material of every page (37.6)
     */
    public function __construct(
        private readonly SiteConfig $config,
        private readonly SiteTree $tree,
        private readonly array $siteBlocks = [],
        private readonly ?Schema $schema = null,
        private readonly ?Hooks $hooks = null,
        private readonly ?Data $data = null,
    ) {}

    /**
     * @return array{key: string, cacheable: bool} cacheable is false for a page that
     *                                            depends on the build moment
     */
    public function of(Page $page, Route $route): array
    {
        $url = $page->url();

        if (isset($this->memo[$url])) {
            return $this->memo[$url];
        }

        $lines = ['fingerprint ' . self::VERSION];
        $cacheable = true;

        $routes = $this->hash($this->config->routesFile);

        if ($routes === null) {
            $cacheable = false;
        }

        $lines[] = 'routes ' . ($routes ?? 'missing');
        $lines[] = sprintf(
            'urls %s %s %s',
            $this->config->urlStyle->value,
            $this->config->basePath,
            $this->config->assetsUrlName() ?? '-',
        );
        $lines[] = $this->environment();

        // The hooks of section 36.7 are material of every page: "field_text" changes the text
        // of every field file and "page_rendered" changes the HTML of every page, so editing
        // either hook file rebuilds the site. "after_build" writes nothing into a page and has
        // no line: editing it leaves every page reused and runs the hook again on the rebuild.
        $lines[] = 'hook field_text ' . ($this->hooks?->fieldTextHash() ?? '-');
        $lines[] = 'hook page_rendered ' . ($this->hooks?->pageRenderedHash() ?? '-');

        // The data files of section 37 are material of every page: "data.<path>" can appear in
        // any template, and a data file passes the "field_text" hook as well. Every file enters
        // by name and hash, so adding, removing or editing one rebuilds the site.
        foreach ($this->data?->entries() ?? [] as $name => $entry) {
            $lines[] = sprintf('data %s %s', $name, $this->hash($entry['file']) ?? 'missing');
        }

        // The languages of the site and the versions of this page are read by the render
        // ("site.lang", "page.lang", "page.alternate.*", section 27.10). Adding a language,
        // or a version of this page, changes its HTML without touching a content file.
        $lines[] = 'languages ' . implode(' ', $this->config->languages);

        foreach ($page->alternates as $code => $alternate) {
            $lines[] = sprintf('alternate %s %s', $code, $alternate === '' ? '-' : $alternate);
        }

        // Fields the templates of this page print with "|links": their values are the material
        // of section 30.6, in every directory the page can read (page, block, repeater item).
        $links = $this->linkFields($route);

        // A page whose templates count subdirectories adds the names of the children of the
        // directories it reads (section 8): an empty subdirectory changes "dir.count" without
        // a content file to hash.
        $counts = $this->pageUsesDirectoryCount($route);
        /** @var array<string, string> $children relative path => material line */
        $children = [];

        $pageDirectory = $this->tree->directory($page->data);

        if ($pageDirectory !== null) {
            $this->addFields($lines, $pageDirectory, $page->lang);
            $this->addLinks($lines, $pageDirectory, $links, $page->lang);

            if ($counts) {
                $this->addChildren($children, $pageDirectory);
            }
        }

        if ($page->collection !== null) {
            // A collection page reads every record of its value (section 26.8): the virtual
            // directory has no fields of its own, so an edit of a record would go unnoticed
            // and the page would be reused with stale HTML.
            $lines[] = sprintf('collection %s %s', $page->collection, $page->slug ?? '-');

            // "page.value" is the spelling of the value, not its slug: a declared value
            // (section 26.4) has no records, so renaming it with the same slug would leave
            // the page cached with stale HTML.
            if ($pageDirectory?->value !== null) {
                $lines[] = sprintf('value %s', $pageDirectory->value);
            }

            foreach ($this->records($page) as $record) {
                $this->addFields($lines, $record, $page->lang);
                // A block with "collection" has no directory of its own (see directories()),
                // so the records of the value are where its templates can print "|links".
                $this->addLinks($lines, $record, $links, $page->lang);

                if ($counts) {
                    $this->addChildren($children, $record);
                }
            }
        }

        foreach ($route->blocks as $block) {
            $directories = $this->directories($page, $block);

            if ($directories === null) {
                // The block fails at render; nothing to depend on.
                continue;
            }

            $blockCounts = $this->blockUsesDirectoryCount($block);

            foreach ($directories as $directory) {
                $this->addFields($lines, $directory, $page->lang);
                $this->addLinks($lines, $directory, $links, $page->lang);
                $this->addValue($lines, $directory);

                if ($blockCounts) {
                    $this->addChildren($children, $directory);
                }

                if ($block->children !== null) {
                    $this->addRouteChildren($lines, $block->children, $directory, $links, $blockCounts, $page->lang, $children);
                }
            }

            if (self::blockUsesMtimeSort($block)) {
                $cacheable = false;
            }

            foreach (self::blockTemplates($block) as $template) {
                $cacheable = $this->addTemplate($lines, $template) && $cacheable;
            }
        }

        foreach ($this->siteBlocks as $siteBlock) {
            $cacheable = $this->addSiteBlock($lines, $page, $siteBlock, $links, $children) && $cacheable;
        }

        foreach ($children as $line) {
            $lines[] = $line;
        }

        sort($lines, SORT_STRING);

        $this->memo[$url] = [
            'key' => hash('sha256', implode("\n", $lines)),
            'cacheable' => $cacheable,
        ];

        return $this->memo[$url];
    }

    /**
     * Values of the "env" allowlist as one material line: "env -" without the allowlist,
     * otherwise "NAME=sha256" pairs sorted by name. Only approved variables are read, so an
     * unrelated variable of the environment never invalidates the cache; hashes keep the
     * values out of the material, "unset" marks a variable the render would reject.
     */
    private function environment(): string
    {
        $lines = [];

        foreach ($this->config->env as $name) {
            $value = getenv($name);

            $lines[] = $name . '=' . ($value === false || $value === '' ? 'unset' : hash('sha256', $value));
        }

        if ($lines === []) {
            return 'env -';
        }

        sort($lines, SORT_STRING);

        return 'env ' . implode(' ', $lines);
    }

    /**
     * Directories a block reads: its own source directory, or the items of a repeater.
     * Null when the path escapes the root or points at a missing directory. A block with
     * "collection" reads the records of the page value, which the page material already
     * covers, so it contributes nothing of its own.
     *
     * The list is the superset of what the render reads: the "where" filter and the sort
     * both look at fields of every item, including the items the filter then drops, so all
     * items contribute their fields (section 32).
     *
     * @return list<ContentDirectory>|null
     */
    private function directories(Page $page, BlockDefinition $block): ?array
    {
        if ($block->collection !== null) {
            return [];
        }

        $relative = SourcePath::resolve($page->data, $block->path);
        $base = $relative === null ? null : $this->tree->directory($relative);

        if ($base === null) {
            return null;
        }

        return $block->repeats ? Subdirectories::of($this->tree, $base) : [$base];
    }

    /**
     * Material of one site block (docs/spec.md, section 32). Unlike a route block, which
     * hashes every field of its directory, a site block names the fields it can read: the
     * "where" field and the sort key of every candidate item, plus the fields its item
     * template names (a field block names its own field). So editing a title of a menu
     * directory rebuilds only the page of that title, while editing its "menu" field
     * rebuilds every page, because "block.<name>" can appear anywhere.
     *
     * An image field among those names prints the description of "<name>-alt" or "alt"
     * (section 33.3): the template never names those files, so they are material of the item
     * as well. A template that prints "dir.count" or "page.dir.count" (section 8) adds the
     * subdirectories of its items to the material.
     *
     * @param list<string>          $lines
     * @param array<string, true>   $links    field names the page prints with "|links" (section 30.6)
     * @param array<string, string> $children relative path => "children" line (section 8)
     *
     * @return bool false when a used template reads the build moment
     */
    private function addSiteBlock(array &$lines, Page $page, BlockDefinition $block, array $links, array &$children): bool
    {
        $relative = SourcePath::resolve($page->data, $block->path);
        $base = $relative === null ? null : $this->tree->directory($relative);

        if ($base === null) {
            // The block fails at render; nothing to depend on.
            return true;
        }

        $fields = $this->siteBlockFields($block);

        if ($block->where !== null) {
            $fields[] = $block->where;
        }

        if ($block->repeats && !str_starts_with($block->sort, 'dir.')) {
            $fields[] = $block->sort;
        }

        $counts = $this->blockUsesDirectoryCount($block);
        $items = $block->repeats ? Subdirectories::of($this->tree, $base) : [$base];

        foreach ($items as $item) {
            $this->addValue($lines, $item);
            $this->addNamedFields($lines, $item, $this->withImageAlt($item, $fields), $page->lang);
            $this->addLinks($lines, $item, $links, $page->lang);

            if ($counts) {
                $this->addChildren($children, $item);
            }

            if ($block->children !== null) {
                $this->addSiteChildren($lines, $page, $block->children, $item, $links, $children);
            }
        }

        $cacheable = !self::blockUsesMtimeSort($block);

        foreach (self::blockTemplates($block) as $template) {
            $cacheable = $this->addTemplate($lines, $template) && $cacheable;
        }

        return $cacheable;
    }

    /**
     * Material of the "children" submenu of a site block (docs/spec.md, section 35): the
     * submenu repeats the subdirectories of its item, so every candidate of the submenu
     * contributes the fields the submenu names, its value line and its links — the same
     * material as the candidates of the block itself. Nested submenus recurse.
     *
     * @param list<string>          $lines
     * @param array<string, true>   $links         field names the page prints with "|links" (section 30.6)
     * @param array<string, string> $childrenLines relative path => "children" line (section 8)
     */
    private function addSiteChildren(
        array &$lines,
        Page $page,
        BlockDefinition $submenu,
        ContentDirectory $group,
        array $links,
        array &$childrenLines,
    ): void {
        $relative = SourcePath::resolve($group->relative, $submenu->path);
        $base = $relative === null ? null : $this->tree->directory($relative);

        if ($base === null) {
            // The submenu fails at render; nothing to depend on.
            return;
        }

        $fields = $this->siteBlockFields($submenu);

        if ($submenu->where !== null) {
            $fields[] = $submenu->where;
        }

        if ($submenu->repeats && !str_starts_with($submenu->sort, 'dir.')) {
            $fields[] = $submenu->sort;
        }

        $counts = $this->blockUsesDirectoryCount($submenu);

        foreach (Subdirectories::of($this->tree, $base) as $item) {
            $this->addValue($lines, $item);
            $this->addNamedFields($lines, $item, $this->withImageAlt($item, $fields), $page->lang);
            $this->addLinks($lines, $item, $links, $page->lang);

            if ($counts) {
                $this->addChildren($childrenLines, $item);
            }

            if ($submenu->children !== null) {
                $this->addSiteChildren($lines, $page, $submenu->children, $item, $links, $childrenLines);
            }
        }
    }

    /**
     * Material of the "children" submenu of a route block (docs/spec.md, section 35): a route
     * block hashes every field of its directories, so every candidate of the submenu
     * contributes all its fields, its value line and its links. Nested submenus recurse.
     *
     * @param list<string>          $lines
     * @param array<string, true>   $links         field names the page prints with "|links" (section 30.6)
     * @param array<string, string> $childrenLines relative path => "children" line (section 8)
     */
    private function addRouteChildren(
        array &$lines,
        BlockDefinition $submenu,
        ContentDirectory $group,
        array $links,
        bool $counts,
        ?string $language,
        array &$childrenLines,
    ): void {
        $relative = SourcePath::resolve($group->relative, $submenu->path);
        $base = $relative === null ? null : $this->tree->directory($relative);

        if ($base === null) {
            // The submenu fails at render; nothing to depend on.
            return;
        }

        foreach (Subdirectories::of($this->tree, $base) as $item) {
            $this->addFields($lines, $item, $language);
            $this->addLinks($lines, $item, $links, $language);
            $this->addValue($lines, $item);

            if ($counts) {
                $this->addChildren($childrenLines, $item);
            }

            if ($submenu->children !== null) {
                $this->addRouteChildren($lines, $submenu->children, $item, $links, $counts, $language, $childrenLines);
            }
        }
    }

    /**
     * Whether the block or one of its "children" submenus (section 35) sorts by "dir.mtime":
     * such a page renders the build moment and cannot be cached by content (section 19.3).
     */
    private static function blockUsesMtimeSort(BlockDefinition $block): bool
    {
        if ($block->repeats && $block->sort === 'dir.mtime') {
            return true;
        }

        return $block->children !== null && self::blockUsesMtimeSort($block->children);
    }

    /**
     * Field names of a site block plus the description fields of every image field among
     * them (docs/spec.md, section 33.3): "{{ cover }}" prints the text of "cover-alt" or
     * "alt", and those files are fields of the item directory that the template never names.
     * Only an item that has the image field gets the two extra names, so a menu directory
     * without pictures keeps its material as it was.
     *
     * @param list<string> $names
     *
     * @return list<string>
     */
    private function withImageAlt(ContentDirectory $directory, array $names): array
    {
        $fields = array_values(array_unique($names));

        foreach ($fields as $name) {
            $field = $directory->field($name);

            if ($field === null || !$field->isImage()) {
                continue;
            }

            $fields[] = $name . '-alt';
            $fields[] = 'alt';
        }

        return array_values(array_unique($fields));
    }

    /**
     * Whether the template closure of a block prints "dir.count" or "page.dir.count": only
     * then the subdirectories of its items are material of section 8.
     */
    private function blockUsesDirectoryCount(BlockDefinition $block): bool
    {
        foreach (self::blockTemplates($block) as $template) {
            if ($this->usesDirectoryCount($template)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether any template of the route blocks or the site blocks of the page prints
     * "dir.count" or "page.dir.count" (docs/spec.md, sections 8 and 19.3).
     */
    private function pageUsesDirectoryCount(Route $route): bool
    {
        foreach ($route->blocks as $block) {
            if ($this->blockUsesDirectoryCount($block)) {
                return true;
            }
        }

        foreach ($this->siteBlocks as $siteBlock) {
            if ($this->blockUsesDirectoryCount($siteBlock)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a template and its include closure print "dir.count" or "page.dir.count".
     */
    private function usesDirectoryCount(string $template): bool
    {
        if (isset($this->directoryCounts[$template])) {
            return $this->directoryCounts[$template];
        }

        $seen = [];

        /** @var list<array{0: string, 1: int}> $queue template name and its depth */
        $queue = [[$template, 0]];

        while ($queue !== []) {
            [$current, $depth] = array_shift($queue);

            if (isset($seen[$current])) {
                continue;
            }

            $seen[$current] = true;

            $source = $this->contents($this->config->templateFile($current));

            if ($source === null) {
                continue;
            }

            if (TemplateScanner::usesDirectoryCount($source)) {
                return $this->directoryCounts[$template] = true;
            }

            if ($depth >= self::MAX_DEPTH) {
                continue;
            }

            foreach (TemplateScanner::includes($source) as $include) {
                $queue[] = [$include, $depth + 1];
            }
        }

        return $this->directoryCounts[$template] = false;
    }

    /**
     * Material line of the subdirectories of a directory for "dir.count" (docs/spec.md,
     * section 8): "children <path> <names>" with the names sorted, or "-" when the directory
     * has none. A virtual value directory is skipped: its "dir.count" is the number of records
     * of its value, which the "value record" lines of addValue() already cover.
     *
     * @param array<string, string> $children relative path => line
     */
    private function addChildren(array &$children, ContentDirectory $directory): void
    {
        if ($directory->virtual) {
            return;
        }

        $names = $directory->children;
        sort($names, SORT_STRING);

        $children[$directory->relative] = sprintf(
            'children %s %s',
            $directory->relative === '' ? '/' : $directory->relative,
            $names === [] ? '-' : implode(' ', $names),
        );
    }

    /**
     * Fields of the item directory a site block can read: the field of a field block, or the
     * bare names of its item template. An include inside that template renders in the scope
     * of the page directory (section 19.2), so its names belong to the page material, not
     * to the item; names with a dot are built-ins ("dir.url", "item.index", "page.index",
     * "block.menu"), "now" is the build moment, and "children" of a block that declares a
     * submenu (section 35) is the HTML of that submenu, never a field of the item.
     *
     * @return list<string>
     */
    private function siteBlockFields(BlockDefinition $block): array
    {
        if ($block->template === null) {
            return [$block->name];
        }

        $source = $this->contents($this->config->templateFile($block->template));

        if ($source === null) {
            return [];
        }

        $names = [];

        foreach (TemplateScanner::placeholders($source) as $body) {
            $placeholder = TemplateScanner::parsePlaceholder($body);

            if ($placeholder === null || $placeholder[0] === null) {
                continue;
            }

            $name = $placeholder[0];

            if ($name === 'now' || str_contains($name, '.')) {
                continue;
            }

            if ($name === 'children' && $block->children !== null) {
                continue;
            }

            $names[$name] = true;
        }

        return array_keys($names);
    }

    /**
     * Fields the templates of a page print with "|links" (docs/spec.md, section 30.6): the
     * names of the placeholders of every block template, include, wrapper and empty state of
     * the route and of the site blocks. Built-ins have no collection ("|links" refuses them,
     * section 30.5) and "now" is the build moment, so only field names are collected. The set
     * is a superset again: a name used by a template the page renders is material in every
     * directory the page reads, so a value that stays plain text cannot go unnoticed.
     *
     * @return array<string, true>
     */
    private function linkFields(Route $route): array
    {
        if ($this->schema === null || $this->schema->collections === []) {
            return [];
        }

        $names = [];

        foreach ($route->blocks as $block) {
            foreach (self::blockTemplates($block) as $template) {
                $names += $this->templateLinks($template);
            }
        }

        foreach ($this->siteBlocks as $siteBlock) {
            foreach (self::blockTemplates($siteBlock) as $template) {
                $names += $this->templateLinks($template);
            }
        }

        return $names;
    }

    /**
     * Field names a template and its include closure print with "|links" (section 30.6).
     *
     * @return array<string, true>
     */
    private function templateLinks(string $template): array
    {
        if (isset($this->links[$template])) {
            return $this->links[$template];
        }

        $names = [];
        $seen = [];

        /** @var list<array{0: string, 1: int}> $queue template name and its depth */
        $queue = [[$template, 0]];

        while ($queue !== []) {
            [$current, $depth] = array_shift($queue);

            if (isset($seen[$current])) {
                continue;
            }

            $seen[$current] = true;

            $source = $this->contents($this->config->templateFile($current));

            if ($source === null) {
                continue;
            }

            foreach (TemplateScanner::placeholders($source) as $body) {
                $placeholder = TemplateScanner::parsePlaceholder($body);

                if ($placeholder === null || $placeholder[0] === null) {
                    continue;
                }

                if ($placeholder[2] !== TemplateScanner::FILTER_LINKS) {
                    continue;
                }

                if ($placeholder[0] === 'now' || str_contains($placeholder[0], '.')) {
                    continue;
                }

                $names[$placeholder[0]] = true;
            }

            if ($depth >= self::MAX_DEPTH) {
                continue;
            }

            foreach (TemplateScanner::includes($source) as $include) {
                $queue[] = [$include, $depth + 1];
            }
        }

        return $this->links[$template] = $names;
    }

    /**
     * Material of the "|links" filter for one directory (docs/spec.md, section 30.6): every
     * value of a field the page prints with the filter becomes one line,
     * "links <collection> <slug> in" when the index knows the value and
     * "links <collection> <value> out" when it does not. The field file is already part of the
     * material, so the lines are what makes a change of the collection composition — a record
     * that joins a value — rebuild the page, and what keeps a page whose values are all "in"
     * cached. Field, collection and route are resolved like the filter does (section 30.3);
     * a name the render would refuse contributes nothing, because such a page fails anyway.
     *
     * @param list<string>        $lines
     * @param array<string, true> $names field names the templates print with "|links"
     */
    private function addLinks(array &$lines, ContentDirectory $directory, array $names, ?string $language): void
    {
        if ($names === []) {
            return;
        }

        $lang = $directory->lang ?? $language;
        $index = $this->tree->collections;

        if ($index === null) {
            return;
        }

        foreach (array_keys($names) as $name) {
            $collection = $this->linkCollection($name);

            if ($collection === null) {
                continue;
            }

            $field = $lang === null ? null : $directory->translation($name, $lang);
            $field ??= $directory->field($name);

            // An image has no values: "|links" refuses it (section 33.5), so the page has
            // no links to depend on.
            if ($field === null || $field->isImage()) {
                continue;
            }

            $contents = $this->contents($field->file);

            if ($contents === null) {
                continue;
            }

            foreach (CollectionIndex::names($contents) as $value) {
                $slug = CollectionIndex::slug($value);

                $lines[] = $slug !== '' && $index->has($collection, $slug)
                    ? sprintf('links %s %s in', $collection, $slug)
                    : sprintf('links %s %s out', $collection, $value);
            }
        }
    }

    /**
     * Collection the "|links" filter links the field to: the one whose "field" is the name.
     * Null when no collection or more than one claims the field, when the collection groups
     * dates and when it has no route — the filter refuses all four (section 30.5), so the page
     * has no links to depend on.
     */
    private function linkCollection(string $name): ?string
    {
        if ($this->schema === null) {
            return null;
        }

        $matches = [];

        foreach ($this->schema->collections as $collection) {
            if ($collection->field === $name) {
                $matches[] = $collection;
            }
        }

        if (count($matches) !== 1) {
            return null;
        }

        $collection = $matches[0];

        return $collection->group === null && $this->schema->collectionRoute($collection->name) !== null
            ? $collection->name
            : null;
    }

    /**
     * Material of the named fields of a directory in the language of the page: the field
     * file and its translation, because the resolver falls back to the base field (section
     * 27.6). A name without a field file can still be a fenced div of one of the markdown
     * fields of the directory (section 6.4); the fingerprint does not parse markdown, so all
     * markdown fields of the directory enter the material then.
     *
     * @param list<string> $lines
     * @param list<string> $names
     */
    private function addNamedFields(array &$lines, ContentDirectory $directory, array $names, ?string $language): void
    {
        $lang = $directory->lang ?? $language;

        foreach ($names as $name) {
            $field = $directory->field($name);
            $translation = $lang === null ? null : $directory->translation($name, $lang);

            if ($field === null && $translation === null) {
                $this->addMarkdownFields($lines, $directory->fields);

                if ($lang !== null) {
                    $this->addMarkdownFields($lines, $directory->translations[$lang] ?? [], true);
                }

                continue;
            }

            if ($field !== null) {
                $lines[] = sprintf(
                    'content %s %s',
                    $this->display($field->file),
                    $this->hash($field->file) ?? 'missing',
                );
            }

            if ($translation !== null) {
                $lines[] = sprintf(
                    'translation %s %s',
                    $this->display($translation->file),
                    $this->hash($translation->file) ?? 'missing',
                );
            }
        }
    }

    /**
     * @param array<string, FieldFile> $fields
     * @param list<string>             $lines
     */
    private function addMarkdownFields(array &$lines, array $fields, bool $translation = false): void
    {
        foreach ($fields as $field) {
            if (!$field->isMarkdown()) {
                continue;
            }

            $lines[] = sprintf(
                '%s %s %s',
                $translation ? 'translation' : 'content',
                $this->display($field->file),
                $this->hash($field->file) ?? 'missing',
            );
        }
    }

    /**
     * Records of the value a collection page belongs to, in the order of the index.
     *
     * @return list<ContentDirectory>
     */
    private function records(Page $page): array
    {
        if ($page->collection === null || $page->slug === null) {
            return [];
        }

        return $this->tree->collections?->records($page->collection, $page->slug) ?? [];
    }

    /**
     * Template names of a block: the item template, the wrapper and the empty state, and the
     * same three of every "children" submenu (section 35). A field block has no template.
     *
     * @return list<string>
     */
    private static function blockTemplates(BlockDefinition $block): array
    {
        $names = [];

        foreach ([$block->template, $block->wrap, $block->empty] as $name) {
            if ($name !== null) {
                $names[] = $name;
            }
        }

        if ($block->children !== null) {
            $names = [...$names, ...self::blockTemplates($block->children)];
        }

        return $names;
    }

    /**
     * Material of a directory: its base fields and the translations of the language the page
     * is rendered in (section 27.10). The base page cannot read a translation, so it keeps its
     * key when a translation changes; a language version falls back to the base fields, so
     * both sets are part of its material. A field of an image format is a field of the
     * directory too (section 33): its file enters the material by its hash, like any other.
     *
     * @param list<string> $lines
     */
    private function addFields(array &$lines, ContentDirectory $directory, ?string $language): void
    {
        foreach ($directory->fields as $field) {
            $lines[] = sprintf(
                'content %s %s',
                $this->display($field->file),
                $this->hash($field->file) ?? 'missing',
            );
        }

        $translations = $directory->translations[$directory->lang ?? $language] ?? [];

        foreach ($translations as $field) {
            $lines[] = sprintf(
                'translation %s %s',
                $this->display($field->file),
                $this->hash($field->file) ?? 'missing',
            );
        }
    }

    /**
     * Material of a virtual directory: the value it stands for and the records that belong to
     * it, so a page listing values reads "dir.value" and "dir.count" from its key (section
     * 26.8). The fields of the records stay out: the value page covers them, a listing only
     * counts and names the records. A language version of a value stands for the same records
     * under its prefix, so the lookup strips the language (section 27.5).
     *
     * @param list<string> $lines
     */
    private function addValue(array &$lines, ContentDirectory $directory): void
    {
        if (!$directory->virtual) {
            return;
        }

        $records = $this->tree->collections?->recordsAt(ltrim($directory->routePath(), '/'));

        if ($records === null) {
            return;
        }

        $lines[] = sprintf('value %s %s', $directory->relative, $directory->value ?? '-');

        foreach ($records as $record) {
            $lines[] = sprintf('value record %s %s', $directory->relative, $record->relative);
        }
    }

    /**
     * Adds a template and its include closure to the material and reports whether the
     * closure is independent of the build moment.
     *
     * @param list<string> $lines
     */
    private function addTemplate(array &$lines, string $name): bool
    {
        $cacheable = true;
        $seen = [];

        /** @var list<array{0: string, 1: int}> $queue template name and its depth */
        $queue = [[$name, 0]];

        while ($queue !== []) {
            [$current, $depth] = array_shift($queue);

            if (isset($seen[$current])) {
                continue;
            }

            $seen[$current] = true;

            $file = $this->config->templateFile($current);
            $hash = $this->hash($file);

            $lines[] = sprintf('template %s %s', $current, $hash ?? 'missing');

            if ($hash === null) {
                continue;
            }

            if ($this->usesBuildTime($file)) {
                $cacheable = false;
            }

            if ($depth >= self::MAX_DEPTH) {
                continue;
            }

            foreach (TemplateScanner::includes((string) $this->contents($file)) as $include) {
                $queue[] = [$include, $depth + 1];
            }
        }

        return $cacheable;
    }

    private function usesBuildTime(string $file): bool
    {
        if (!isset($this->buildTime[$file])) {
            $source = $this->contents($file);

            $this->buildTime[$file] = $source !== null && TemplateScanner::usesBuildTime($source);
        }

        return $this->buildTime[$file];
    }

    private function hash(string $file): ?string
    {
        $contents = $this->contents($file);

        return $contents === null ? null : hash('sha256', $contents);
    }

    private function contents(string $file): ?string
    {
        if (!array_key_exists($file, $this->contents)) {
            $contents = is_file($file) ? file_get_contents($file) : false;

            $this->contents[$file] = $contents === false ? null : $contents;
        }

        return $this->contents[$file];
    }

    /**
     * Path of a content file below the content root, so the key does not depend on where
     * the site lives (the cache itself stays local, see section 20).
     */
    private function display(string $file): string
    {
        $root = str_replace('\\', '/', rtrim($this->config->contentDir, '/\\'));
        $normalized = str_replace('\\', '/', $file);

        return str_starts_with($normalized, $root . '/')
            ? substr($normalized, strlen($root) + 1)
            : $normalized;
    }
}
