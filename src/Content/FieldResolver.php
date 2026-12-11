<?php

declare(strict_types=1);

namespace ForkGen\Content;

use ForkGen\Config\SiteConfig;
use ForkGen\Exceptions\ForkGenException;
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
 */
final class FieldResolver
{
    /** @var array<string, array{html: string, divs: list<array{name: string, html: string}>}> */
    private array $documents = [];

    /** @var array<string, array<string, string>> directory source => div name => html */
    private array $divs = [];

    private readonly UrlConverter $urls;

    public function __construct(
        private readonly SiteConfig $config,
        private readonly Schema $schema,
        private readonly string $now,
        private readonly Markdown $markdown = new Markdown(),
    ) {
        $this->urls = new UrlConverter($config->urlStyle, $config->basePath);
    }

    /**
     * Field value as HTML: Markdown is rendered, ".html" is kept as is, ".txt" becomes paragraphs.
     */
    public function html(string $name, FieldScope $scope): string
    {
        $builtin = $this->builtin($name, $scope);

        if ($builtin !== null) {
            return $builtin;
        }

        $this->divValues($scope->directory);

        $field = $scope->directory->field($name);

        if ($field !== null) {
            return $this->document($field)['html'];
        }

        if (isset($this->divs[$scope->directory->source][$name])) {
            return $this->divs[$scope->directory->source][$name];
        }

        throw new ForkGenException(sprintf(
            'Undefined field "%s" in "%s" (known: %s).',
            $name,
            $this->displayDirectory($scope->directory),
            implode(', ', $this->known($scope))
        ));
    }

    /**
     * Plain text of a field: tags stripped, entities decoded, "& < > \"" escaped.
     */
    public function text(string $name, FieldScope $scope): string
    {
        return self::plain($this->html($name, $scope));
    }

    /**
     * Plain text without escaping, trimmed: the value a "sort" key compares
     * (docs/spec.md, section 9.3).
     */
    public function plainText(string $name, FieldScope $scope): string
    {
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
        if ($name === 'now'
            || str_starts_with($name, 'site.')
            || str_starts_with($name, 'dir.')
            || str_starts_with($name, 'page.')
            || str_starts_with($name, 'item.')
            || str_starts_with($name, 'env.')
        ) {
            return true;
        }

        if ($scope->directory->field($name) !== null) {
            return true;
        }

        return isset($this->divValues($scope->directory)[$name]);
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

            if ($key !== '' && array_key_exists($key, $this->schema->vars)) {
                return self::scalar($this->schema->vars[$key]);
            }

            throw new ForkGenException(sprintf('Undefined site variable "%s".', $name));
        }

        if (str_starts_with($name, 'dir.')) {
            return $this->directoryValue('dir', substr($name, 4), $scope->directory, $scope);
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

        return null;
    }

    /**
     * "dir.*" and "page.dir.*": name, path, url and mtime of a directory; "value" and
     * "count" only of a virtual directory, which a collection generates per value
     * (section 26.6). On a real directory the two fall through to the message with the
     * available names: a directory cannot know which collection it is supposed to be.
     */
    private function directoryValue(string $prefix, string $key, ContentDirectory $directory, FieldScope $scope): string
    {
        return match ($key) {
            'name' => $directory->name(),
            'path' => $directory->path(),
            'url' => $this->urls->directory($directory->url(), $scope->pageUrl()),
            'mtime' => $directory->mtime(),
            'value' => $directory->value ?? $this->undefinedDirectoryValue($prefix, $key),
            'count' => $directory->count === null
                ? $this->undefinedDirectoryValue($prefix, $key)
                : (string) $directory->count,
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
            $prefix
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
                'Built-in value "site.assets_url" requires "assets_dir" in the config.'
            );
        }

