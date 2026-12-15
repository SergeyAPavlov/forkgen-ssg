<?php

declare(strict_types=1);

namespace ForkGen\Render;

use ForkGen\Content\Page;
use ForkGen\Schema\Route;
use ForkGen\Schema\Schema;
use SergeyAPavlov\PhpForkJoin\Result\ForkKey;

/**
 * Renders a page as a flat concatenation of its blocks (docs/spec.md, section 5.6):
 * nothing is inserted between blocks, the document markup comes from the block
 * templates and fields themselves.
 *
 * The site blocks of the top-level "blocks" map (section 32) are rendered first, in the
 * order of the map, into "page.blocks": from there "block.<name>" is visible to the
 * blocks of the route and to the site blocks defined above it. A failure of a site block
 * fails its page with the same report shape as a route block.
 *
 * The block number of a failure is its 1-based position in the route, so the report can
 * point at the broken block (section 12.2). The fork of the page is passed down, so
 * includes render as its children (section 19.2).
 */
final class PageRenderer
{
    public function __construct(
        private readonly BlockRenderer $blocks,
        private readonly ?Schema $schema = null,
    ) {}

    public function render(Route $route, Page $page, ?ForkKey $fork = null): string
    {
        $number = 0;

        foreach ($this->schema->blocks ?? [] as $name => $block) {
            $number++;
            $page->blocks[$name] = $this->blocks->renderSiteBlock($block, $page, $number, $fork);
        }

        $html = '';

        foreach ($route->blocks as $position => $block) {
            $html .= $this->blocks->render($route, $block, $page, $position + 1, $fork);
        }

        return $html;
    }
}
