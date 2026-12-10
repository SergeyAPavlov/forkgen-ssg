<?php

declare(strict_types=1);

namespace ForkGen\Content;

/**
 * A page of the 0.2 site: a content directory matched by a route (docs/spec.md, section 1).
 *
 * The path is normalized like a route path ("/" for the root, no trailing slash);
 * the directory itself keeps the fields and assets that blocks render.
 */
final class Page
{
    public function __construct(
        public readonly string $path,
        public readonly string $relative,
        public readonly string $source,
    ) {
    }

    /**
     * URL path with a trailing slash: "/", "/about/".
     */
    public function url(): string
    {
        return $this->relative === '' ? '/' : '/' . $this->relative . '/';
    }

    /**
     * Fork key of the page: "blog/hello" becomes "blog-hello".
     *
     * Different paths may still produce one key ("blog/hello" and "blog-hello");
     * the content tree rejects such a site instead of letting one fork overwrite another.
     */
    public function forkKey(): string
    {
        $key = preg_replace('/[^\p{L}\p{N}_.-]+/u', '-', str_replace('/', '-', $this->relative));

        if ($key === null) {
            return 'page';
        }

        $key = trim($key, '-');

        return $key === '' ? 'page' : $key;
    }

    /**
     * Directory-style output: "/" becomes index.html, "/blog/hello" becomes blog/hello/index.html.
     */
    public function outputFile(string $outputDir): string
    {
        $directory = $this->relative === ''
            ? $outputDir
            : $outputDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $this->relative);

        return $directory . DIRECTORY_SEPARATOR . 'index.html';
    }
}
