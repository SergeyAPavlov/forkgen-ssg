<?php

declare(strict_types=1);

namespace ForkGen\Content;

use ForkGen\Config\SiteConfig;
use ForkGen\Exceptions\ForkGenException;
use ForkGen\Schema\Route;
use ForkGen\Schema\Schema;
use ForkGen\Support\Path;
use Normalizer;

/**
 * Walks the content tree, validates every name and matches directories against routes
 * (docs/spec.md, sections 1, 3, 4 and 11).
 *
 * All name violations are collected and reported together, before any page is built.
 * Fenced divs of every markdown field are checked here as well (section 6.4): a broken
 * div, a reserved div name or a name collision is an error of the tree, not of one page,
 * so it stops the build before the first fork. With the incremental build the names of an
 * unchanged file come from DivCache instead of a parse (section 25.2): the file is read
 * only when its size or modification time moved, and a failed parse leaves no entry.
 * Service directories (names starting with "_") and hidden entries are never routed;
 * directories that match no route are reported as skipped and are not an error.
 */
final class SiteTreeLoader
{
    private const FIELD_FORMATS = ['md', 'html', 'txt'];

    private const FORBIDDEN_CHARACTERS = ['#', '?', '%', '&', '"', "'", '<', '>', '|', '\\', '*', ':'];

    /** @var list<string> */
    private array $errors = [];

    /** @var array<string, ContentDirectory> */
    private array $directories = [];

    public function __construct(
        private readonly SiteConfig $config,
        private readonly ?DivCache $divCache = null,
    ) {
    }

    /**
     * @throws ForkGenException when any name is invalid, fork keys collide or no page is left
     */
    public function load(Schema $schema): SiteTree
    {
        if (!is_dir($this->config->contentDir)) {
            throw new ForkGenException(sprintf('Directory "%s" does not exist.', $this->config->contentDir));
        }

        $this->errors = [];
        $this->directories = [];

        $this->walk($this->config->contentDir, '', false);

        ksort($this->directories, SORT_STRING);

        foreach ($this->directories as $directory) {
            $this->validateFencedDivs($directory);
        }

        // Values are read once per build, before matching: a bad date or a colliding slug
        // joins the other content errors instead of failing mid-render (section 5.4).
        $index = CollectionIndex::build($schema, $this->directories, $this->config->contentDir, $this->errors);

        if ($this->errors !== []) {
            throw new ForkGenException(implode(PHP_EOL, $this->errors));
        }

        return $this->match($schema, $index);
    }

    private function walk(string $source, string $relative, bool $service): void
    {
        $entries = scandir($source);

        if ($entries === false) {
            throw new ForkGenException(sprintf('Cannot read directory "%s".', $source));
        }

        sort($entries, SORT_STRING);

        $fields = [];
        $assets = [];

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || str_starts_with($entry, '.')) {
                continue;
            }

            $absolute = $source . DIRECTORY_SEPARATOR . $entry;
            $childRelative = $relative === '' ? $entry : $relative . '/' . $entry;

            if (is_link($absolute)) {
                $target = realpath($absolute);
                $root = realpath($this->config->contentDir);

                if ($target === false || $root === false || !Path::isInside($root, $target)) {
                    $this->errors[] = sprintf(
                        'symlink "%s" escapes the content root',
                        $this->display($childRelative)
                    );
                    continue;
                }

                if (is_dir($absolute)) {
                    $this->errors[] = sprintf('symlinked directory "%s" is not supported', $entry);
                    continue;
                }
            }

            if (is_dir($absolute)) {
                if (!$this->validateDirectoryName($entry, $childRelative)) {
                    continue;
                }

                $this->walk($absolute, $childRelative, $service || str_starts_with($entry, '_'));
                continue;
            }

            if (!$this->validateFileName($entry, $childRelative)) {
                continue;
            }

            if (str_starts_with($entry, '_')) {
                continue;
            }

            $field = $this->field($entry, $absolute, $relative);

            if ($field === null) {
                $assets[] = $absolute;
                continue;
            }

            if (isset($fields[$field->name])) {
                $this->errors[] = sprintf(
                    'Duplicate field "%s" in "%s".',
                    $field->name,
                    $this->display($relative)
                );
                continue;
            }

