<?php

declare(strict_types=1);

namespace ForkGen\Content;

use ForkGen\Exceptions\ForkGenException;

/**
 * Absolute canonical URL of a page (docs/spec.md, section 24.2).
 *
 * The parts already exist: "base_url" is a var of the schema, "base_path" a config key.
 * The canonical URL is always absolute and independent of "url_style" — a canonical link
 * that followed the form of the HTML would change with the page it describes, and Google
 * treats a link on the page it points at as noise.
 *
 * The same composition feeds "page.url" and "sitemap.xml", so the two can never disagree.
 */
final class CanonicalUrl
{
    /**
     * "base_url" as the origin of canonical URLs: no trailing slash, so
     * "https://example.test/" and "https://example.test" build the same link.
     * "$requirement" names the consumer in the error: a missing or relative "base_url"
     * is a schema error, not a silent empty prefix.
     *
     * @param array<string, string|int|float|bool> $vars
     */
    public static function base(array $vars, string $requirement): string
    {
        $value = $vars['base_url'] ?? null;

        if (!is_string($value) || trim($value) === '') {
            throw new ForkGenException(sprintf('%s requires "base_url" in vars.', $requirement));
        }

        $base = rtrim(trim($value), '/');

        if (preg_match('~^https?://[^\s/]+(?:/\S*)?$~i', $base) !== 1) {
            throw new ForkGenException(sprintf(
                'Variable "base_url" must be an absolute URL (http:// or https://), "%s" given.',
                $value,
            ));
        }

        return $base;
    }

    /**
     * "<base_url><base_path><url>": the root page of the demo is
     * "https://example.test/", a post "https://example.test/blog/hello/", and the file
     * pages of section 24.1 keep their file name: "https://example.test/404.html".
     */
    public static function of(string $base, string $basePath, string $url): string
    {
        return $base . $basePath . ltrim($url, '/');
    }
}
