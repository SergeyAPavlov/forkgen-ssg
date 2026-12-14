<?php

declare(strict_types=1);

namespace ForkGen\Tests\Render;

use ForkGen\Render\BlockRenderException;

/**
 * Page assembly of docs/spec.md, section 5.6: blocks in route order, concatenated without
 * any separator, block numbers starting with 1 and a failure that stops its own page.
 */
final class PageRendererTest extends RenderTestCase
{
    public function testConcatenatesBlocksWithoutSeparator(): void
    {
        $this->writeField('blog/hello', 'title.md', "# Hello\n");
        $this->writeField('blog/hello', 'body.md', "Text\n");
        $this->writeRoutes(<<<'YAML'
            routes:
              - path: /**
                blocks:
                  - { name: title }
                  - { name: body }
            YAML);

        self::assertSame(
            "<h1>Hello</h1>\n<p>Text</p>\n",
            $this->pageRenderer()->render($this->route('/blog/hello'), $this->page('/blog/hello')),
        );
    }

    public function testEmptyBlockOutputIsAllowed(): void
    {
        $this->writeField('blog/hello', 'title.md', "# Hello\n");
        $this->writeTemplate('blank', '');
        $this->writeRoutes(<<<'YAML'
            routes:
              - path: /**
                blocks:
                  - { name: spacer, template: blank }
                  - { name: title }
            YAML);

        self::assertSame(
            "<h1>Hello</h1>\n",
            $this->pageRenderer()->render($this->route('/blog/hello'), $this->page('/blog/hello')),
        );
    }

    public function testBlockNumbersStartWithOneInRouteOrder(): void
    {
        $this->writeField('blog/hello', 'title.md', "# Hello\n");
        $this->writeRoutes(<<<'YAML'
            routes:
              - path: /**
                blocks:
                  - { name: title }
                  - { name: intro }
            YAML);

        try {
            $this->pageRenderer()->render($this->route('/blog/hello'), $this->page('/blog/hello'));

            self::fail('Expected a BlockRenderException.');
        } catch (BlockRenderException $error) {
            self::assertSame(2, $error->blockNumber);
            self::assertSame('intro', $error->blockName);
            self::assertSame('content/blog/hello/intro.md', $error->source);
        }
    }

    public function testAFailedPageDoesNotStopTheNextPage(): void
    {
        $this->writeField('', 'title.md', "# Entry\n");
        $this->writeField('blog/hello', 'title.md', "# Hello\n");
        $this->writeRoutes(<<<'YAML'
            routes:
              - path: /blog/**
                blocks:
                  - { name: title }
                  - { name: intro }
              - path: /**
                blocks:
                  - { name: title }
            YAML);

        $renderer = $this->pageRenderer();

        try {
            $renderer->render($this->route('/blog/hello'), $this->page('/blog/hello'));

            self::fail('Expected a BlockRenderException.');
        } catch (BlockRenderException $error) {
            self::assertSame(2, $error->blockNumber);
        }

        self::assertSame(
            "<h1>Entry</h1>\n",
            $renderer->render($this->route('/'), $this->page('/')),
        );
    }
}