            $fields[$field->name] = $field;
        }

        $this->directories[$relative] = new ContentDirectory(
            relative: $relative,
            source: $source,
            service: $service,
            fields: $fields,
            assets: $assets,
        );
    }

    /**
     * Returns the field a file defines, or null when the file is an asset.
     */
    private function field(string $entry, string $absolute, string $relative): ?FieldFile
    {
        $extension = pathinfo($entry, PATHINFO_EXTENSION);

        if (!in_array($extension, self::FIELD_FORMATS, true)) {
            return null;
        }

        $name = pathinfo($entry, PATHINFO_FILENAME);

        if (str_contains($name, '.')) {
            $this->errors[] = sprintf(
                'Invalid name "%s": dots are not allowed in field names, use "%s".',
                $this->display($relative === '' ? $entry : $relative . '/' . $entry),
                $this->display($this->fixedPath($relative, str_replace('.', '-', $name) . '.' . $extension))
            );

            return null;
        }

        if (FieldNames::isReserved($name)) {
            $this->errors[] = sprintf(
                'Field name "%s" is reserved in "%s".',
                $name,
                $this->display($relative)
            );

            return null;
        }

        return new FieldFile($name, $absolute, $extension);
    }

    /**
     * Checks the fenced divs of every markdown field of one directory (docs/spec.md,
     * section 6.4): a malformed or unclosed div, a reserved div name, and a div that
     * collides with a field file or with another div are reported with the messages the
     * field resolver would use, but here they are collected for the whole site and stop
     * the build before any page is forked (section 12.1).
     *
     * The file name of the message is also the key of the div cache (section 25.2): the path
     * from the content directory with "/", so a moved content directory keeps the entries.
     */
    private function validateFencedDivs(ContentDirectory $directory): void
    {
        /** @var array<string, true> $divs names already taken by divs of this directory */
        $divs = [];

        foreach ($directory->fields as $field) {
            if (!$field->isMarkdown()) {
                continue;
            }

            $file = $directory->relative === ''
                ? basename($field->file)
                : $directory->relative . '/' . basename($field->file);

            $stat = $this->stat($field->file);
            $names = $stat === null ? null : $this->divCache?->names($file, $stat[0], $stat[1]);

            if ($names === null) {
                $contents = file_get_contents($field->file);

                if ($contents === false) {
                    $this->errors[] = sprintf('Cannot read field "%s".', $this->display($file));
                    continue;
                }

                try {
                    $names = Markdown::divNames($contents, $this->display($file));
                } catch (ForkGenException $error) {
                    $this->errors[] = $error->getMessage();
                    continue;
                }

                if ($stat !== null) {
                    $this->divCache?->remember($file, $stat[0], $stat[1], $names);
                }
            }

            foreach ($names as $name) {
                if (FieldNames::isReserved($name)) {
                    $this->errors[] = sprintf(
                        'Field name "%s" is reserved in "%s".',
                        $name,
                        $this->display($directory->relative)
                    );
                    continue;
                }

                if ($directory->field($name) !== null || isset($divs[$name])) {
                    $this->errors[] = sprintf(
                        'Duplicate field "%s" in "%s".',
                        $name,
                        $this->display($directory->relative)
                    );
                    continue;
                }

                $divs[$name] = true;
            }
        }
    }

    /**
     * Size and modification time of a field file, the key of the div cache (section 25.2).
     * null when the file cannot be stat()ed: it is read and parsed, and the read reports the
     * problem with the message of the field.
     *
     * @return array{int, int}|null
     */
    private function stat(string $file): ?array
    {
        // TreeWatcher clears the stat cache of the dev server before every rebuild; a plain
        // build runs in a new process, so one real stat() is enough here.
        $stat = @stat($file);

        return $stat === false ? null : [(int) $stat['size'], (int) $stat['mtime']];
    }

    /**
     * Matches the directories of the content root against the routes and adds the pages of
     * the collections, which no directory can match: a collection route describes the URL of
     * a value (section 26.5). The virtual directories join the tree under their model paths,
     * so an index page lists them like real subdirectories.
     */
    private function match(Schema $schema, CollectionIndex $index): SiteTree
    {
        $pages = [];
        $skipped = [];

        /** Real directories of the content root; collection values are not matched here. */
        $content = $this->directories;

        $directories = $content;

        foreach ($index->directories() as $path => $virtual) {
            $directories[$path] ??= $virtual;
        }

        ksort($directories, SORT_STRING);

        /** Directories of the tree, used to count the items of paginated collections. */
        $tree = new SiteTree($directories, [], [], []);

        foreach ($content as $directory) {
            if ($directory->service) {
                continue;
            }

            $route = $schema->routeFor($directory->path());

            if ($route === null) {
                $skipped[] = $directory->url();
                continue;
            }

            foreach ($this->pagesOf($directory, $route, $tree) as $page) {
                $pages[] = $page;
            }
        }

        foreach ($this->collectionPages($schema, $index) as $page) {
            $pages[] = $page;
        }

        usort($pages, static fn (Page $left, Page $right): int => strcmp($left->path, $right->path));
        sort($skipped, SORT_STRING);

        $this->checkForkKeys($pages);

        if ($this->errors !== []) {
            throw new ForkGenException(implode(PHP_EOL, $this->errors));
        }

        if ($pages === []) {
            throw new ForkGenException(sprintf(
                'No pages found in "%s": no directory matches any route.',
                $this->config->contentDir
            ));
        }

        $warnings = $schema->warnings;

        foreach ($schema->routes as $route) {
            if ($route->collection !== null) {
                if ($index->slugs($route->collection) === []) {
                    $warnings[] = sprintf('collection "%s" matched no directories', $route->collection);
                }

                continue;
            }

            if (!$this->matchesAnyDirectory($route, $content)) {
                $warnings[] = sprintf('route "%s" matched nothing', $route->path);
            }
        }

        return new SiteTree($directories, $pages, $skipped, $warnings, $index);
    }

    /**
     * Pages of the collection routes: one per value, not one per directory (section 26.5).
     * The page renders the virtual directory of the value, which the tree holds under the
     * same path, so "data" and "relative" agree here and a later language version can move
     * them apart (section 26.1).
     *
     * @return list<Page>
     */
    private function collectionPages(Schema $schema, CollectionIndex $index): array
    {
        $pages = [];

        foreach ($schema->collections as $name => $collection) {
            $route = $schema->collectionRoute($name);

            if ($route === null) {
                continue;
            }

            foreach ($index->slugs($name) as $slug) {
                $directory = $index->directory($name, $slug);

                if ($directory === null) {
                    continue;
                }

                $value = $index->value($name, $slug);
                $records = count($index->records($name, $slug));
                $total = $route->perPage === null
                    ? 1
                    : max(1, (int) ceil($records / $route->perPage));

                for ($number = 1; $number <= $total; $number++) {
                    $pages[] = new Page(
                        path: $directory->path(),
                        relative: $directory->relative,
                        source: $directory->source,
                        pagination: $route->perPage === null
                            ? null
                            : new Pagination($number, $total, $directory->relative),
                        data: $directory->relative,
                        collection: $name,
                        slug: $slug,
                        value: $value,
                    );
                }
            }
        }

        return $pages;
    }

    /**
     * Pages of one content directory: one page, or one page per slice of a paginated
     * collection (docs/spec.md, section 19.1). An empty collection still yields one
     * page, so the "empty" template of the page repeater is rendered.
     *
     * @return list<Page>
     */
    private function pagesOf(ContentDirectory $directory, Route $route, SiteTree $tree): array
    {
        if ($route->perPage === null) {
            return [new Page($directory->path(), $directory->relative, $directory->source, null, $route->pageFile)];
        }

        $items = count(Subdirectories::of($tree, $directory));
        $total = max(1, (int) ceil($items / $route->perPage));

        $pages = [];

        for ($number = 1; $number <= $total; $number++) {
            $pages[] = new Page(
                $directory->path(),
                $directory->relative,
                $directory->source,
                new Pagination($number, $total, $directory->relative),
            );
        }

        return $pages;
    }

    /**
     * @param array<string, ContentDirectory> $directories real directories of the content root
     */
    private function matchesAnyDirectory(Route $route, array $directories): bool
    {
        foreach ($directories as $directory) {
            if (!$directory->service && $route->matches($directory->path())) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<Page> $pages
     */
    private function checkForkKeys(array $pages): void
    {
        /** @var array<string, Page> $owners */
        $owners = [];

        foreach ($pages as $page) {
            $key = $page->forkKey();

            if (isset($owners[$key])) {
                $this->errors[] = sprintf(
                    'Pages "%s" and "%s" share the fork key "%s"; rename one of the directories.',
                    $owners[$key]->url(),
                    $page->url(),
                    $key
                );
                continue;
            }

            $owners[$key] = $page;
        }
    }

    private function validateDirectoryName(string $name, string $relative): bool
    {
        if (Route::isDirectoryName($name)) {
            return $this->validateNfc($name, $relative);
        }

        $this->errors[] = sprintf(
            'Invalid name "%s": %s, use "%s".',
            $this->display($relative),
            $this->reason($name, true),
            $this->display($this->suggestedPath($relative, $name, true))
        );

        return false;
    }

    private function validateFileName(string $name, string $relative): bool
    {
        if (preg_match('/^[\p{Ll}_][\p{Ll}\p{Nd}_.-]*$/u', $name) === 1 && !str_ends_with($name, '.')) {
            return $this->validateNfc($name, $relative);
        }

        $this->errors[] = sprintf(
            'Invalid name "%s": %s, use "%s".',
            $this->display($relative),
            $this->reason($name, false),
            $this->display($this->suggestedPath($relative, $name, false))
        );

        return false;
    }

    private function validateNfc(string $name, string $relative): bool
    {
        if (!class_exists(Normalizer::class)) {
            return true;
        }

        $normalized = Normalizer::normalize($name, Normalizer::FORM_C);

        if ($normalized === false || $normalized === $name) {
            return true;
        }

        $this->errors[] = sprintf(
            'Invalid name "%s": it is not in Unicode NFC form, use "%s".',
            $this->display($relative),
            $this->display($this->fixedPath($relative, $normalized))
        );

        return false;
    }

    private function reason(string $name, bool $directory): string
    {
        if (preg_match('/\p{Lu}/u', $name) === 1) {
            return 'uppercase is not allowed';
        }

        if (preg_match('/\s/u', $name) === 1) {
            return 'space is not allowed';
        }

        foreach (self::FORBIDDEN_CHARACTERS as $character) {
            if (str_contains($name, $character)) {
                return sprintf('character "%s" is not allowed', $character);
            }
        }

        if (str_starts_with($name, '-')) {
            return 'a leading "-" is not allowed';
        }

        if (preg_match('/^\p{Nd}/u', $name) === 1) {
            return 'the name must start with a lowercase letter';
        }

        if (!$directory && str_ends_with($name, '.')) {
            return 'a trailing "." is not allowed';
        }

        return 'only lowercase letters, digits, "-", "_"'
            . ($directory ? '' : ' and "."')
            . ' are allowed';
    }

    private function suggestedPath(string $relative, string $name, bool $directory): string
    {
        $fixed = strtolower($name);
        $fixed = preg_replace('/\s+/u', '-', $fixed) ?? $fixed;
        $fixed = $directory
            ? (preg_replace('/[^\p{L}\p{Nd}_-]+/u', '-', $fixed) ?? $fixed)
            : (preg_replace('/[^\p{L}\p{Nd}_.-]+/u', '-', $fixed) ?? $fixed);
        $fixed = preg_replace('/-{2,}/u', '-', $fixed) ?? $fixed;
        $fixed = trim($fixed, '-');

        if (!$directory) {
            $fixed = rtrim($fixed, '.');
        }

        if ($fixed === '') {
            $fixed = $directory ? 'page' : 'file';
        }

        if (preg_match('/^[\p{Ll}_]/u', $fixed) !== 1) {
            $fixed = 'x-' . $fixed;
        }

        return $this->fixedPath($relative, $fixed);
    }

    private function fixedPath(string $relative, string $name): string
    {
        $position = strrpos($relative, '/');

        return $position === false ? $name : substr($relative, 0, $position + 1) . $name;
    }

    /**
     * Path shown to the author: relative to the parent of the content root,
     * for example "content/blog/Hello".
     */
    private function display(string $relative): string
    {
        $base = basename($this->config->contentDir);

        return $relative === '' ? $base : $base . '/' . $relative;
    }
}


