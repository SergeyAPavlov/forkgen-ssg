<?php

declare(strict_types=1);

namespace ForkGen\Content;

/**
 * A page of the site: a content directory matched by a route (docs/spec.md, section 1).
 *
 * The path is normalized like a route path ("/" for the root, no trailing slash);
 * the directory itself keeps the fields and assets that blocks render. A paginated
 * route yields several pages for one directory: they share "path" and "relative" and
 * differ by "pagination" (section 19.1). A route with "page_file" names the output file
 * of its page: the page is then served from the file, not from the directory URL
 * (section 24.1), so "url" is "/404.html" while "relative" stays "not-found".
 *
 * "relative" is the model path — URL, output file, fork key, pagination segments — and
 * "data" is the directory the page renders (section 26.1). The two differ only for a
 * page without its own content directory: a collection page ("tags/php" renders the
 * generated directory of the same path) and, later, a language version
 * ("/en/blog/hello/" renders "blog/hello").
 */
final class Page
{
    /**
     * Directory whose fields the page renders: the page directory itself, or another one
     * for a page built from a collection or from a translation (section 26.1).
     */
    public readonly string $data;

    public function __construct(
        public readonly string $path,
        public readonly string $relative,
        public readonly string $source,
        public readonly ?Pagination $pagination = null,
        public readonly ?string $pageFile = null,
        ?string $data = null,
        public readonly ?string $collection = null,
        public readonly ?string $slug = null,
        public readonly ?string $value = null,
    ) {
        $this->data = $data ?? $relative;
    }

    /**
     * URL path in the model: "/", "/about/", "/blog/page/2/", and "/404.html" for a page
     * with "page_file" (section 24.1). Directory pages keep the trailing slash, file pages
     * are files, so "$page->url() . 'pic.png'" is never built and "page.base" stays right.
     */
    public function url(): string
    {
        if ($this->pageFile !== null) {
            return '/' . $this->pageFile;
        }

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
     * Output file: a page with "page_file" goes to "<output_dir>/<page_file>"
     * (section 24.1), a directory page to "<output_dir>/<relative>/index.html":
     * "/" becomes index.html, "/blog/hello" becomes blog/hello/index.html,
     * "/blog/page/2" becomes blog/page/2/index.html.
     */
    public function outputFile(string $outputDir): string
    {
        if ($this->pageFile !== null) {
            return $outputDir . DIRECTORY_SEPARATOR . $this->pageFile;
        }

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
