<?php

declare(strict_types=1);

namespace ForkGen\Generate;

use ForkGen\Config\SiteConfig;
use ForkGen\Content\ContentDirectory;
use ForkGen\Content\Page;
use ForkGen\Content\SiteTree;
use ForkGen\Content\SourcePath;
use ForkGen\Content\Subdirectories;
use ForkGen\Render\TemplateScanner;
use ForkGen\Schema\BlockDefinition;
use ForkGen\Schema\Route;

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
 */
final class PageFingerprint
{
    /**
     * Version of the material; raising it invalidates every cached key. 6 — the spelling
     * of a collection value (section 26.4: a declared value has no records, so "page.value"
     * needs its own material line); 5 — the language versions of section 27 (languages,
     * translations, alternates); 4 — the records of a collection value (section 26.8);
     * 3 — the "env" allowlist values of section 23.3; 2 — the link addressing of section 22.
     */
    public const VERSION = 6;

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

    public function __construct(
        private readonly SiteConfig $config,
        private readonly SiteTree $tree,
    ) {
    }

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
            $this->config->assetsUrlName() ?? '-'
        );
        $lines[] = $this->environment();

        // The languages of the site and the versions of this page are read by the render
        // ("site.lang", "page.lang", "page.alternate.*", section 27.10). Adding a language,
        // or a version of this page, changes its HTML without touching a content file.
        $lines[] = 'languages ' . implode(' ', $this->config->languages);

        foreach ($page->alternates as $code => $alternate) {
            $lines[] = sprintf('alternate %s %s', $code, $alternate === '' ? '-' : $alternate);
        }

        $pageDirectory = $this->tree->directory($page->data);

        if ($pageDirectory !== null) {
            $this->addFields($lines, $pageDirectory, $page->lang);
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
            }
        }

        foreach ($route->blocks as $block) {
            $directories = $this->directories($page, $block);

            if ($directories === null) {
                // The block fails at render; nothing to depend on.
                continue;
            }

            foreach ($directories as $directory) {
                $this->addFields($lines, $directory, $page->lang);
                $this->addValue($lines, $directory);
            }

            if ($block->repeats && $block->sort === 'dir.mtime') {
                $cacheable = false;
            }

            foreach (self::blockTemplates($block) as $template) {
                $cacheable = $this->addTemplate($lines, $template) && $cacheable;
            }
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
     * Template names of a block: the item template, the wrapper and the empty state. A
     * field block has no template.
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

        return $names;
    }

    /**
     * Material of a directory: its base fields and the translations of the language the page
     * is rendered in (section 27.10). The base page cannot read a translation, so it keeps its
     * key when a translation changes; a language version falls back to the base fields, so
     * both sets are part of its material.
     *
     * @param list<string> $lines
     */
    private function addFields(array &$lines, ContentDirectory $directory, ?string $language): void
    {
        foreach ($directory->fields as $field) {
            $lines[] = sprintf(
                'content %s %s',
                $this->display($field->file),
                $this->hash($field->file) ?? 'missing'
            );
        }

        $translations = $directory->translations[$directory->lang ?? $language] ?? [];

        foreach ($translations as $field) {
            $lines[] = sprintf(
                'translation %s %s',
                $this->display($field->file),
                $this->hash($field->file) ?? 'missing'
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
