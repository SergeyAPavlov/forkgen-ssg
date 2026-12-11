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
}
