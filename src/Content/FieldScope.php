<?php

declare(strict_types=1);

namespace ForkGen\Content;

/**
 * What a template can see: the directory whose fields are resolved, the directory of
 * the page (page.dir.*), the position inside a repeater (item.*) and, on a paginated
 * route, the pagination page itself (page.number, page.total, ...; section 19.1).
 *
 * "pageUrl" is the URL of the page as the model knows it (section 24.1): the pagination
 * page, the directory URL, or the file name of a route with "page_file". The renderer
 * passes it in, so "page.base" and "page.url" follow the file the page is written to.
 *
 * "page" is the page being rendered, for the values that belong to the page as a whole
 * rather than to its directories: "page.value" of a collection page (section 26.6). It
 * stays null where the renderer has no page, for example while sorting a repeater.
 */
final class FieldScope
{
    public function __construct(
        public readonly ContentDirectory $directory,
        public readonly ContentDirectory $pageDirectory,
        public readonly ?int $itemIndex = null,
        public readonly ?int $itemCount = null,
        public readonly ?Pagination $pagination = null,
        public readonly ?string $pageUrl = null,
        public readonly ?Page $page = null,
    ) {
    }

    public function inRepeater(): bool
    {
        return $this->itemIndex !== null && $this->itemCount !== null;
    }

    /**
     * URL of the page being rendered: the pagination page on a paginated route, the file
     * of a "page_file" route, the page directory URL otherwise (docs/spec.md, sections
     * 22.4 and 24.1). Every block of the page — including repeater items, wrappers and
     * includes — sees the same origin, so "page.base" and the converted links agree.
     */
    public function pageUrl(): string
    {
        return $this->pageUrl ?? $this->pagination?->url() ?? $this->pageDirectory->url();
    }
}
