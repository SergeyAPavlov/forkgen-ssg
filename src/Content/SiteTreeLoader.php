<?php

declare(strict_types=1);

namespace ForkGen\Content;

use ForkGen\Config\SiteConfig;
use ForkGen\Exceptions\ForkGenException;
use ForkGen\Hook\FieldText;
use ForkGen\Hook\Hooks;
use ForkGen\Log\Logger;
use ForkGen\Support\Transliteration;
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
        private readonly ?Logger $logger = null,
        ?Hooks $hooks = null,
    ) {
        $this->mirrors = new LanguageMirror($config);
        $this->hooks = $hooks ?? Hooks::none();
    }

    private readonly LanguageMirror $mirrors;

    private readonly Hooks $hooks;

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
        $this->checkLanguageDirectories();

        ksort($this->directories, SORT_STRING);

        foreach ($this->directories as $directory) {
            $this->validateFencedDivs($directory);
        }

        // Values are read once per build, before matching: a bad date or a colliding slug
        // joins the other content errors instead of failing mid-render (section 5.4).
        $index = CollectionIndex::build($schema, $this->directories, $this->config->contentDir, $this->errors, $this->hooks);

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
        /** @var array<string, array<string, FieldFile>> $translations language => field name => file */
        $translations = [];
        $assets = [];
        /** @var list<string> $children direct subdirectories of this directory (section 8) */
        $children = [];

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
                        $this->display($childRelative),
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

                // Service ("_") subdirectories are never items of a repeater (section 9.1)
                // and never count for "dir.count" (section 8).
                if (!str_starts_with($entry, '_')) {
                    $children[] = $entry;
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

            $field = $this->field($entry, $absolute, $relative, $service);

            if ($field === null) {
                $assets[] = $absolute;
                continue;
            }

            // An image field is copied as an asset as well (section 33): the file defines the
            // field and stays next to the page its template prints the tag on.
            if ($field->isImage()) {
                $assets[] = $absolute;
            }

            if ($field->lang === null) {
                if (isset($fields[$field->name])) {
                    $this->errors[] = sprintf(
                        'Duplicate field "%s" in "%s".',
                        $field->name,
                        $this->display($relative),
                    );
                    continue;
                }

                $fields[$field->name] = $field;
                continue;
            }

            if (isset($translations[$field->lang][$field->name])) {
                $this->errors[] = sprintf(
                    'Duplicate field "%s" in "%s".',
                    $field->name . '.' . $field->lang,
                    $this->display($relative),
                );
                continue;
            }

            $translations[$field->lang][$field->name] = $field;
        }

        $this->directories[$relative] = new ContentDirectory(
            relative: $relative,
            source: $source,
            service: $service,
            fields: $fields,
            assets: $assets,
            translations: $translations,
            children: $children,
        );
    }

    /**
     * Returns the field a file defines, or null when the file is an asset. A stem that ends
     * with ".<code>" of a configured language names a translation of the field (section
     * 27.3): "title.en.md" translates "title". The default language keeps the base files, so
     * "title.ru.md" is an error rather than a file nothing reads.
     *
     * A graphic file is an image field (section 33) only when its base name is a field name
     * of section 6.1: everything else stays an asset, like every file of a service directory.
     */
    private function field(string $entry, string $absolute, string $relative, bool $service): ?FieldFile
    {
        $extension = pathinfo($entry, PATHINFO_EXTENSION);

        if (in_array($extension, FieldFile::IMAGE_FORMATS, true)) {
            return $this->imageField($entry, $absolute, $service);
        }

        if (!in_array($extension, self::FIELD_FORMATS, true)) {
            return null;
        }

        $name = pathinfo($entry, PATHINFO_FILENAME);
        $lang = null;
        $position = strrpos($name, '.');

        if ($position !== false) {
            $suffix = substr($name, $position + 1);
            $base = substr($name, 0, $position);
            $display = $this->display($relative === '' ? $entry : $relative . '/' . $entry);
            $fixed = $this->display($this->fixedPath($relative, str_replace('.', '-', $name) . '.' . $extension));
            $configured = in_array($suffix, $this->config->languages, true);

            if (str_contains($base, '.')) {
                $this->errors[] = sprintf(
                    'Invalid name "%s": dots are not allowed in field names, use "%s".',
                    $display,
                    $fixed,
                );

                return null;
            }

            // A suffix of two or three letters on a site with languages is a typo of a
            // language code far more often than a dotted field name (section 27.9).
            if (!$configured && count($this->config->languages) > 1 && preg_match('/^[a-z]{2,3}$/', $suffix) === 1) {
                $this->errors[] = sprintf(
                    'Invalid name "%s": "%s" is not a configured language (languages: %s), use "%s".',
                    $display,
                    $suffix,
                    implode(', ', $this->config->languages),
                    $fixed,
                );

                return null;
            }

            if (!$configured) {
                $this->errors[] = sprintf(
                    'Invalid name "%s": dots are not allowed in field names, use "%s".',
                    $display,
                    $fixed,
                );

                return null;
            }

            if ($suffix === $this->config->defaultLanguage()) {
                $this->errors[] = sprintf(
                    'Invalid name "%s": "%s" is the default language and keeps the base files, use "%s".',
                    $display,
                    $suffix,
                    $this->display($this->fixedPath($relative, $base . '.' . $extension)),
                );

                return null;
            }

            $name = $base;
            $lang = $suffix;
        }

        if (FieldNames::isReserved($name)) {
            $this->errors[] = sprintf(
                'Field name "%s" is reserved in "%s".',
                $name,
                $this->display($relative),
            );

            return null;
        }

        return new FieldFile($name, $absolute, $extension, $lang);
    }

    /**
     * Graphic file as a field (section 33): "cover.jpg" is the field "cover" and its file is
     * copied as an asset. The base name has to be a field name of section 6.1 — no dots, no
     * reserved words — so "cover.de.jpg", "my.photo.jpg" and "page.png" stay plain assets, and
     * an image is never translated: "cover.en.jpg" does not translate "cover". A service
     * directory keeps its graphics as assets as well: the directory is not copied to the
     * output (section 10.2), and a tag pointing at a missing file is worse than no field.
     */
    private function imageField(string $entry, string $absolute, bool $service): ?FieldFile
    {
        if ($service) {
            return null;
        }

        $name = pathinfo($entry, PATHINFO_FILENAME);

        if (!FieldNames::isValid($name) || FieldNames::isReserved($name)) {
            return null;
        }

        return new FieldFile($name, $absolute, pathinfo($entry, PATHINFO_EXTENSION), null);
    }

    /**
     * A version lives under "<lang>/", so the first segment of a path is a language code and
     * a real "content/en/" would collide with the mirror "en" (section 27.4).
     */
    private function checkLanguageDirectories(): void
    {
        $codes = $this->config->languages;

        if (count($codes) < 2) {
            return;
        }

        foreach (array_keys($this->directories) as $relative) {
            $relative = (string) $relative;
            $slash = strpos($relative, '/');
            $first = $slash === false ? $relative : substr($relative, 0, $slash);

            if ($first === '' || $first === $this->config->defaultLanguage() || !in_array($first, $codes, true)) {
                continue;
            }

            $this->errors[] = sprintf(
                'Directory "%s" is reserved for the language "%s": its pages are built from "<field>.%s.<ext>" files.',
                $this->display($relative),
                $first,
                $first,
            );
        }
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
        /** Base fields are taken in every language: the resolver reads them before any div. */
        $base = $directory->fields;
        /** @var array<string, array<string, true>> $divs language => names already taken by divs */
        $divs = [];

        foreach (array_merge([null], array_keys($directory->translations)) as $lang) {
            $language = $lang ?? '';
            $fields = $lang === null ? $base : ($directory->translations[$lang] ?? []);

            foreach ($fields as $field) {
                if (!$field->isMarkdown()) {
                    continue;
                }

                $file = $directory->relative === ''
                    ? basename($field->file)
                    : $directory->relative . '/' . basename($field->file);

                $stat = $this->stat($field->file);
                // The names of a file depend on the text the "field_text" hook returns
                // (section 36.4), so the key carries the hash of the hook file: editing the
                // hook invalidates the cached names of every markdown field (section 36.7).
                $key = $this->hooks->fieldTextHash() === null
                    ? $file
                    : $file . ' hook ' . $this->hooks->fieldTextHash();
                $names = $stat === null ? null : $this->divCache?->names($key, $stat[0], $stat[1]);

                if ($names === null) {
                    $contents = file_get_contents($field->file);

                    if ($contents === false) {
                        $this->errors[] = sprintf('Cannot read field "%s".', $this->display($file));
                        continue;
                    }

                    try {
                        $text = $this->hooks->fieldText(new FieldText(
                            $field->name,
                            $this->display($file),
                            $field->format,
                            $field->lang,
                            Markdown::normalize($contents),
                        ));
                        $names = Markdown::divNames($text, $this->display($file));
                    } catch (ForkGenException $error) {
                        $this->errors[] = $error->getMessage();
                        continue;
                    }

                    if ($stat !== null) {
                        $this->divCache?->remember($key, $stat[0], $stat[1], $names);
                    }
                }

                foreach ($names as $name) {
                    if (FieldNames::isReserved($name)) {
                        $this->errors[] = sprintf(
                            'Field name "%s" is reserved in "%s".',
                            $name,
                            $this->display($directory->relative),
                        );
                        continue;
                    }

                    if (isset($base[$name]) || isset($fields[$name]) || isset($divs[$language][$name])) {
                        $this->errors[] = sprintf(
                            'Duplicate field "%s" in "%s".',
                            $lang === null ? $name : $name . '.' . $lang,
                            $this->display($directory->relative),
                        );
                        continue;
                    }

                    $divs[$language][$name] = true;
                }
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
     * A site with several languages holds a mirror of a directory under "<lang>/" (section
     * 27.4). Mirrors are matched by the path of the directory they mirror, so "/en/blog"
     * answers the route of "/blog" and its pages differ only in prefix, data and language.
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

        foreach ($this->mirrors->build($directories, $index) as $path => $mirror) {
            $directories[$path] = $mirror;
        }

        ksort($directories, SORT_STRING);

        /** Directories of the tree, used to count the items of paginated collections. */
        $tree = new SiteTree($directories, [], [], []);

        foreach ($directories as $directory) {
            // A value gets its pages from its collection route, never from a route of its
            // own path (section 26.5).
            if ($directory->service || $directory->virtual) {
                continue;
            }

            $route = $schema->routeFor($directory->routePath());

            if ($route === null) {
                $this->logger?->debug(sprintf('dir %s: no route', $directory->url()));

                // A version without a route of its own is no loss: the directory it mirrors
                // is reported once, under its own URL.
                if ($directory->lang === null) {
                    $skipped[] = $directory->url();
                }

                continue;
            }

            $this->logger?->debug(sprintf('dir %s: route "%s"', $directory->url(), $route->path));

            // "page_file" routes write an artifact of the site ("/feed", "/not-found"), not
            // a page a language could translate (section 27.7).
            if ($directory->lang !== null && $route->pageFile !== null) {
                continue;
            }

            foreach ($this->pagesOf($directory, $route, $tree) as $page) {
                $pages[] = $page;
            }
        }

        foreach ($this->collectionPages($schema, $index, $directories) as $page) {
            $pages[] = $page;
        }

        usort($pages, static fn(Page $left, Page $right): int => strcmp($left->path, $right->path));
        sort($skipped, SORT_STRING);

        $this->checkForkKeys($pages);
        $this->fillAlternates($pages);

        if ($this->errors !== []) {
            throw new ForkGenException(implode(PHP_EOL, $this->errors));
        }

        if ($pages === []) {
            throw new ForkGenException(sprintf(
                'No pages found in "%s": no directory matches any route.',
                $this->config->contentDir,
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

        foreach ($this->config->languages as $language) {
            if ($language !== $this->config->defaultLanguage() && !$this->hasPages($pages, $language)) {
                $warnings[] = sprintf('language "%s" has no pages', $language);
            }
        }

        return new SiteTree($directories, $pages, $skipped, $warnings, $index);
    }

    /**
     * Pages of the collection routes: one per value, not one per directory (section 26.5).
     * The page renders the virtual directory of the value, which the tree holds under the
     * same path, so "data" and "relative" agree here.
     *
     * A value with a language version gets a page per language: "data" is the mirror
     * ("en/tags/php"), "relative" and "path" carry the prefix, "routePath" is the path of the
     * value it stands for, so the page keeps the pagination of its collection (section 27.5).
     *
     * @param array<string, ContentDirectory> $directories real directories, values and mirrors
     *
     * @return list<Page>
     */
    private function collectionPages(Schema $schema, CollectionIndex $index, array $directories): array
    {
        $pages = [];

        foreach ($directories as $directory) {
            if (!$directory->virtual) {
                continue;
            }

            $value = $index->valueAt(ltrim($directory->routePath(), '/'));

            if ($value === null) {
                continue;
            }

            $route = $schema->collectionRoute($value['name']);

            if ($route === null) {
                continue;
            }

            $records = count($value['records']);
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
                    collection: $value['name'],
                    slug: $value['slug'],
                    value: $value['value'],
                    lang: $directory->lang,
                    routePath: $directory->routePath(),
                );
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
            return [new Page(
                path: $directory->path(),
                relative: $directory->relative,
                source: $directory->source,
                pageFile: $route->pageFile,
                lang: $directory->lang,
                routePath: $directory->routePath(),
            )];
        }

        $items = count(Subdirectories::of($tree, $directory));
        $total = max(1, (int) ceil($items / $route->perPage));

        $pages = [];

        for ($number = 1; $number <= $total; $number++) {
            $pages[] = new Page(
                path: $directory->path(),
                relative: $directory->relative,
                source: $directory->source,
                pagination: new Pagination($number, $total, $directory->relative),
                lang: $directory->lang,
                routePath: $directory->routePath(),
            );
        }

        return $pages;
    }

    /**
     * Fills Page::$alternates once every page is known (section 27.9). Two pages are versions
     * of each other when they answer the same route path and the same page number, which is
     * what "routePath" and the pagination hold; every configured language gets an entry, an
     * empty string where the page has no version in that language, so a switcher renders no
     * link instead of a broken one.
     *
     * @param list<Page> $pages
     */
    private function fillAlternates(array $pages): void
    {
        $default = $this->config->defaultLanguage();

        if ($default === null) {
            return;
        }

        /** @var array<string, array<string, Page>> $versions path and page number => language => page */
        $versions = [];

        foreach ($pages as $page) {
            $number = $page->pagination?->number;
            $key = $page->routePath() . '#' . ($number ?? 1);
            $versions[$key][$page->lang ?? $default] = $page;
        }

        foreach ($versions as $group) {
            foreach ($group as $page) {
                foreach ($this->config->languages as $language) {
                    $version = $group[$language] ?? null;
                    $page->alternates[$language] = $version === null ? '' : $version->url();
                }
            }
        }
    }

    /**
     * @param list<Page> $pages
     */
    private function hasPages(array $pages, string $language): bool
    {
        foreach ($pages as $page) {
            if ($page->lang === $language) {
                return true;
            }
        }

        return false;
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
                    $key,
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
            $this->display($this->suggestedPath($relative, $name, true)),
        );

        return false;
    }

    private function validateFileName(string $name, string $relative): bool
    {
        if (preg_match('/^[a-z_][a-z0-9_.-]*$/', $name) === 1 && !str_ends_with($name, '.')) {
            return $this->validateNfc($name, $relative);
        }

        $this->errors[] = sprintf(
            'Invalid name "%s": %s, use "%s".',
            $this->display($relative),
            $this->reason($name, false),
            $this->display($this->suggestedPath($relative, $name, false)),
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
            $this->display($this->fixedPath($relative, $normalized)),
        );

        return false;
    }

    private function reason(string $name, bool $directory): string
    {
        if (preg_match('/[^\x00-\x7F]/', $name) === 1) {
            return 'only Latin letters are allowed';
        }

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
        $fixed = Transliteration::toLatin(mb_strtolower($name, 'UTF-8'));
        $fixed = preg_replace('/\s+/u', '-', $fixed) ?? $fixed;
        $fixed = $directory
            ? (preg_replace('/[^a-z0-9_-]+/', '-', $fixed) ?? $fixed)
            : (preg_replace('/[^a-z0-9_.-]+/', '-', $fixed) ?? $fixed);
        $fixed = preg_replace('/-{2,}/u', '-', $fixed) ?? $fixed;
        $fixed = trim($fixed, '-');

        if (!$directory) {
            $fixed = rtrim($fixed, '.');
        }

        if ($fixed === '') {
            $fixed = $directory ? 'page' : 'file';
        }

        if (preg_match('/^[a-z_]/', $fixed) !== 1) {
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
