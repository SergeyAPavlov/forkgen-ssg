<?php

declare(strict_types=1);

namespace ForkGen\Tests\Content;

use ForkGen\Content\Markdown;
use ForkGen\Exceptions\ForkGenException;
use PHPUnit\Framework\TestCase;

final class MarkdownTest extends TestCase
{
    private const FILE = 'content/post/body.md';

    public function testRendersCommonMark(): void
    {
        $document = (new Markdown())->render("# Title\n\nSome **bold** text.\n", self::FILE);

        self::assertStringContainsString('<h1>Title</h1>', $document['html']);
        self::assertStringContainsString('<strong>bold</strong>', $document['html']);
        self::assertSame([], $document['divs']);
    }

    public function testRendersGfmTableStrikethroughAndAutolinks(): void
    {
        $markdown = <<<'MD'
            | Name | Value |
            | --- | --- |
            | a | ~~old~~ |

            Visit https://example.test now.
            MD;

        $html = (new Markdown())->render($markdown, self::FILE)['html'];

        self::assertStringContainsString('<table>', $html);
        self::assertStringContainsString('<del>old</del>', $html);
        self::assertStringContainsString('<a href="https://example.test">https://example.test</a>', $html);
    }

    public function testKeepsRawHtml(): void
    {
        $html = (new Markdown())->render('<span class="x">raw</span>', self::FILE)['html'];

        self::assertStringContainsString('<span class="x">raw</span>', $html);
    }

    public function testExtractsFencedDivIntoFieldAndKeepsItInDocument(): void
    {
        $markdown = <<<'MD'
            # Post

            ::: note
            Inner **markdown**.
            :::

            After.
            MD;

        $document = (new Markdown())->render($markdown, self::FILE);

        self::assertCount(1, $document['divs']);
        self::assertSame('note', $document['divs'][0]['name']);
        self::assertStringContainsString('<strong>markdown</strong>', $document['divs'][0]['html']);
        self::assertStringNotContainsString('<div class="note">', $document['divs'][0]['html']);
        self::assertStringContainsString('<div class="note">', $document['html']);
        self::assertStringContainsString('After.', $document['html']);
    }

    public function testExtractsSeveralDivsInOrder(): void
    {
        $markdown = <<<'MD'
            ::: first
            One
            :::

            ::: second
            Two
            :::
            MD;

        $divs = (new Markdown())->render($markdown, self::FILE)['divs'];

        self::assertSame(['first', 'second'], array_column($divs, 'name'));
    }

    public function testIgnoredInsideFencedCode(): void
    {
        $markdown = <<<'MD'
            ```text
            ::: note
            not a div
            :::
            ```
            MD;

        $document = (new Markdown())->render($markdown, self::FILE);

        self::assertSame([], $document['divs']);
        self::assertStringContainsString('::: note', $document['html']);
    }

    public function testStripsBomAndNormalizesLineEndings(): void
    {
        $html = (new Markdown())->render("\xEF\xBB\xBF# Title\r\n\r\nText\r\n", self::FILE)['html'];

        self::assertStringStartsWith('<h1>Title</h1>', $html);
        self::assertStringNotContainsString("\r", $html);
    }

    public function testListsDivNamesWithoutRendering(): void
    {
        $markdown = <<<'MD'
            # Post

            ::: note
            Text
            :::

            ```text
            ::: ignored
            ```

            ::: aside
            More
            :::
            MD;

        self::assertSame(['note', 'aside'], Markdown::divNames($markdown, self::FILE));
    }

    public function testDivNamesRejectsABrokenDiv(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage(sprintf('":::" requires a name in "%s" (line 1).', self::FILE));

        Markdown::divNames(":::\nText\n:::\n", self::FILE);
    }

    public function testUnclosedDivThrows(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage(sprintf('Unclosed fenced div "note" in "%s" (line 1).', self::FILE));

        (new Markdown())->render("::: note\nText\n", self::FILE);
    }

    public function testNestedDivThrows(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Nested ":::" is not allowed');

        (new Markdown())->render("::: note\n::: inner\nText\n:::\n:::\n", self::FILE);
    }

    public function testDivWithoutNameThrows(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage(sprintf('":::" requires a name in "%s" (line 1).', self::FILE));

        (new Markdown())->render(":::\nText\n:::\n", self::FILE);
    }

    public function testMalformedDivThrows(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Malformed fenced div ":::note"');

        (new Markdown())->render(":::note\nText\n:::\n", self::FILE);
    }

    public function testInvalidDivNameThrows(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Invalid fenced div name "Note"');

        (new Markdown())->render("::: Note\nText\n:::\n", self::FILE);
    }
}
