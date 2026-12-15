<?php

declare(strict_types=1);

namespace ForkGen\Render;

use ForkGen\Config\SiteConfig;
use ForkGen\Content\FieldResolver;
use ForkGen\Content\FieldScope;
use ForkGen\Exceptions\ForkGenException;
use ForkGen\Log\Logger;
use SergeyAPavlov\PhpForkJoin\ForkJoin;
use SergeyAPavlov\PhpForkJoin\Repository\InMemoryResultRepository;
use SergeyAPavlov\PhpForkJoin\Result\ForkKey;

/**
 * Renders the text templates of block definitions (docs/spec.md, section 7).
 *
 * A template is a plain ".html" file with placeholders: "{{ name }}" inserts a value as
 * HTML, "{{ name|text }}" inserts plain text for attributes, "{{ name|links }}" inserts the
 * values of a value field as links to their collection pages (section 30); a field of an
 * image format is the exception in both forms: "{{ cover }}" is the "img" tag with the size
 * of the file and "{{ cover|text }}" is its URL (section 33). The escaped brace "\{{" of section 7.2
 * is a backslash before the braces: it prints them instead of a placeholder. PHP is never
 * executed: everything except placeholders is copied byte for byte.
 *
 * The directive "{{ include "partials/x" }}" renders another template in a child fork in
 * the context of the current page (section 19.2). Includes may nest 16 levels deep; deeper
 * chains and cycles fail the page with the same error.
 *
 * The set of names is closed, so a placeholder that is neither a built-in value nor a
 * field of the scope fails with the list of available names instead of rendering "".
 */
final class TemplateRenderer
{
    /**
     * Nested includes allowed by section 19.2: the 17th level fails the page.
     */
    public const MAX_INCLUDE_DEPTH = 16;

    /**
     * @var array<string, list<array{name: string|null, include: string|null, filter: string, text: string}>>
     */
    private array $templates = [];

    private readonly ForkJoin $forks;

    public function __construct(
        private readonly SiteConfig $config,
        private readonly FieldResolver $resolver,
        ?ForkJoin $forks = null,
        private readonly ?Logger $logger = null,
    ) {
        $this->forks = $forks ?? new ForkJoin(new InMemoryResultRepository());
    }

    /**
     * Absolute path of a template: "post-item" becomes "<templates_dir>/post-item.html".
     */
    public function file(string $template): string
    {
        return $this->config->templateFile($template);
    }

    /**
     * Template name as diagnostics show it: "templates/post-item.html".
     */
    public function display(string $template): string
    {
        return basename($this->config->templatesDir) . '/' . $template . '.html';
    }

    /**
     * Renders a template in the given scope. Values in $extra shadow fields: a wrapper
     * template gets "items" and "count", an empty list gets "count" (section 7.3).
     *
     * $fork is the fork of the page, so includes become its children; without one the
     * renderer starts its own root (section 19.2).
     *
     * @param array<string, string> $extra
     */
    public function render(string $template, FieldScope $scope, array $extra = [], ?ForkKey $fork = null): string
    {
        return $this->renderTemplate($template, $scope, $extra, $fork ?? ForkKey::root(), [$template], 0);
    }

    /**
     * @param array<string, string> $extra
     * @param list<string>          $chain block template and the includes above $template
     */
    private function renderTemplate(
        string $template,
        FieldScope $scope,
        array $extra,
        ForkKey $fork,
        array $chain,
        int $depth,
    ): string {
        $file = $this->file($template);

        if (!self::isTemplateName($template) || !is_file($file)) {
            throw new ForkGenException(sprintf(
                'Template "%s" was not found in "%s".',
                $template,
                $this->config->templatesDir,
            ));
        }

        $source = $this->display($template);
        $html = '';

        foreach ($this->parse($file, $source) as $segment) {
            if ($segment['name'] !== null) {
                $html .= $this->value($segment['name'], $segment['filter'], $scope, $extra, $source);
            } elseif ($segment['include'] !== null) {
                $html .= $this->include($segment['include'], $template, $scope, $fork, $chain, $depth);
            } else {
                $html .= $segment['text'];
            }
        }

        return $html;
    }

