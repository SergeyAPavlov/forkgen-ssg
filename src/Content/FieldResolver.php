<?php

declare(strict_types=1);

namespace ForkGen\Content;

use ForkGen\Config\SiteConfig;
use ForkGen\Exceptions\ForkGenException;
use ForkGen\Hook\FieldText;
use ForkGen\Hook\Hooks;
use ForkGen\Schema\Route;
use ForkGen\Schema\Schema;

/**
 * Resolves field names and built-in values for a block (docs/spec.md, sections 6 and 8).
 *
 * Order: built-in value, field file, fenced div, error. A field is read once per build
 * and cached, so repeated references do not re-parse Markdown. "site.base_path" and
 * "site.assets_url" are built-in values that shadow a var of the same name: the schema
 * rejects such a var (docs/spec.md, sections 8 and 22.4).
 *
 * URLs are converted here and nowhere else (section 22.1): the model keeps canonical
 * paths, UrlConverter turns them into the form of "url_style" for the origin of the page
 * being rendered. Directory URLs stay directories, page links get "index.html" in the
 * "file" style (sections 19.1 and 22.5).
 *
 * The values of the collections (section 26) are the index the "|links" filter reads
 * (section 30): a value in the index becomes a link to its page, a value outside it stays
 * plain text. Without the index (null) the filter fails, so a resolver built for a test
 * never prints a link it cannot check.
 *
 * A field file of an image format (section 33) renders as an "<img>" tag with the size of
 * the file itself, read by getimagesize(), and the description of the "<name>-alt" or "alt"
 * field of the directory ("alt" is empty when there is neither): the HTML form is the tag, the
 * text form is the URL of the file converted from the page address, like "dir.url". The size
 * is read once per file; a file that is not a readable image fails only the page whose
 * template prints it.
 *
 * The 2.0 hooks (section 36.4) change the text of a field before it is rendered: every text
 * file is normalized and then passed through the "field_text" hook, so the format rules and
 * the fenced divs work on the hooked text and "|links" splits the same result as the
 * collection index. The data values "data.<path>" (section 37) are built-in values rendered
 * by the rules of their format; Data::load() read them once per build, already normalized
 * and hooked, and the resolver only renders and caches the HTML.
 */
final class FieldResolver
{
    /** @var array<string, array{html: string, divs: list<array{name: string, html: string}>}> */
    private array $documents = [];

    /** @var array<string, array<string, string>> directory source => div name => html */
    private array $divs = [];

    /** @var array<string, array{int, int}|null> field file => width and height, null when unreadable */
    private array $images = [];

    private readonly UrlConverter $urls;

    public function __construct(
        private readonly SiteConfig $config,
        private readonly Schema $schema,
        private readonly string $now,
        private readonly Markdown $markdown = new Markdown(),
        private readonly ?CollectionIndex $collections = null,
        ?Hooks $hooks = null,
        private readonly ?Data $data = null,
    ) {
        $this->urls = new UrlConverter($config->urlStyle, $config->basePath);
        $this->hooks = $hooks ?? Hooks::none();
    }

    private readonly Hooks $hooks;

    /**
     * Field value as HTML: Markdown is rendered, ".html" is kept as is, ".txt" becomes paragraphs.
     *
     * The language of the scope decides which file wins (section 27.6): the translation
     * "<field>.<lang>.<ext>" when the directory has one, the base field otherwise.
     */
    public function html(string $name, FieldScope $scope): string
    {
        $builtin = $this->builtin($name, $scope);

        if ($builtin !== null) {
            return $builtin;
        }

        $lang = $scope->lang();
        $divs = $this->divValues($scope->directory, $lang);
        $field = self::field($scope->directory, $name, $lang);

        if ($field !== null) {
            return $field->isImage() ? $this->image($field, $scope) : $this->document($field)['html'];
        }

        if (isset($divs[$name])) {
            return $divs[$name];
        }

        throw new ForkGenException(sprintf(
            'Undefined field "%s" in "%s" (known: %s).',
            $name,
            $this->displayDirectory($scope->directory),
            implode(', ', $this->known($scope)),
        ));
    }

    /**
     * Plain text of a field: tags stripped, entities decoded, "& < > \"" escaped. An image
     * field has no text: its text form is the URL of the file (section 33).
     */
    public function text(string $name, FieldScope $scope): string
    {
        $field = $this->fieldOf($name, $scope);

        if ($field !== null && $field->isImage()) {
            return self::escape($this->imageUrl($field, $scope));
        }

        return self::plain($this->html($name, $scope));
    }

