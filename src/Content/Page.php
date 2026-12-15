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
 * generated directory of the same path) and a language version ("/en/blog/hello/"
 * renders the mirror "en/blog/hello", section 27.5). "routePath" is the path a route
 * matched: the model path without the language prefix, so a language version matches the
 * route of the directory it mirrors.
 *
 * "alternates" maps a language code to the URL of the version of the same page: the tree
 * loader fills it once every page is known (section 27.9). Every configured code has an
 * entry, an empty string where the page has no version in that language.
 */
final class Page
{
    /**
     * Directory whose fields the page renders: the page directory itself, or another one
     * for a page built from a collection or from a translation (section 26.1).
     */
    public readonly string $data;

    /** @var array<string, string> language code => URL of the same page in that language */
    public array $alternates = [];

    /**
     * Site blocks of the per-page render: name => rendered HTML (docs/spec.md, section 32).
     * Filled by PageRenderer before the blocks of the route are rendered, in the order of
     * the top-level "blocks" map, so "block.<name>" sees the blocks defined above it.
     *
     * @var array<string, string>
     */
    public array $blocks = [];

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
        public readonly ?string $lang = null,
        ?string $routePath = null,
    ) {
        $this->data = $data ?? $relative;
        $this->routePath = $routePath ?? $path;
    }

    private readonly string $routePath;

    /**
     * Path a route matches (section 27.5): the model path for the default language, the
     * mirrored path for a language version ("/en/blog" matches the route of "/blog").
     */
    public function routePath(): string
    {
        return $this->routePath;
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
