<?php

declare(strict_types=1);

namespace ForkGen\Content;

/**
 * A page of the site: a content directory matched by a route (docs/spec.md, section 1).
 *
 * The path is normalized like a route path ("/" for the root, no trailing slash);
 * the directory itself keeps the fields and assets that blocks render. A paginated
 * route yields several pages for one directory: they share "path" and "relative" and
 * differ by "pagination" (section 19.1).
 */
final class Page
{
    public function __construct(
        public readonly string $path,
        public readonly string $relative,
        public readonly string $source,
        public readonly ?Pagination $pagination = null,
    ) {
    }

    /**
     * URL path with a trailing slash: "/", "/about/", "/blog/page/2/".
     */
    public function url(): string
    {
        if ($this->pagination !== null) {
            return $this->pagination->url();
        }

        return $this->relative === '' ? '/' : '/' . $this->relative . '/';
    }

    /**
     * Fork key of the page: "blog/hello" becomes "blog-hello", the second page of
     * the blog becomes "blog-page-2".
     *
     * Different paths may still produce one key ("blog/hello" and "blog-hello");
     * the content tree rejects such a site instead of letting one fork overwrite another.
     */
    public function forkKey(): string
    {
        $key = preg_replace('/[^\p{L}\p{N}_.-]+/u', '-', str_replace('/', '-', $this->relativePath()));

        if ($key === null) {
            return 'page';
        }

        $key = trim($key, '-');

        return $key === '' ? 'page' : $key;
    }

    /**
     * Directory-style output: "/" becomes index.html, "/blog/hello" becomes blog/hello/index.html,
     * "/blog/page/2" becomes blog/page/2/index.html.
     */
    public function outputFile(string $outputDir): string
    {
        $relative = $this->relativePath();

        $directory = $relative === ''
            ? $outputDir
            : $outputDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);

        return $directory . DIRECTORY_SEPARATOR . 'index.html';
    }

    /**
     * Path of the page below the content root: the directory itself, or "blog/page/2"
     * for the second page of a paginated route (section 19.1).
     */
    private function relativePath(): string
    {
        return $this->pagination?->relativePath() ?? $this->relative;
    }
}
