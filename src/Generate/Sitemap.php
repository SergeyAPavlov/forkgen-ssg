<?php

declare(strict_types=1);

namespace ForkGen\Generate;

/**
 * "sitemap.xml" of the built site (docs/spec.md, section 24.3).
 *
 * The file is written by the generator and not by a template: repeaters are not recursive
 * (section 9.5), so a template cannot list the pages of a site, and the sitemap lists pages,
 * not a content collection. The same composition of "base_url", "base_path" and the page
 * URL feeds "page.url" (section 24.2), so HTML and sitemap can never disagree.
 *
 * "<lastmod>" is deliberately absent: it would come from the mtime of the sources, and a
 * fresh clone has the mtimes of the clone, so one tree would give a different sitemap on
 * every machine (section 24.5). Without it the file is byte-identical for identical content,
 * which is what the incremental cache and the test suite rely on.
 */
final class Sitemap
{
    public const FILE = 'sitemap.xml';

    /**
     * @param list<string> $urls absolute canonical URLs, in the page order of the model
     */
    public static function render(array $urls): string
    {
        $lines = [
            '<?xml version="1.0" encoding="UTF-8"?>',
            '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">',
        ];

        foreach ($urls as $url) {
            $lines[] = '  <url>';
            $lines[] = '    <loc>' . self::escape($url) . '</loc>';
            $lines[] = '  </url>';
        }

        $lines[] = '</urlset>';

        return implode("\n", $lines) . "\n";
    }

    /**
     * XML text of a URL: "&" of a query or a name would break the document otherwise.
     */
    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
