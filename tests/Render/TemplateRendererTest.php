<?php

declare(strict_types=1);

namespace ForkGen\Tests\Render;

use ForkGen\Exceptions\ForkGenException;
use ForkGen\Render\IncludeRenderException;

/**
 * Text templates of docs/spec.md, section 7: placeholders, the "|text" modifier, the
 * escaped "\{{", the scope of block and repeater and the strict diagnostics.
 *
 * Includes of section 19.2 render in a child fork, see "RenderTestCase".
 */
final class TemplateRendererTest extends RenderTestCase
{
    public function testRendersFieldsAndBuiltins(): void
    {
        $this->writeField('blog/hello', 'title.md', "# Hello\n");
        $this->writeTemplate('post', '<a href="{{ page.dir.url }}">{{ title }}</a> in {{ dir.name }}');

        self::assertSame(
            '<a href="/blog/hello/">' . "<h1>Hello</h1>\n" . '</a> in hello',
            $this->templateRenderer()->render('post', $this->scope('blog/hello')),
        );
    }

    public function testTextModifierStripsMarkupAndEscapes(): void
    {
        $this->writeField('blog/hello', 'title.md', 'A <b>bold</b> & "quoted"' . "\n");
        $this->writeTemplate('html', '{{ title }}');
        $this->writeTemplate('text', '<time datetime="{{ title|text }}">{{ title|text }}</time>');
        $renderer = $this->templateRenderer();
        $scope = $this->scope('blog/hello');

        self::assertSame(
            "<p>A <b>bold</b> &amp; &quot;quoted&quot;</p>\n",
            $renderer->render('html', $scope),
        );
        self::assertSame(
            '<time datetime="A bold &amp; &quot;quoted&quot;">A bold &amp; &quot;quoted&quot;</time>',
            $renderer->render('text', $scope),
        );
    }

