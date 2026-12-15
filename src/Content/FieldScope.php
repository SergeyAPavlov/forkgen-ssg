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
 *
 * "lang" is the language of the page being rendered (section 27.6): the fields of a
 * language version fall back to the base fields of the directory, so a block reads the
 * translation when there is one and the base field otherwise.
 *
 * "blocks" are the site blocks already rendered for the page (section 32): name => HTML of
 * the top-level "blocks" map of routes.yaml, exposed as "block.<name>".
 */
final class FieldScope
{
    /**
     * @param array<string, string> $blocks name => HTML of the site blocks already rendered
     */
    public function __construct(
        public readonly ContentDirectory $directory,
        public readonly ContentDirectory $pageDirectory,
        public readonly ?int $itemIndex = null,
        public readonly ?int $itemCount = null,
        public readonly ?Pagination $pagination = null,
        public readonly ?string $pageUrl = null,
        public readonly ?Page $page = null,
        public readonly ?string $lang = null,
        public readonly array $blocks = [],
    ) {}

    /**
     * Language the fields of this scope are rendered in (section 27.6): the language of a
     * mirror directory, otherwise the language of the page. A block may read a directory
     * that has no version of its own — a service directory a template points at — and then
     * the page decides which translations apply. Null is the default language, whose fields
     * are the base files.
     */
    public function lang(): ?string
    {
        return $this->directory->lang ?? $this->lang ?? $this->page?->lang;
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
