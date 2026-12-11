<?php

declare(strict_types=1);

namespace ForkGen\Content;

use ForkGen\Config\UrlStyle;

/**
 * Converts canonical site URLs into the form written into HTML (docs/spec.md, sections 22.1
 * and 22.4).
 *
 * The single conversion point of the generator: the model keeps "/blog/hello/" and the
 * render boundary asks for the link from the current page. Two kinds of values come out:
 * a directory URL (always with a trailing slash, never with a file name) and a page link
 * (the same plus "index.html" in the "file" style, where a directory opens a listing
 * instead of a page). "page.base" is the directory URL of the site root and "page.index"
 * the file name of the "file" style, so one template form builds a link to any page:
 * "{{ page.base }}about/{{ page.index }}".
 */
final class UrlConverter
{
    public function __construct(
        private readonly UrlStyle $style = UrlStyle::Absolute,
        private readonly string $basePath = '/',
    ) {
    }

    /**
     * Prefix from the page to the site root: "/", "/my-site/" or "../../".
     */
    public function base(string $pageUrl): string
    {
        return $this->style === UrlStyle::Absolute
            ? $this->basePath
            : self::prefix(self::depth($pageUrl));
    }

    /**
     * URL of a directory in the chosen form: "/my-site/blog/hello/", "../../blog/hello/".
     * The target stays a directory, so "{{ dir.url }}pic.png" works in every style
     * (section 22.5); a link to the page itself appends "page.index".
     */
    public function directory(string $target, string $pageUrl): string
    {
        return $target === '' ? '' : $this->base($pageUrl) . ltrim($target, '/');
    }

    /**
     * Link to a page: the directory URL plus "index.html" where a directory would open a
     * listing (sections 19.1 and 22.5). An empty target stays empty, so the pager keeps
     * its empty "href" on the first and the last page.
     */
    public function link(string $target, string $pageUrl): string
    {
        $directory = $this->directory($target, $pageUrl);

        return $directory === '' ? '' : $directory . $this->index();
    }

    /**
     * File name a page link needs in the "file" style; empty otherwise.
     */
    public function index(): string
    {
        return $this->style === UrlStyle::File ? 'index.html' : '';
    }

    /**
     * Depth of a canonical URL: "/" is 0, "/blog/" is 1, "/blog/page/2/" is 3, and a file
     * URL counts its directory only ("/404.html" is 0, "feed.xml" lives in the output root;
     * section 24.1).
     */
    private static function depth(string $url): int
    {
        $path = trim($url, '/');

        if ($path === '') {
            return 0;
        }

        $segments = explode('/', $path);

        if (!str_ends_with($url, '/')) {
            array_pop($segments);
        }

        return count($segments);
    }

    private static function prefix(int $depth): string
    {
        return $depth === 0 ? './' : str_repeat('../', $depth);
    }
}
