<?php

declare(strict_types=1);

namespace ForkGen\Render;

/**
 * Finds the placeholders and include directives of template sources (docs/spec.md,
 * section 19.2).
 *
 * The renderer uses the same rules while parsing, SchemaLoader walks every template with
 * includes() to reject an include that points at no file before the build starts, and the
 * incremental build asks usesBuildTime() whether a page may be cached by content
 * (section 19.3).
 *
 * Scanning is deliberately lenient: placeholders that are not includes are skipped, so
 * schema validation reports missing include files and leaves the parse diagnostics of
 * section 7 to the renderer.
 */
final class TemplateScanner
{
    /**
     * Body of an include placeholder: the word "include" and a double-quoted name.
     */
    private const INCLUDE = '/^include\s+"([^"]*)"$/u';

    /**
     * True when a placeholder body starts with the include directive, so a misspelled
     * include is a parse error instead of a field lookup ("include" is reserved).
     */
    private const DIRECTIVE = '/^include(?:\s|$)/u';

    /**
     * Placeholder whose value is taken from the build moment instead of the content.
     */
    private const BUILD_TIME = '/^(?:now|dir\.mtime|page\.dir\.mtime)(?:\s*\|\s*text)?$/u';

    /**
     * Filters of a placeholder (docs/spec.md, sections 7.2 and 30.2): no filter inserts HTML,
     * "|text" plain text and "|links" the values of a value field as links to their pages.
     * There are no other filters and no arguments.
     */
    public const FILTER_NONE = '';

    public const FILTER_TEXT = 'text';

    public const FILTER_LINKS = 'links';

    /**
     * Include name of a placeholder body, or null when the body is not an include.
     * The name itself is not validated here: see isIncludeName().
     */
    public static function includeName(string $body): ?string
    {
        return preg_match(self::INCLUDE, trim($body), $matches) === 1 ? $matches[1] : null;
    }

    public static function isDirective(string $body): bool
    {
        return preg_match(self::DIRECTIVE, trim($body)) === 1;
    }

    /**
     * Parses the body between "{{" and "}}": an include, a name, or a name with one of the
     * two filters: "|text" for plain text and "|links" for the values of a value field as
     * links (docs/spec.md, sections 7.2 and 30.2). The include directive takes no filters
     * and no arguments, so "include" is reserved and a misspelled directive is an error
     * rather than a field named "include". A filter takes no arguments either: "links(tags)",
     * "links:tags" and "links|text" are all invalid placeholders.
     *
     * The renderer parses every placeholder with this method and the mockup check of
     * section 29.7 uses it without a value scope, so the two cannot disagree.
     *
     * @return array{0: string|null, 1: string|null, 2: string}|null name, include name and
     *         the filter (FILTER_NONE, FILTER_TEXT or FILTER_LINKS); null when the
     *         placeholder is invalid
     */
    public static function parsePlaceholder(string $raw): ?array
    {
        $body = trim($raw);

        if (self::isDirective($body)) {
            $include = self::includeName($body);

            return $include !== null && self::isIncludeName($include)
                ? [null, $include, self::FILTER_NONE]
                : null;
        }

        $parts = explode('|', $body);

        if (count($parts) > 2) {
            return null;
        }

        $name = trim($parts[0]);
        $filter = self::FILTER_NONE;

        if (count($parts) === 2) {
            $filter = trim($parts[1]);

            if ($filter !== self::FILTER_TEXT && $filter !== self::FILTER_LINKS) {
                return null;
            }
        }

        if (preg_match('/^[a-z][a-z0-9._-]*$/', $name) !== 1) {
            return null;
        }

        return [$name, null, $filter];
    }

    /**
     * Include names follow section 5.4: a relative name without an extension, without
     * ".." and without a leading "/". Unlike block templates, dots are rejected because
     * the extension is forbidden.
     */
    public static function isIncludeName(string $name): bool
    {
        if ($name === '' || str_starts_with($name, '/') || str_contains($name, '\\') || str_contains($name, '.')) {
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
     * Bodies of the placeholders of a template source in order of appearance.
     *
     * @return list<string>
     */
    public static function placeholders(string $source): array
    {
        $bodies = [];

        $offset = 0;
        $length = strlen($source);

        while ($offset < $length) {
            $position = strpos($source, '{{', $offset);

            if ($position === false) {
                break;
            }

            if ($position > $offset && $source[$position - 1] === '\\') {
                $offset = $position + 2;

                continue;
            }

            $end = strpos($source, '}}', $position + 2);

            if ($end === false) {
                break;
            }

            $bodies[] = substr($source, $position + 2, $end - $position - 2);

            $offset = $end + 2;
        }

        return $bodies;
    }

    /**
     * Syntax problem of the placeholders of a template source, or null when every
     * placeholder parses (docs/spec.md, sections 7.2 and 29.7). Names are not checked: they
     * depend on the content and the routes, so only the renderer can report a missing field.
     *
     * The message names the file and repeats the renderer wording, so "--check" and a build
     * of the same template speak about the defect the same way.
     */
    public static function syntaxProblem(string $source, string $file): ?string
    {
        $offset = 0;
        $length = strlen($source);

        while ($offset < $length) {
            $position = strpos($source, '{{', $offset);

            if ($position === false) {
                return null;
            }

            if ($position > $offset && $source[$position - 1] === '\\') {
                $offset = $position + 2;

                continue;
            }

            $end = strpos($source, '}}', $position + 2);

            if ($end === false) {
                return sprintf('Unclosed placeholder in "%s".', $file);
            }

            $raw = substr($source, $position + 2, $end - $position - 2);

            if (self::parsePlaceholder($raw) === null) {
                return sprintf('Invalid placeholder "{{%s}}" in "%s".', $raw, $file);
            }

            $offset = $end + 2;
        }

        return null;
    }

    /**
     * Include names of a template source in order of appearance.
     *
     * @return list<string>
     */
    public static function includes(string $source): array
    {
        $names = [];

        foreach (self::placeholders($source) as $body) {
            $name = self::includeName($body);

            if ($name !== null) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * True when a template renders a value of the build moment: `now` or a directory
     * mtime. Such a page cannot be cached by content (docs/spec.md, section 19.3).
     */
    public static function usesBuildTime(string $source): bool
    {
        foreach (self::placeholders($source) as $body) {
            if (preg_match(self::BUILD_TIME, trim($body)) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * True when a template renders the number of subdirectories of a directory: `dir.count`
     * or `page.dir.count` (docs/spec.md, sections 8 and 19.3). The incremental build adds
     * the names of the subdirectories to the material of such a page only, so adding an
     * empty subdirectory does not rebuild pages that never count them.
     */
    public static function usesDirectoryCount(string $source): bool
    {
        foreach (self::placeholders($source) as $body) {
            $placeholder = self::parsePlaceholder($body);

            if ($placeholder !== null && in_array($placeholder[0], ['dir.count', 'page.dir.count'], true)) {
                return true;
            }
        }

        return false;
    }
}