    /**
     * Renders an include in its own child fork (section 19.2). The partial sees the page
     * context: page fields, dir.*, page.dir.*, site.*, env.* and the pagination page, but
     * no repeater item — an include has no fields of its own.
     *
     * @param string       $template template that contains the include
     * @param list<string> $chain    block template and the includes above this one
     */
    private function include(
        string $name,
        string $template,
        FieldScope $scope,
        ForkKey $fork,
        array $chain,
        int $depth,
    ): string {
        if ($depth >= self::MAX_INCLUDE_DEPTH) {
            throw new IncludeRenderException($chain, sprintf(
                'Include depth exceeded (%d) at "%s".',
                self::MAX_INCLUDE_DEPTH,
                $template,
            ));
        }

        $chain[] = $name;
        $child = $this->childKey($fork, $name);

        $this->logger?->debug(sprintf('include "%s" (%s)', $name, implode(' → ', $chain)));

        $result = $this->forks->fork(
            fn(): string => $this->renderTemplate($name, self::includeScope($scope), [], $child, $chain, $depth + 1),
            $child->id,
            $fork,
        )->result();

        if ($result->isSuccess()) {
            return (string) $result->value;
        }

        $error = $result->error;

        if ($error instanceof IncludeRenderException) {
            throw $error;
        }

        throw new IncludeRenderException($chain, $error?->getMessage() ?? sprintf(
            'Include "%s" failed without an error.',
            $name,
        ));
    }

    /**
     * Child fork of the current template: "partials/site-nav" becomes "partials-site-nav".
     * A repeated include of the same partial gets "-2", "-3", so every render is its own
     * fork and forkCount counts the work.
     */
    private function childKey(ForkKey $parent, string $name): ForkKey
    {
        $id = self::forkId($name);
        $key = $parent->child($id);
        $suffix = 1;

        while ($this->forks->repository()->has($key)) {
            $suffix++;
            $key = $parent->child($id . '-' . $suffix);
        }

        return $key;
    }

    private static function forkId(string $name): string
    {
        $id = trim((string) preg_replace('#[/\s]+#u', '-', $name));

        return $id === '' ? 'include' : $id;
    }

    /**
     * The include scope: the page directory resolves both fields and dir.*, and the
     * repeater item is dropped (section 19.2). The page stays the same, so "page.value"
     * keeps working inside a partial (section 26.6).
     */
    private static function includeScope(FieldScope $scope): FieldScope
    {
        return new FieldScope(
            $scope->pageDirectory,
            $scope->pageDirectory,
            null,
            null,
            $scope->pagination,
            $scope->pageUrl,
            $scope->page,
            blocks: $scope->blocks,
        );
    }

    /**
     * Names must stay inside the templates directory: no backslashes, no ".." and no
     * hidden segments (section 11).
     */
    private static function isTemplateName(string $name): bool
    {
        if ($name === '' || str_starts_with($name, '/') || str_contains($name, '\\') || str_contains($name, '..')) {
            return false;
        }

        foreach (explode('/', $name) as $segment) {
            if ($segment === '' || str_starts_with($segment, '.')) {
                return false;
            }
        }

        return true;
    }