    /**
     * Plain text without escaping, trimmed: the value a "sort" key compares
     * (docs/spec.md, section 9.3). An image field is compared by its URL (section 33).
     */
    public function plainText(string $name, FieldScope $scope): string
    {
        $field = $this->fieldOf($name, $scope);

        if ($field !== null && $field->isImage()) {
            return $this->imageUrl($field, $scope);
        }

        return self::unplain($this->html($name, $scope));
    }

    /**
     * Value as plain text, for a placeholder with "|text" (docs/spec.md, section 7.2).
     */
    public static function plain(string $html): string
    {
        return htmlspecialchars(self::unplain($html), ENT_COMPAT | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Whether a template may use the name at all: a built-in prefix, a field file or a
     * fenced div of the scope. Templates use it to tell a typo from a name the resolver
     * rejects with its own message, so the set of names stays closed (docs/spec.md,
     * sections 7.2 and 8).
     *
     * A built-in prefix counts as known even when the concrete key is invalid: "dir.foo",
     * "site.missing" and "item.index" outside a repeater are reported by the resolver
     * with messages that name the available values.
     */
    public function has(string $name, FieldScope $scope): bool
    {
        if (self::isBuiltin($name)) {
            return true;
        }

        $lang = $scope->lang();

        if (self::field($scope->directory, $name, $lang) !== null) {
            return true;
        }

        return isset($this->divValues($scope->directory, $lang)[$name]);
    }

    /**
     * Values of a value field as links to the pages of their collection (docs/spec.md,
     * section 30): "<a href=\"/tags/php/\">php</a>, <a href=\"/tags/tools/\">tools</a>".
     *
     * The order of the steps is fixed (section 30.3). The field is read like any other — the
     * translation first, then the base file, no fenced div: a div is markup, not a value;
     * the values are split by the one parser of CollectionIndex::names(), so "|links" and
     * "/tags/" agree; exactly one collection must claim the field as its "field", it must
     * have a route and must not group dates; and the index must know the value, otherwise
     * the value stays plain text. The link is the language prefix of the page, the route
     * prefix up to the first wildcard and the slug, converted by UrlConverter from the page
     * URL, so "url_style", "base_path" and a language version all behave like "dir.url".
     * A field of separators only is an empty string, not an error (section 26.2).
     */
    public function links(string $name, FieldScope $scope): string
    {
        if (self::isBuiltin($name)) {
            throw new ForkGenException(sprintf(
                'The filter "links" is not available for built-in value "%s".',
                $name,
            ));
        }

        $field = self::field($scope->directory, $name, $scope->lang());

        if ($field === null) {
            throw new ForkGenException(sprintf(
                'Undefined field "%s" in "%s" (known: %s).',
                $name,
                $this->displayDirectory($scope->directory),
                implode(', ', $this->known($scope)),
            ));
        }

        if ($field->isImage()) {
            throw new ForkGenException(sprintf(
                'Field "%s" is an image: the filter "links" needs a value field.',
                $name,
            ));
        }

        $matches = $this->collectionsForField($name);

        if ($matches === []) {
            throw new ForkGenException(sprintf(
                'Field "%s" is not the "field" of any collection: use "|text" for plain text.',
                $name,
            ));
        }

        if (count($matches) > 1) {
            throw new ForkGenException(sprintf(
                'Field "%s" is the "field" of collections "%s": links are ambiguous.',
                $name,
                implode('" and "', $matches),
            ));
        }

        $collection = $this->schema->collections[$matches[0]];
        $route = $this->schema->collectionRoute($collection->name);

        if ($route === null) {
            throw new ForkGenException(sprintf(
                'Collection "%s" has no route with "collection: %s": links cannot be built.',
                $collection->name,
                $collection->name,
            ));
        }

        if ($collection->group !== null) {
            throw new ForkGenException(sprintf(
                'Collection "%s" groups dates: "|links" needs a value collection.',
                $collection->name,
            ));
        }

        $index = $this->collections;

        if ($index === null) {
            throw new ForkGenException(
                'The filter "links" requires the collection index: none was built for this render.',
            );
        }

        $contents = is_file($field->file) ? file_get_contents($field->file) : false;

        if ($contents === false) {
            throw new ForkGenException(sprintf('Cannot read field "%s".', $this->displayFile($field->file)));
        }

        // The value field is read like any other text of section 36.4: normalized, then
        // through the "field_text" hook, so the links and the collection index agree.
        $contents = $this->hooks->fieldText(new FieldText(
            $field->name,
            $this->displayFile($field->file),
            $field->format,
            $field->lang,
            Markdown::normalize($contents),
        ));

        $prefix = $this->langPrefix($scope) . self::routePrefix($route);
        $html = [];

        foreach (CollectionIndex::names($contents) as $value) {
            $slug = CollectionIndex::slug($value);

            // A value whose slug is empty has no page to link to, like a value outside the
            // index (section 30.3, step 9): it stays plain text.
            if ($slug === '' || !$index->has($collection->name, $slug)) {
                $html[] = self::escape($value);

                continue;
            }

            // The name is the normalized one of the index — the spelling of the first
            // record in "source" order (section 30.3, step 5), so one value is printed the
            // same way in every card.
            $html[] = sprintf(
                '<a href="%s">%s</a>',
                $this->urls->link('/' . $prefix . $slug . '/', $scope->pageUrl()),
                self::escape($index->value($collection->name, $slug)),
            );
        }

        return implode(', ', $html);
    }

    /**
     * Names of the collections whose "field" is the name (section 26.4), sorted, so an
     * ambiguous field names its collections in a predictable order.
     *
     * @return list<string>
     */
    private function collectionsForField(string $name): array
    {
        $names = [];

        foreach ($this->schema->collections as $key => $collection) {
            if ($collection->field === $name) {
                $names[] = (string) $key;
            }
        }

        sort($names, SORT_STRING);

        return $names;
    }

    /**
     * URL prefix of a collection route: the segments before the first wildcard, so a route
     * "/tags/…" gives "tags/" and "/archive/…/…" gives "archive/"; a route that starts with a
     * wildcard gives "". The number of wildcards does not matter: a slug is always one
     * segment (section 26.3).
     */
    private static function routePrefix(Route $route): string
    {
        $segments = [];

        foreach (Route::segments($route->path) as $segment) {
            if (str_contains($segment, '*')) {
                break;
            }

            $segments[] = $segment;
        }

        return $segments === [] ? '' : implode('/', $segments) . '/';
    }

    /**
     * Whether the name belongs to a built-in group (section 8): such a name is resolved by
     * the resolver itself and never by a field file, so "|links" refuses it.
     */
    private static function isBuiltin(string $name): bool
    {
        return $name === 'now'
            || str_starts_with($name, 'site.')
            || str_starts_with($name, 'data.')
            || str_starts_with($name, 'dir.')
            || str_starts_with($name, 'page.')
            || str_starts_with($name, 'item.')
            || str_starts_with($name, 'env.')
            || str_starts_with($name, 'block.');
    }

    /**
     * Escaping of a value in the link form: the same entities as FieldResolver::plain()
     * writes, so a value with "<" or "&" prints as text and never as markup.
     */
    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_COMPAT | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Field file of a scope language: the translation when the directory has one, the base
     * field otherwise (section 27.6). Null is the default language, whose fields are the
     * base files.
     */
    private static function field(ContentDirectory $directory, string $name, ?string $lang): ?FieldFile
    {
        if ($lang !== null) {
            $translation = $directory->translation($name, $lang);

            if ($translation !== null) {
                return $translation;
            }
        }

        return $directory->field($name);
    }

    /**
     * Fields of one language of a directory: the base fields, or the files that translate
     * them (section 27.5).
     *
     * @return array<string, FieldFile>
     */
    private static function fields(ContentDirectory $directory, ?string $lang): array
    {
        return $lang === null ? $directory->fields : ($directory->translations[$lang] ?? []);
    }

    private function builtin(string $name, FieldScope $scope): ?string
    {
        if ($name === 'now') {
            return $this->now;
        }

        if (str_starts_with($name, 'site.')) {
            $key = substr($name, 5);

            if ($key === 'base_path') {
                return $this->config->basePath;
            }

            if ($key === 'assets_url') {
                return $this->assetsUrl($scope);
            }

            if ($key === 'lang') {
                return $this->defaultLanguage('site.lang');
            }

            if ($key !== '' && array_key_exists($key, $this->schema->vars)) {
                return self::scalar($this->schema->vars[$key]);
            }

            throw new ForkGenException(sprintf('Undefined site variable "%s".', $name));
        }

        if (str_starts_with($name, 'dir.')) {
            return $this->directoryValue('dir', substr($name, 4), $scope->directory, $scope);
        }

        if (str_starts_with($name, 'data.')) {
            return $this->dataValue(substr($name, 5));
        }

        if (str_starts_with($name, 'page.dir.')) {
            return $this->directoryValue('page.dir', substr($name, 9), $scope->pageDirectory, $scope);
        }

        if (str_starts_with($name, 'page.')) {
            return $this->pageValue(substr($name, 5), $scope);
        }

        if (str_starts_with($name, 'item.')) {
            return $this->itemValue($name, $scope);
        }

        if (str_starts_with($name, 'env.')) {
            return $this->environment(substr($name, 4));
        }

        if (str_starts_with($name, 'block.')) {
            return $this->siteBlockValue(substr($name, 6), $scope);
        }

        return null;
    }

    /**
     * "data.<path>": a data file of section 37 rendered by the rules of its format. The
     * directory is read once per build by Data::load(), which also normalizes the text and
     * calls the "field_text" hook (section 36.4); here the result is rendered once per file
     * and cached like a field document. Without "data_dir" there is nothing to print, and a
     * name the directory does not hold is an error with the known names.
     */
    private function dataValue(string $key): string
    {
        $name = 'data.' . $key;

        if ($this->config->dataDir === null) {
            throw new ForkGenException(sprintf(
                'Built-in value "%s" requires "data_dir" in the config.',
                $name,
            ));
        }

        $entry = $this->data?->entry($key);

        if ($entry === null) {
            $known = $this->data?->entries() ?? [];

            throw new ForkGenException($known === []
                ? sprintf('Undefined data value "%s" (data_dir holds no data files).', $name)
                : sprintf(
                    'Undefined data value "%s" (known: %s).',
                    $name,
                    implode(', ', array_map(
                        static fn(string $dataName): string => 'data.' . $dataName,
                        array_keys($known),
                    )),
                ));
        }

        if (!isset($this->documents[$entry['file']])) {
            $this->documents[$entry['file']] = $this->render($entry['format'], $entry['text'], $entry['display']);
        }

        return $this->documents[$entry['file']]['html'];
    }

    /**
     * "block.<name>": HTML of the site block already rendered for the page (docs/spec.md,
     * section 32), as the scope carries it. A block that is defined in routes.yaml but not
     * rendered yet is a reference to itself or to a block below it in the map: site blocks
     * render in source order and see only the blocks above them.
     */
    private function siteBlockValue(string $key, FieldScope $scope): string
    {
        if (isset($scope->blocks[$key])) {
            return $scope->blocks[$key];
        }

        if (isset($this->schema->blocks[$key])) {
            throw new ForkGenException(sprintf(
                'Site block "%s" is not available here: a site block sees only the ones defined above it.',
                $key,
            ));
        }

        $known = array_map(
            static fn(string $name): string => 'block.' . $name,
            array_keys($this->schema->blocks),
        );

        throw new ForkGenException($known === []
            ? sprintf('Undefined site block "block.%s" (routes.yaml defines no site blocks).', $key)
            : sprintf('Undefined site block "block.%s" (known: %s).', $key, implode(', ', $known)));
    }

    /**
     * "dir.*" and "page.dir.*": name, path, url and mtime of a directory, the number of its
     * direct subdirectories for "count" (section 8), and "value" only of a virtual directory,
     * which a collection generates per value (section 26.6). A virtual value directory
     * answers "count" with the number of records of its value, an ordinary one with the
     * subdirectories of its own language (a mirror counts only the subdirectories that have
     * a version, a service directory is not counted). On a real directory "value" falls
     * through to the message with the available names: a directory cannot know which
     * collection it is supposed to be.
     */
    private function directoryValue(string $prefix, string $key, ContentDirectory $directory, FieldScope $scope): string
    {
        return match ($key) {
            'name' => $directory->name(),
            'path' => $directory->path(),
            'url' => $this->urls->directory($directory->url(), $scope->pageUrl()),
            'mtime' => $directory->mtime(),
            'value' => $directory->value ?? $this->undefinedDirectoryValue($prefix, $key),
            'count' => (string) ($directory->count ?? count($directory->children)),
            default => $this->undefinedDirectoryValue($prefix, $key),
        };
    }

    private function undefinedDirectoryValue(string $prefix, string $key): never
    {
        throw new ForkGenException(sprintf(
            'Undefined built-in value "%s.%s" (known: %s.name, %s.path, %s.url, %s.mtime).',
            $prefix,
            $key,
            $prefix,
            $prefix,
            $prefix,
            $prefix,
        ));
    }

    /**
     * "site.assets_url": the assets directory of section 10.3 as a link, so a template
     * never hardcodes "/static/" (sections 22.1 and 22.4). The name is a config value, the
     * base is the one of the page, so relative and file builds stay portable; without
     * "assets_dir" there is nothing to point at, and a silent empty string would give a
     * broken link instead of a diagnostic.
     */
    private function assetsUrl(FieldScope $scope): string
    {
        $name = $this->config->assetsUrlName();

        if ($name === null) {
            throw new ForkGenException(
                'Built-in value "site.assets_url" requires "assets_dir" in the config.',
            );
        }

        return $this->urls->base($scope->pageUrl()) . $name . '/';
    }

    /**
     * "page.base", "page.index", "page.url", "page.value", "page.lang",
     * "page.lang_prefix" and "page.alternate.<code>" exist on every page: they are the origin
     * of the link form of section 22.4, the canonical URL of section 24.2, the value of a
     * collection page (section 26.6), the language of the page, the URL prefix of that
     * language (section 27.7) and the URLs of its other versions (section 27.9).
     * "page.number", "page.total", "page.prev_url" and "page.next_url" exist only on
     * a paginated route (section 19.1); the URLs are canonical in the model and converted
     * here, so "file" style page links carry "index.html" and stay empty on the first and
     * the last page.
     */
    private function pageValue(string $key, FieldScope $scope): string
    {
        $pageUrl = $scope->pageUrl();

        if ($key === 'base') {
            return $this->urls->base($pageUrl);
        }

        if ($key === 'index') {
            return $this->urls->index();
        }

        if ($key === 'url') {
            return CanonicalUrl::of(
                CanonicalUrl::base($this->schema->vars, 'Built-in value "page.url"'),
                $this->config->basePath,
                $pageUrl,
            );
        }

        if ($key === 'lang') {
            $lang = $scope->page?->lang;

            if ($lang === null) {
                $lang = $scope->lang();
            }

            return $lang ?? $this->defaultLanguage('page.lang');
        }

        if ($key === 'lang_prefix') {
            // URL prefix of the page language: "" on the default language (and without
            // "languages"), "<lang>/" on a version. It is a raw path segment for
            // "{{ page.base }}{{ page.lang_prefix }}about/", so it is never converted by
            // "url_style" (section 27.7). The "|links" filter takes the same prefix for the
            // same reason (section 30.3, step 6).
            return $this->langPrefix($scope);
        }

        if ($key === 'alternate' || str_starts_with($key, 'alternate.')) {
            return $this->alternate($key, $scope, $pageUrl);
        }

        if ($key === 'value') {
            $value = $scope->page?->value;

            if ($value === null) {
                throw new ForkGenException(
                    'Built-in value "page.value" is available only on a collection page.',
                );
            }

            return $value;
        }

        $pagination = $scope->pagination;

        if ($pagination === null) {
            throw new ForkGenException(sprintf(
                'Built-in value "page.%s" is available only on a paginated route.',
                $key,
            ));
        }

        return match ($key) {
            'number' => (string) $pagination->number,
            'total' => (string) $pagination->total,
            'prev_url' => $this->urls->link($pagination->prevUrl(), $pageUrl),
            'next_url' => $this->urls->link($pagination->nextUrl(), $pageUrl),
            default => throw new ForkGenException(sprintf(
                'Undefined built-in value "page.%s" (known: page.number, page.total, page.prev_url, page.next_url, page.base, page.index, page.url, page.lang, page.lang_prefix, page.alternate.<code>).',
                $key,
            )),
        };
    }

    /**
     * URL prefix of the language of a page: "" on the default language (and without
     * "languages"), "<lang>/" on a version (section 27.7). A language version of the site
     * keeps its pages under the prefix, so both "page.lang_prefix" and the link form of
     * "|links" prepend it as a raw path segment, never converted by "url_style".
     */
    private function langPrefix(FieldScope $scope): string
    {
        $lang = $scope->page?->lang;

        if ($lang === null) {
            $lang = $scope->lang();
        }

        return $lang === null ? '' : $lang . '/';
    }

    /**
     * "page.alternate.<code>": the link-form URL of the same page in another language
     * (section 27.9). A page without a version in that language answers with an empty
     * string, so a switcher renders no link instead of a broken one; the page of that
     * language itself answers with its own URL, so the switcher can mark it as current.
     * The set of codes is the closed set of "languages": a code that is not configured is
     * an error with the known codes, not a silent empty string.
     */
    private function alternate(string $key, FieldScope $scope, string $pageUrl): string
    {
        $languages = $this->config->languages;

        if ($languages === []) {
            throw new ForkGenException(
                'Built-in value "page.alternate" requires "languages" in the config.',
            );
        }

        $known = implode(', ', array_map(
            static fn(string $code): string => 'page.alternate.' . $code,
            $languages,
        ));

        $language = $key === 'alternate' ? '' : substr($key, strlen('alternate.'));

        if ($language === '') {
            throw new ForkGenException(sprintf(
                'Built-in value "page.alternate" requires a language (known: %s).',
                $known,
            ));
        }

        if (!in_array($language, $languages, true)) {
            throw new ForkGenException(sprintf(
                'Undefined built-in value "page.alternate.%s" (known: %s).',
                $language,
                $known,
            ));
        }

        $url = $scope->page?->alternates[$language] ?? '';

        return $url === '' ? '' : $this->urls->link($url, $pageUrl);
    }

    /**
     * Code of the default language for "site.lang" and "page.lang": without "languages"
     * there is no language to name, and an empty string would be a broken "lang"
     * attribute instead of a diagnostic (section 27.7).
     */
    private function defaultLanguage(string $builtin): string
    {
        $language = $this->config->defaultLanguage();

        if ($language === null) {
            throw new ForkGenException(sprintf(
                'Built-in value "%s" requires "languages" in the config.',
                $builtin,
            ));
        }

        return $language;
    }

    private function itemValue(string $name, FieldScope $scope): string
    {
        if (!$scope->inRepeater()) {
            throw new ForkGenException(sprintf(
                'Built-in value "%s" is available only inside a repeater.',
                $name,
            ));
        }

        return match (substr($name, 5)) {
            'index' => (string) $scope->itemIndex,
            'first' => $scope->itemIndex === 1 ? 'true' : 'false',
            'last' => $scope->itemIndex === $scope->itemCount ? 'true' : 'false',
            default => throw new ForkGenException(sprintf(
                'Undefined built-in value "%s" (known: item.index, item.first, item.last).',
                $name,
            )),
        };
    }

    private function environment(string $variable): string
    {
        if ($variable === '') {
            throw new ForkGenException('Built-in value "env." requires a variable name (known: env.<NAME> from the config allowlist).');
        }

        if (!in_array($variable, $this->config->env, true)) {
            throw new ForkGenException(sprintf(
                'Environment variable "%s" is not in the "env" allowlist of the site config.',
                $variable,
            ));
        }

        $value = getenv($variable);

        if ($value === false || $value === '') {
            throw new ForkGenException(sprintf('Environment variable "%s" is not set.', $variable));
        }

        return $value;
    }

    /**
     * Field file of a name in a scope, or null when the name is a built-in value or has no
     * field file (a fenced div or an unknown name). The text forms of an image field ask
     * here before they call html(), which builds the tag (section 33).
     */
    private function fieldOf(string $name, FieldScope $scope): ?FieldFile
    {
        return self::isBuiltin($name) ? null : self::field($scope->directory, $name, $scope->lang());
    }

    /**
     * HTML of an image field (docs/spec.md, section 33): the tag with the size of the file
     * itself, so the browser reserves the place before the picture loads and the page does
     * not jump. The attributes are written in a fixed order: "src", "width", "height",
     * "alt", "loading", "decoding". "loading" and "decoding" are "lazy" and "async": a
     * picture field is usually below the first screen, and async decoding does not delay the
     * first paint; a hero picture that must load eagerly is written by hand with
     * "{{ cover|text }}".
     *
     * "alt" is the description of the field "<name>-alt" or "alt" of the same directory
     * (see alt()), an empty string when the directory has neither: the generator invents no
     * descriptions, and an empty "alt" is a decorative image. The URL is converted from the
     * page address, like "dir.url", so "url_style", "base_path" and a language version
     * behave the same way.
     */
    private function image(FieldFile $field, FieldScope $scope): string
    {
        [$width, $height] = $this->size($field);

        return sprintf(
            '<img src="%s" width="%d" height="%d" alt="%s" loading="lazy" decoding="async">',
            self::escape($this->imageUrl($field, $scope)),
            $width,
            $height,
            $this->alt($field, $scope),
        );
    }

    /**
     * Description of an image field for the "alt" attribute (docs/spec.md, section 33.3):
     * the text field "<name>-alt", otherwise the text field "alt", otherwise an empty
     * string. Each name is looked up like a placeholder of the scope (sections 6.2 and
     * 27.6): the translation of the scope language, the base file, then a fenced div of that
     * name. A text field is "md", "html" or "txt": an image field of the same name
     * ("cover-alt.jpg") is a field of its own and is never a description.
     *
     * The pair "cover-alt" and "alt" covers both cases: one directory with "cover.jpg" and
     * "thumb.jpg" shares the description of "alt.md", while two pictures with different
     * descriptions keep "cover-alt.md" and "hero-alt.md". The value is plain text: tags are
     * stripped, entities decoded, runs of whitespace and line breaks become one space, and
     * the result is escaped for the attribute.
     */
    private function alt(FieldFile $field, FieldScope $scope): string
    {
        $directory = $scope->directory;
        $lang = $scope->lang();
        /** @var array<string, string>|null $divs parsed only when no text field names the description */
        $divs = null;

        foreach ([$field->name . '-alt', 'alt'] as $name) {
            $candidate = $lang === null ? null : $directory->translation($name, $lang);
            $candidate ??= $directory->field($name);

            if ($candidate !== null && !$candidate->isImage()) {
                return self::altValue($this->document($candidate)['html']);
            }

            if ($candidate !== null) {
                continue;
            }

            $divs ??= $this->divValues($directory, $lang);

            if (isset($divs[$name])) {
                return self::altValue($divs[$name]);
            }
        }

        return '';
    }

    /**
     * Plain text of a description for the "alt" attribute: whitespace runs (spaces, tabs,
     * line breaks) become one space, the ends are trimmed and the result is escaped with the
     * entities of FieldResolver::escape(), so quotes and angle brackets cannot leave the
     * attribute.
     */
    private static function altValue(string $html): string
    {
        $text = self::unplain($html);
        $collapsed = preg_replace('/\s+/u', ' ', $text);

        return self::escape(trim($collapsed ?? $text));
    }

    /**
     * URL of an image field: the directory of the scope (the block directory, which may be a
     * repeater item) and the file name, converted from the page address — never with
     * "index.html", which a file URL does not need in the "file" style (section 22.5). The
     * file is copied to the output under the same path, next to the page (section 10.2).
     */
    private function imageUrl(FieldFile $field, FieldScope $scope): string
    {
        return $this->urls->directory($scope->directory->url() . basename($field->file), $scope->pageUrl());
    }

    /**
     * Width and height of an image field as the file itself stores them (getimagesize()
     * needs no extension and no GD). A file that is not a readable image fails only the page
     * whose template prints it: whether an image field is used is known to the template, not
     * to the tree (section 33.4), so a broken picture in a directory no template reads is not
     * an error of the build.
     *
     * @return array{int, int}
     */
    private function size(FieldFile $field): array
    {
        if (!array_key_exists($field->file, $this->images)) {
            $size = @getimagesize($field->file);

            $this->images[$field->file] = $size === false || $size[0] <= 0 || $size[1] <= 0
                ? null
                : [(int) $size[0], (int) $size[1]];
        }

        $size = $this->images[$field->file];

        if ($size === null) {
            throw new ForkGenException(sprintf(
                'Image "%s" is not a readable image file.',
                $this->displayFile($field->file),
            ));
        }

        return $size;
    }

    /**
     * @return array{html: string, divs: list<array{name: string, html: string}>}
     */
    private function document(FieldFile $field): array
    {
        if (isset($this->documents[$field->file])) {
            return $this->documents[$field->file];
        }

        $contents = file_get_contents($field->file);

        if ($contents === false) {
            throw new ForkGenException(sprintf('Cannot read field "%s".', $field->file));
        }

        $display = $this->displayFile($field->file);
        $text = $this->hooks->fieldText(new FieldText(
            $field->name,
            $display,
            $field->format,
            $field->lang,
            Markdown::normalize($contents),
        ));

        return $this->documents[$field->file] = $this->render($field->format, $text, $display);
    }

    /**
     * HTML of a text in one of the formats of section 6.3: Markdown rendered with the fenced
     * divs of section 6.4, ".html" kept as it is, ".txt" split into paragraphs. Shared by the
     * fields and the data files of section 37: a data file renders by the same rules.
     *
     * @return array{html: string, divs: list<array{name: string, html: string}>}
     */
    private function render(string $format, string $text, string $file): array
    {
        return match ($format) {
            FieldFile::FORMAT_MARKDOWN => $this->markdown->render($text, $file),
            FieldFile::FORMAT_HTML => ['html' => $text, 'divs' => []],
            default => ['html' => self::paragraphs($text), 'divs' => []],
        };
    }

    /**
     * Divs of one language of a directory, keyed by name. A broken div, a reserved name and
     * a collision are already rejected by the validation phase
     * (SiteTreeLoader::validateFencedDivs()); the checks below stay as a guard for resolvers
     * built without a validated tree.
     *
     * The base divs come first, then the translated ones: a translated div shadows a base
     * div of the same name, and a collision is only an error inside one language (section
     * 27.6).
     *
     * @return array<string, string>
     */
    private function divValues(ContentDirectory $directory, ?string $lang = null): array
    {
        $key = $directory->source . "\0" . ($lang ?? '');

        if (isset($this->divs[$key])) {
            return $this->divs[$key];
        }

        $divs = [];
        $base = $directory->fields;

        foreach ($lang === null ? [null] : [null, $lang] as $current) {
            $fields = self::fields($directory, $current);
            $names = [];

            foreach ($fields as $field) {
                if (!$field->isMarkdown()) {
                    continue;
                }

                foreach ($this->document($field)['divs'] as $div) {
                    if (FieldNames::isReserved($div['name'])) {
                        throw new ForkGenException(sprintf(
                            'Field name "%s" is reserved in "%s".',
                            $div['name'],
                            $this->displayDirectory($directory),
                        ));
                    }

                    if (isset($base[$div['name']]) || isset($fields[$div['name']]) || isset($names[$div['name']])) {
                        throw new ForkGenException(sprintf(
                            'Duplicate field "%s" in "%s".',
                            $div['name'],
                            $this->displayDirectory($directory),
                        ));
                    }

                    $names[$div['name']] = true;
                    $divs[$div['name']] = $div['html'];
                }
            }
        }

        return $this->divs[$key] = $divs;
    }

    /**
     * Names of a template may use in this scope, in report order: fields — base and
     * translated — and fenced divs sorted, then the built-in groups available here.
     *
     * @return list<string>
     */
    public function known(FieldScope $scope): array
    {
        $lang = $scope->lang();
        $known = array_keys(self::fields($scope->directory, $lang) + $scope->directory->fields);

        foreach ($this->divValues($scope->directory, $lang) as $name => $html) {
            $known[] = $name;
        }

        $known = array_values(array_unique($known));
        sort($known);

        $known[] = 'dir.*';

        if ($scope->pageDirectory->source !== $scope->directory->source) {
            $known[] = 'page.dir.*';
        }

        if ($this->schema->vars !== []) {
            $known[] = 'site.*';
        }

        if ($this->config->languages !== []) {
            $known[] = 'site.lang';
        }

        if ($this->config->env !== []) {
            $known[] = 'env.*';
        }

        if ($this->schema->blocks !== []) {
            $known[] = 'block.*';
        }

        if ($this->config->dataDir !== null) {
            $known[] = 'data.*';
        }

        $known[] = 'now';

        if ($scope->inRepeater()) {
            $known[] = 'item.*';
        }

        // "page.base" and "page.index" exist on every page, the pagination values on a
        // paginated route only (sections 8 and 22.4), the alternates where there are
        // languages (section 27.9).
        $known[] = 'page.*';

        return $known;
    }

    /**
     * Directory as diagnostics show it, relative to the parent of the content root:
     * "content/blog/bye".
     */
    public function displayDirectory(ContentDirectory $directory): string
    {
        $base = basename($this->config->contentDir);

        return $directory->relative === '' ? $base : $base . '/' . $directory->relative;
    }

    /**
     * Field file as diagnostics show it: "content/blog/bye/body.md".
     */
    public function displayFile(string $file): string
    {
        $content = rtrim(str_replace('\\', '/', $this->config->contentDir), '/');
        $normalized = str_replace('\\', '/', $file);
        $relative = str_starts_with($normalized, $content . '/')
            ? substr($normalized, strlen($content) + 1)
            : $normalized;

        return basename($content) . '/' . $relative;
    }

    private static function paragraphs(string $text): string
    {
        $paragraphs = preg_split('/\n[ \t]*\n/u', trim($text));

        if ($paragraphs === false) {
            return '';
        }

        $html = [];

        foreach ($paragraphs as $paragraph) {
            $paragraph = trim($paragraph);

            if ($paragraph === '') {
                continue;
            }

            $html[] = '<p>' . htmlspecialchars($paragraph, ENT_COMPAT | ENT_SUBSTITUTE, 'UTF-8') . '</p>';
        }

        return implode("\n", $html);
    }

    private static function unplain(string $html): string
    {
        return trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    private static function scalar(string|int|float|bool $value): string
    {
        return is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
    }
}