        return $this->urls->base($scope->pageUrl()) . $name . '/';
    }

    /**
     * "page.base", "page.index", "page.url" and "page.value" exist on every page: they are
     * the origin of the link form of section 22.4, the canonical URL of section 24.2 and the
     * value of a collection page (section 26.6). "page.number", "page.total",
     * "page.prev_url" and "page.next_url" exist only on a paginated route (section 19.1);
     * the URLs are canonical in the model and converted here, so "file" style page links
     * carry "index.html" and stay empty on the first and the last page.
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
                $pageUrl
            );
        }

        if ($key === 'value') {
            $value = $scope->page?->value;

            if ($value === null) {
                throw new ForkGenException(
                    'Built-in value "page.value" is available only on a collection page.'
                );
            }

            return $value;
        }

        $pagination = $scope->pagination;

        if ($pagination === null) {
            throw new ForkGenException(sprintf(
                'Built-in value "page.%s" is available only on a paginated route.',
                $key
            ));
        }

        return match ($key) {
            'number' => (string) $pagination->number,
            'total' => (string) $pagination->total,
            'prev_url' => $this->urls->link($pagination->prevUrl(), $pageUrl),
            'next_url' => $this->urls->link($pagination->nextUrl(), $pageUrl),
            default => throw new ForkGenException(sprintf(
                'Undefined built-in value "page.%s" (known: page.number, page.total, page.prev_url, page.next_url, page.base, page.index, page.url).',
                $key
            )),
        };
    }

    private function itemValue(string $name, FieldScope $scope): string
    {
        if (!$scope->inRepeater()) {
            throw new ForkGenException(sprintf(
                'Built-in value "%s" is available only inside a repeater.',
                $name
            ));
        }

        return match (substr($name, 5)) {
            'index' => (string) $scope->itemIndex,
            'first' => $scope->itemIndex === 1 ? 'true' : 'false',
            'last' => $scope->itemIndex === $scope->itemCount ? 'true' : 'false',
            default => throw new ForkGenException(sprintf(
                'Undefined built-in value "%s" (known: item.index, item.first, item.last).',
                $name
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
                $variable
            ));
        }

        $value = getenv($variable);

        if ($value === false || $value === '') {
            throw new ForkGenException(sprintf('Environment variable "%s" is not set.', $variable));
        }

        return $value;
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

        $contents = Markdown::normalize($contents);

        $document = match ($field->format) {
            FieldFile::FORMAT_MARKDOWN => $this->markdown->render($contents, $this->displayFile($field->file)),
            FieldFile::FORMAT_HTML => ['html' => $contents, 'divs' => []],
            default => ['html' => self::paragraphs($contents), 'divs' => []],
        };

        return $this->documents[$field->file] = $document;
    }

    /**
     * Divs of one directory, keyed by name. A broken div, a reserved name and a collision
     * are already rejected by the validation phase (SiteTreeLoader::validateFencedDivs());
     * the checks below stay as a guard for resolvers built without a validated tree.
     *
     * @return array<string, string>
     */
    private function divValues(ContentDirectory $directory): array
    {
        if (isset($this->divs[$directory->source])) {
            return $this->divs[$directory->source];
        }

        $divs = [];

        foreach ($directory->fields as $field) {
            if (!$field->isMarkdown()) {
                continue;
            }

            foreach ($this->document($field)['divs'] as $div) {
                if (FieldNames::isReserved($div['name'])) {
                    throw new ForkGenException(sprintf(
                        'Field name "%s" is reserved in "%s".',
                        $div['name'],
                        $this->displayDirectory($directory)
                    ));
                }

                if ($directory->field($div['name']) !== null || isset($divs[$div['name']])) {
                    throw new ForkGenException(sprintf(
                        'Duplicate field "%s" in "%s".',
                        $div['name'],
                        $this->displayDirectory($directory)
                    ));
                }

                $divs[$div['name']] = $div['html'];
            }
        }

        return $this->divs[$directory->source] = $divs;
    }

    /**
     * Names a template may use in this scope, in report order: fields and fenced divs
     * sorted, then the built-in groups available here.
     *
     * @return list<string>
     */
    public function known(FieldScope $scope): array
    {
        $known = array_keys($scope->directory->fields);

        foreach ($this->divValues($scope->directory) as $name => $html) {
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

        if ($this->config->env !== []) {
            $known[] = 'env.*';
        }

        $known[] = 'now';

        if ($scope->inRepeater()) {
            $known[] = 'item.*';
        }

        // "page.base" and "page.index" exist on every page, the pagination values on a
        // paginated route only (sections 8 and 22.4).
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


