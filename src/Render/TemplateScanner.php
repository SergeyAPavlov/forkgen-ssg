<?php

declare(strict_types=1);

namespace ForkGen\Render;

/**
 * Finds the include directives of template sources (docs/spec.md, section 19.2).
 *
 * The renderer uses the same rules while parsing, and SchemaLoader walks every template
 * with includes() to reject an include that points at no file before the build starts.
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
     * Include names of a template source in order of appearance.
     *
     * @return list<string>
     */
    public static function includes(string $source): array
    {
        $names = [];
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

            $name = self::includeName(substr($source, $position + 2, $end - $position - 2));

            if ($name !== null) {
                $names[] = $name;
            }

            $offset = $end + 2;
        }

        return $names;
    }
}
