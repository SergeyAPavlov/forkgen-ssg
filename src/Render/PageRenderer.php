<?php

declare(strict_types=1);

namespace ForkGen\Render;

use ForkGen\Content\Page;
use ForkGen\Schema\Route;
use SergeyAPavlov\PhpForkJoin\Result\ForkKey;

/**
 * Renders a page as a flat concatenation of its blocks (docs/spec.md, section 5.6):
 * nothing is inserted between blocks, the document markup comes from the block
 * templates and fields themselves.
 *
 * The block number of a failure is its 1-based position in the route, so the report can
 * point at the broken block (section 12.2). The fork of the page is passed down, so
 * includes render as its children (section 19.2).
 */
final class PageRenderer
{
    public function __construct(private readonly BlockRenderer $blocks)
    {
    }

    public function render(Route $route, Page $page, ?ForkKey $fork = null): string
    {
        $html = '';

        foreach ($route->blocks as $position => $block) {
            $html .= $this->blocks->render($route, $block, $page, $position + 1, $fork);
        }

        return $html;
    }
}
