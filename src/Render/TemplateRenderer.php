<?php

declare(strict_types=1);

namespace ForkGen\Render;

use ForkGen\Config\SiteConfig;
use ForkGen\Content\FieldResolver;
use ForkGen\Content\FieldScope;
use ForkGen\Exceptions\ForkGenException;

/**
 * Renders the text templates of block definitions (docs/spec.md, section 7).
 *
 * A template is a plain ".html" file with placeholders: "{{ name }}" inserts a value as
 * HTML, "{{ name|text }}" inserts plain text for attributes and "\{{" is the literal
 * "{{". PHP is never executed: everything except placeholders is copied byte for byte.
 *
 * The set of names is closed, so a placeholder that is neither a built-in value nor a
 * field of the scope fails with the list of available names instead of rendering "".
 */
final class TemplateRenderer
{
    /** @var array<string, list<array{name: string|null, plain: bool, text: string}>> */
    private array $templates = [];

    public function __construct(
        private readonly SiteConfig $config,
        private readonly FieldResolver $resolver,
    ) {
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
     * @param array<string, string> $extra
     */
    public function render(string $template, FieldScope $scope, array $extra = []): string
    {
        $file = $this->file($template);

        if (!self::isTemplateName($template) || !is_file($file)) {
            throw new ForkGenException(sprintf(
                'Template "%s" was not found in "%s".',
                $template,
                $this->config->templatesDir
            ));
        }

        $source = $this->display($template);
        $html = '';

        foreach ($this->parse($file, $source) as $segment) {
            $html .= $segment['name'] === null
                ? $segment['text']
                : $this->value($segment['name'], $segment['plain'], $scope, $extra, $source);
        }

        return $html;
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
     * Splits a template into literal text and placeholders once per build.
     *
     * @return list<array{name: string|null, plain: bool, text: string}>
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
                $segments[] = ['name' => null, 'plain' => false, 'text' => $text];
                $text = '';
            }

            [$name, $plain] = $this->placeholder(substr($template, $position + 2, $end - $position - 2), $source);
            $segments[] = ['name' => $name, 'plain' => $plain, 'text' => ''];
            $offset = $end + 2;
        }

        if ($text !== '') {
            $segments[] = ['name' => null, 'plain' => false, 'text' => $text];
        }

        return $this->templates[$file] = $segments;
    }

    /**
     * Parses the body between "{{" and "}}": a name and the only allowed filter, "|text".
     *
     * @return array{0: string, 1: bool} name and whether plain text is requested
     */
    private function placeholder(string $raw, string $source): array
    {
        $parts = explode('|', trim($raw));

        if (count($parts) > 2) {
            throw self::invalid($raw, $source);
        }

        $name = trim($parts[0]);
        $plain = false;

        if (count($parts) === 2) {
            if (trim($parts[1]) !== 'text') {
                throw self::invalid($raw, $source);
            }

            $plain = true;
        }

        if (preg_match('/^\p{Ll}[\p{Ll}\p{Nd}._-]*$/u', $name) !== 1) {
            throw self::invalid($raw, $source);
        }

        return [$name, $plain];
    }

    private static function invalid(string $raw, string $source): ForkGenException
    {
        return new ForkGenException(sprintf('Invalid placeholder "{{%s}}" in "%s".', $raw, $source));
    }

    /**
     * @param array<string, string> $extra
     */
    private function value(string $name, bool $plain, FieldScope $scope, array $extra, string $source): string
    {
        if (array_key_exists($name, $extra)) {
            return $plain ? FieldResolver::plain($extra[$name]) : $extra[$name];
        }

        if (!$this->resolver->has($name, $scope)) {
            $known = $this->resolver->known($scope);
            $added = array_keys($extra);
            sort($added);

            throw new ForkGenException(sprintf(
                'Unknown placeholder "%s" in "%s" (known: %s).',
                $name,
                $source,
                implode(', ', [...$known, ...$added])
            ));
        }

        return $plain ? $this->resolver->text($name, $scope) : $this->resolver->html($name, $scope);
    }
}