    /**
     * Splits a template into literal text, placeholders and includes once per build.
     *
     * @return list<array{name: string|null, include: string|null, filter: string, text: string}>
     */
    private function parse(string $file, string $source): array
    {
        if (isset($this->templates[$file])) {
            return $this->templates[$file];
        }

        $template = file_get_contents($file);

        if ($template === false) {
            throw new ForkGenException(sprintf('Cannot read template "%s".', $source));
        }

        $segments = [];
        $text = '';
        $offset = 0;
        $length = strlen($template);

        while ($offset < $length) {
            $position = strpos($template, '{{', $offset);

            if ($position === false) {
                $text .= substr($template, $offset);

                break;
            }

            if ($position > $offset && $template[$position - 1] === '\\') {
                $text .= substr($template, $offset, $position - $offset - 1) . '{{';
                $offset = $position + 2;

                continue;
            }

            $text .= substr($template, $offset, $position - $offset);

            $end = strpos($template, '}}', $position + 2);

            if ($end === false) {
                throw new ForkGenException(sprintf('Unclosed placeholder in "%s".', $source));
            }

            if ($text !== '') {
                $segments[] = ['name' => null, 'include' => null, 'filter' => TemplateScanner::FILTER_NONE, 'text' => $text];
                $text = '';
            }

            [$name, $include, $filter] = $this->placeholder(substr($template, $position + 2, $end - $position - 2), $source);
            $segments[] = ['name' => $name, 'include' => $include, 'filter' => $filter, 'text' => ''];
            $offset = $end + 2;
        }

        if ($text !== '') {
            $segments[] = ['name' => null, 'include' => null, 'filter' => TemplateScanner::FILTER_NONE, 'text' => $text];
        }

        return $this->templates[$file] = $segments;
    }

    /**
     * Parses the body between "{{" and "}}": an include, a name, or a name with one of the
     * filters, "|text" or "|links" (sections 7.2 and 30.2). The include directive takes no
     * filters and no arguments (section 19.2); "include" is therefore reserved and a
     * misspelled directive is an error rather than a field named "include".
     *
     * The rules live in TemplateScanner::parsePlaceholder(), so the mockup check of section
     * 29.7 reports a broken placeholder exactly like the renderer.
     *
     * @return array{0: string|null, 1: string|null, 2: string} name, include name and the
     *         filter (TemplateScanner::FILTER_NONE, FILTER_TEXT or FILTER_LINKS)
     */
    private function placeholder(string $raw, string $source): array
    {
        $placeholder = TemplateScanner::parsePlaceholder($raw);

        if ($placeholder === null) {
            throw self::invalid($raw, $source);
        }

        return $placeholder;
    }

    private static function invalid(string $raw, string $source): ForkGenException
    {
        return new ForkGenException(sprintf('Invalid placeholder "{{%s}}" in "%s".', $raw, $source));
    }

    /**
     * Dispatches a placeholder by its filter (sections 7.2 and 30.2): no filter is HTML,
     * "|text" plain text, "|links" the values of a value field as links.
     *
     * @param array<string, string> $extra
     */
    private function value(string $name, string $filter, FieldScope $scope, array $extra, string $source): string
    {
        if (array_key_exists($name, $extra)) {
            // "items" and "count" of a wrapper are ready HTML without a field file or a
            // collection of their own: "|text" strips their tags, "|links" refuses them like
            // a built-in value (section 30.5).
            if ($filter === TemplateScanner::FILTER_LINKS) {
                throw new ForkGenException(sprintf(
                    'The filter "links" is not available for built-in value "%s".',
                    $name,
                ));
            }

            return $filter === TemplateScanner::FILTER_NONE ? $extra[$name] : FieldResolver::plain($extra[$name]);
        }

        if (!$this->resolver->has($name, $scope)) {
            $known = $this->resolver->known($scope);
            $added = array_keys($extra);
            sort($added);

            throw new ForkGenException(sprintf(
                'Unknown placeholder "%s" in "%s" (known: %s).',
                $name,
                $source,
                implode(', ', [...$known, ...$added]),
            ));
        }

        return match ($filter) {
            TemplateScanner::FILTER_TEXT => $this->resolver->text($name, $scope),
            TemplateScanner::FILTER_LINKS => $this->resolver->links($name, $scope),
            default => $this->resolver->html($name, $scope),
        };
    }
}
