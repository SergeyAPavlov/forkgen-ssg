<?php

declare(strict_types=1);

namespace ForkGen\Render;

use ForkGen\Content\Page;
use ForkGen\Schema\Route;

/**
 * Renders a page as a flat concatenation of its blocks (docs/spec.md, section 5.6):
 * nothing is inserted between blocks, the document markup comes from the block
 * templates and fields themselves.
 *
 * The block number of a failure is its 1-based position in the route, so the report can
 * point at the broken block (section 12.2).
 */
final class PageRenderer
{
    public function __construct(private readonly BlockRenderer $blocks)
    {
    }

    public function render(Route $route, Page $page): string
    {
        $html = '';

        foreach ($route->blocks as $position => $block) {
            $html .= $this->blocks->render($route, $block, $page, $position + 1);
        }

        return $html;
    }
}
