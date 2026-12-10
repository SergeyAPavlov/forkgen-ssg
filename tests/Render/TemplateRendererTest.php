<?php

declare(strict_types=1);

namespace ForkGen\Tests\Render;

use ForkGen\Exceptions\ForkGenException;

/**
 * Text templates of docs/spec.md, section 7: placeholders, the "|text" modifier, the
 * escaped "\{{", the scope of block and repeater and the strict diagnostics.
 */
final class TemplateRendererTest extends RenderTestCase
{
    public function testRendersFieldsAndBuiltins(): void
    {
        $this->writeField('blog/hello', 'title.md', "# Hello\n");
        $this->writeTemplate('post', '<a href="{{ page.dir.url }}">{{ title }}</a> in {{ dir.name }}');

        self::assertSame(
            '<a href="/blog/hello/">' . "<h1>Hello</h1>\n" . '</a> in hello',
            $this->templateRenderer()->render('post', $this->scope('blog/hello'))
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
            $renderer->render('html', $scope)
        );
        self::assertSame(
            '<time datetime="A bold &amp; &quot;quoted&quot;">A bold &amp; &quot;quoted&quot;</time>',
            $renderer->render('text', $scope)
        );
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
            $renderer->render('script', $scope)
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
            'Unknown placeholder "titel" in "templates/post-item.html" (known: date, title, dir.*, now).'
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

    public function testTemplateWithoutPlaceholdersDoesNotReadFields(): void
    {
        $this->writeDirectory('blog/hello');
        $this->writeTemplate('static', '<p>Plain</p>');

        self::assertSame(
            '<p>Plain</p>',
            $this->templateRenderer()->render('static', $this->scope('blog/hello'))
        );
    }

    public function testPhpIsCopiedAndNotExecuted(): void
    {
        $this->writeField('blog/hello', 'title.md', "# Hello\n");
        $this->writeTemplate('raw', '<?php echo "executed"; ?> {{ title }}');

        self::assertSame(
            '<?php echo "executed"; ?> ' . "<h1>Hello</h1>\n",
            $this->templateRenderer()->render('raw', $this->scope('blog/hello'))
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
                    $error->getMessage()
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
            'Undefined built-in value "dir.foo" (known: dir.name, dir.path, dir.url, dir.mtime).'
        );

        $this->templateRenderer()->render('post-item', $this->scope('blog/hello'));
    }
}