    /**
     * "|links" prints the values of a value field as links to the pages of their collection
     * (docs/spec.md, section 30): one parser for "/tags/" and the filter, and the name of the
     * index, so "blog/b" prints the "PHP" of "blog/a" for its own "php".
     */
    public function testLinksFilterPrintsTheValuesOfACollection(): void
    {
        $this->writeField('blog/a', 'title.md', 'Hello');
        $this->writeField('blog/a', 'tags.md', "PHP, tools\n");
        $this->writeField('blog/b', 'tags.md', "php\n");
        $this->writeRoutes(<<<'YAML'
            collections:
              tags:
                source: /blog/*
                field: tags
            routes:
              - path: /**
                blocks:
                  - { name: body }
              - path: /tags/*
                collection: tags
                blocks:
                  - { name: posts, collection: tags, repeat: all }
            YAML);
        $this->writeTemplate('post-item', '<p>{{ tags|links }}</p>');
        $renderer = $this->templateRenderer();

        self::assertSame(
            '<p><a href="/tags/php/">PHP</a>, <a href="/tags/tools/">tools</a></p>',
            $renderer->render('post-item', $this->scope('blog/a')),
        );
        self::assertSame(
            '<p><a href="/tags/php/">PHP</a></p>',
            $renderer->render('post-item', $this->scope('blog/b')),
        );
    }

    /**
     * "items" and "count" of a wrapper are extra values, not fields: "|links" refuses them
     * like a built-in value, "|text" still works (docs/spec.md, sections 7.3 and 30.5).
     */
    public function testLinksFilterIsRefusedForAnExtraValue(): void
    {
        $this->writeField('blog/hello', 'title.md', 'Hello');
        $this->writeTemplate('wrapper', '{{ items|links }}');
        $renderer = $this->templateRenderer();
        $scope = $this->scope('blog/hello');

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage(
            'The filter "links" is not available for built-in value "items".',
        );

        $renderer->render('wrapper', $scope, ['items' => '<li>Hello</li>', 'count' => '1']);
    }

    /**
     * A filter takes no arguments and does not combine with another filter: "links(tags)",
     * "links:tags" and "links|text" are invalid placeholders, not a filter with a collection
     * to pick (docs/spec.md, section 30.2).
     */
    public function testLinksFilterWithAnArgumentIsInvalid(): void
    {
        $this->writeField('blog/hello', 'title.md', 'Hello');

        foreach (['{{ tags|links(tags) }}', '{{ tags|links:tags }}', '{{ tags|links|text }}'] as $placeholder) {
            $this->writeTemplate('post-item', $placeholder);

            try {
                $this->templateRenderer()->render('post-item', $this->scope('blog/hello'));
                self::fail(sprintf('Placeholder "%s" must be invalid.', $placeholder));
            } catch (ForkGenException $exception) {
                self::assertSame(
                    sprintf('Invalid placeholder "%s" in "templates/post-item.html".', $placeholder),
                    $exception->getMessage(),
                );
            }
        }
    }

    public function testSpacesInsideBracesAreOptional(): void
    {
        $this->writeField('blog/hello', 'title.md', "# Hello\n");
        $this->writeTemplate('tight', '{{title}}');
        $this->writeTemplate('loose', '{{     title     }}');
        $renderer = $this->templateRenderer();
        $scope = $this->scope('blog/hello');

        self::assertSame($renderer->render('loose', $scope), $renderer->render('tight', $scope));
        self::assertSame("<h1>Hello</h1>\n", $renderer->render('tight', $scope));
    }

    public function testEscapedPlaceholderStaysLiteral(): void
    {
        $this->writeField('blog/hello', 'title.md', "# Hello\n");
        $this->writeTemplate('script', '<script>var row = "\{{ title }}";</script>');
        $this->writeTemplate('unknown', '\{{ titel }}');
        $renderer = $this->templateRenderer();
        $scope = $this->scope('blog/hello');

        self::assertSame(
            '<script>var row = "{{ title }}";</script>',
            $renderer->render('script', $scope),
        );
        self::assertSame('{{ titel }}', $renderer->render('unknown', $scope));
    }

    public function testUnknownPlaceholderListsKnownNames(): void
    {
        $this->writeField('blog/hello', 'title.md', 'Hello');
        $this->writeField('blog/hello', 'date.txt', '2026-01-02');
        $this->writeTemplate('post-item', '<li>{{ titel }}</li>');

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage(
            'Unknown placeholder "titel" in "templates/post-item.html" (known: date, title, dir.*, now, page.*).',
        );

        $this->templateRenderer()->render('post-item', $this->scope('blog/hello'));
    }

    public function testUnknownFilterIsInvalid(): void
    {
        $this->writeField('blog/hello', 'title.md', 'Hello');
        $this->writeTemplate('post-item', '{{ title|raw }}');

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Invalid placeholder "{{ title|raw }}" in "templates/post-item.html".');

        $this->templateRenderer()->render('post-item', $this->scope('blog/hello'));
    }

    public function testEmptyPlaceholderIsInvalid(): void
    {
        $this->writeField('blog/hello', 'title.md', 'Hello');
        $this->writeTemplate('post-item', '{{ }}');

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Invalid placeholder "{{ }}" in "templates/post-item.html".');

        $this->templateRenderer()->render('post-item', $this->scope('blog/hello'));
    }

    public function testNameWithSpaceIsInvalid(): void
    {
        $this->writeField('blog/hello', 'title.md', 'Hello');
        $this->writeTemplate('post-item', '{{ a b }}');

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Invalid placeholder "{{ a b }}" in "templates/post-item.html".');

        $this->templateRenderer()->render('post-item', $this->scope('blog/hello'));
    }

    public function testUnclosedPlaceholderIsInvalid(): void
    {
        $this->writeField('blog/hello', 'title.md', 'Hello');
        $this->writeTemplate('post-item', '<li>{{ title</li>');

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Unclosed placeholder in "templates/post-item.html".');

        $this->templateRenderer()->render('post-item', $this->scope('blog/hello'));
    }

    public function testIncludeRendersInThePageContext(): void
    {
        $this->writeField('blog/hello', 'title.md', "# Hello\n");
        $this->writeTemplate('partials/site-nav', '<nav><a href="{{ page.dir.url }}">{{ title }}</a></nav>');
        $this->writeTemplate('post', '<main>{{ include "partials/site-nav" }}</main>');

        self::assertSame(
            '<main><nav><a href="/blog/hello/">' . "<h1>Hello</h1>\n" . '</a></nav></main>',
            $this->templateRenderer()->render('post', $this->scope('blog/hello')),
        );
    }

    public function testNestedIncludesRenderInOrder(): void
    {
        $this->writeField('blog/hello', 'title.md', 'Hello');
        $this->writeTemplate('partials/inner', '<i>{{ title|text }}</i>');
        $this->writeTemplate('partials/outer', '<b>[{{ include "partials/inner" }}]</b>');
        $this->writeTemplate('post', '{{ include "partials/outer" }}');

        self::assertSame(
            '<b>[<i>Hello</i>]</b>',
            $this->templateRenderer()->render('post', $this->scope('blog/hello')),
        );
    }

    public function testIncludeDropsTheRepeaterItem(): void
    {
        $this->writeField('blog/hello', 'title.md', 'Hello');
        $this->writeTemplate('partials/meta', '{{ item.first }}');
        $this->writeTemplate('post-item', '<li>{{ include "partials/meta" }}</li>');

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Built-in value "item.first" is available only inside a repeater.');

        $this->templateRenderer()->render('post-item', $this->scope('blog/hello', null, 1, 3));
    }

    public function testEscapedIncludeStaysLiteral(): void
    {
        $this->writeField('blog/hello', 'title.md', 'Hello');
        $this->writeTemplate('post', '\{{ include "partials/site-nav" }}');

        self::assertSame(
            '{{ include "partials/site-nav" }}',
            $this->templateRenderer()->render('post', $this->scope('blog/hello')),
        );
    }

    public function testIncludeWithArgumentsIsInvalid(): void
    {
        $this->writeField('blog/hello', 'title.md', 'Hello');
        $this->writeTemplate('partials/site-nav', '<nav></nav>');
        $this->writeTemplate('post', '{{ include partials/site-nav }}');

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage(
            'Invalid placeholder "{{ include partials/site-nav }}" in "templates/post.html".',
        );

        $this->templateRenderer()->render('post', $this->scope('blog/hello'));
    }

    public function testIncludeWithFilterIsInvalid(): void
    {
        $this->writeField('blog/hello', 'title.md', 'Hello');
        $this->writeTemplate('partials/site-nav', '<nav></nav>');
        $this->writeTemplate('post', '{{ include "partials/site-nav"|text }}');

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage(
            'Invalid placeholder "{{ include "partials/site-nav"|text }}" in "templates/post.html".',
        );

        $this->templateRenderer()->render('post', $this->scope('blog/hello'));
    }

    public function testIncludeWithExtensionIsInvalid(): void
    {
        $this->writeField('blog/hello', 'title.md', 'Hello');

        // the schema scanner rejects this name before the build; the renderer keeps the
        // same rule for templates it never validated, so parse the file after booting
        $renderer = $this->templateRenderer();

        $this->writeTemplate('post', '{{ include "partials/site-nav.html" }}');

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage(
            'Invalid placeholder "{{ include "partials/site-nav.html" }}" in "templates/post.html".',
        );

        $renderer->render('post', $this->scope('blog/hello'));
    }

    public function testMissingIncludeTemplateFailsWithTheChain(): void
    {
        $this->writeField('blog/hello', 'title.md', 'Hello');

        // schema validation catches a missing partial before the build; the renderer still
        // reports the chain when a file disappears after validation
        $renderer = $this->templateRenderer();

        $this->writeTemplate('post', '<main>{{ include "partials/missing" }}</main>');

        try {
            $renderer->render('post', $this->scope('blog/hello'));

            self::fail('Expected an IncludeRenderException.');
        } catch (IncludeRenderException $error) {
            self::assertSame(['post', 'partials/missing'], $error->chain);
            self::assertStringContainsString(
                'Template "partials/missing" was not found in "',
                $error->getMessage(),
            );
        }
    }

    public function testSixteenLevelsOfIncludesAreAllowed(): void
    {
        $this->writeField('blog/hello', 'title.md', 'Hello');
        $this->writeIncludeChain(16);
        $this->writeTemplate('post', '{{ include "partials/p1" }}');

        $expected = '';

        for ($level = 1; $level <= 16; $level++) {
            $expected .= '<' . $level . '>';
        }

        self::assertSame(
            $expected . 'end',
            $this->templateRenderer()->render('post', $this->scope('blog/hello')),
        );
    }

    public function testSeventeenthLevelFailsWithTheChain(): void
    {
        $this->writeField('blog/hello', 'title.md', 'Hello');
        $this->writeIncludeChain(17);
        $this->writeTemplate('post', '{{ include "partials/p1" }}');

        try {
            $this->templateRenderer()->render('post', $this->scope('blog/hello'));

            self::fail('Expected an IncludeRenderException.');
        } catch (IncludeRenderException $error) {
            self::assertCount(17, $error->chain);
            self::assertSame('post', $error->chain[0]);
            self::assertSame('partials/p16', $error->chain[16]);
            self::assertSame(
                'Include depth exceeded (16) at "partials/p16".',
                $error->getMessage(),
            );
        }
    }

    public function testIncludeCycleIsCaughtByTheDepthLimit(): void
    {
        $this->writeField('blog/hello', 'title.md', 'Hello');
        $this->writeTemplate('partials/loop', '{{ include "partials/loop" }}');
        $this->writeTemplate('post', '{{ include "partials/loop" }}');

        try {
            $this->templateRenderer()->render('post', $this->scope('blog/hello'));

            self::fail('Expected an IncludeRenderException.');
        } catch (IncludeRenderException $error) {
            self::assertCount(17, $error->chain);
            self::assertSame(
                ['partials/loop'],
                array_values(array_unique(array_slice($error->chain, 1))),
            );
            self::assertStringContainsString('Include depth exceeded (16)', $error->getMessage());
        }
    }

    public function testTemplateWithoutPlaceholdersDoesNotReadFields(): void
    {
        $this->writeDirectory('blog/hello');
        $this->writeTemplate('static', '<p>Plain</p>');

        self::assertSame(
            '<p>Plain</p>',
            $this->templateRenderer()->render('static', $this->scope('blog/hello')),
        );
    }

    public function testPhpIsCopiedAndNotExecuted(): void
    {
        $this->writeField('blog/hello', 'title.md', "# Hello\n");
        $this->writeTemplate('raw', '<?php echo "executed"; ?> {{ title }}');

        self::assertSame(
            '<?php echo "executed"; ?> ' . "<h1>Hello</h1>\n",
            $this->templateRenderer()->render('raw', $this->scope('blog/hello')),
        );
    }

    public function testRepeaterItemBuiltins(): void
    {
        $this->writeField('blog/hello', 'title.md', 'Hello');
        $this->writeTemplate('item', '{{ item.index }}|{{ item.first }}|{{ item.last }}');
        $renderer = $this->templateRenderer();

        self::assertSame('1|true|false', $renderer->render('item', $this->scope('blog/hello', null, 1, 3)));
        self::assertSame('3|false|true', $renderer->render('item', $this->scope('blog/hello', null, 3, 3)));
    }

    public function testTemplateIsParsedOncePerBuild(): void
    {
        $this->writeField('blog/hello', 'title.md', "# Hello\n");
        $this->writeTemplate('post', '{{ title }}');
        $renderer = $this->templateRenderer();
        $scope = $this->scope('blog/hello');

        $first = $renderer->render('post', $scope);

        $this->writeTemplate('post', 'changed');

        self::assertSame($first, $renderer->render('post', $scope));
    }

    public function testMissingTemplateThrows(): void
    {
        $this->writeField('blog/hello', 'title.md', 'Hello');

        try {
            $this->templateRenderer()->render('missing', $this->scope('blog/hello'));

            self::fail('Expected a ForkGenException.');
        } catch (ForkGenException $error) {
            self::assertStringContainsString('Template "missing" was not found in "', $error->getMessage());
            self::assertStringEndsWith('templates".', $error->getMessage());
        }
    }

    public function testTemplateNameOutsideTheDirectoryThrows(): void
    {
        $this->writeField('blog/hello', 'title.md', 'Hello');
        $this->write('secret.html', 'secret');
        $renderer = $this->templateRenderer();
        $scope = $this->scope('blog/hello');

        foreach (['../secret', '/secret', 'post.html', '.hidden'] as $name) {
            try {
                $renderer->render($name, $scope);

                self::fail(sprintf('Expected a ForkGenException for "%s".', $name));
            } catch (ForkGenException $error) {
                self::assertStringContainsString(
                    sprintf('Template "%s" was not found in "', $name),
                    $error->getMessage(),
                );
            }
        }
    }

    public function testInvalidBuiltinKeepsTheResolverMessage(): void
    {
        $this->writeField('blog/hello', 'title.md', 'Hello');
        $this->writeTemplate('post-item', '{{ dir.foo }}');

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage(
            'Undefined built-in value "dir.foo" (known: dir.name, dir.path, dir.url, dir.mtime).',
        );

        $this->templateRenderer()->render('post-item', $this->scope('blog/hello'));
    }

    /**
     * Writes "partials/p1" .. "partials/pN": every partial includes the next one, the last
     * one ends the chain, so the block template "post" is level 1 and "pN" is level N + 1.
     */
    private function writeIncludeChain(int $length): void
    {
        for ($level = 1; $level <= $length; $level++) {
            $next = $level < $length ? '{{ include "partials/p' . ($level + 1) . '" }}' : 'end';

            $this->writeTemplate('partials/p' . $level, '<' . $level . '>' . $next);
        }
    }
}
