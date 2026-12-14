<?php

declare(strict_types=1);

namespace ForkGen\Tests\Content;

use ForkGen\Content\Mockup;
use PHPUnit\Framework\TestCase;

/**
 * Markup of docs/spec.md, section 29.3: regions of a mockup, their bodies, and the
 * line-numbered errors of a broken one. The parser is the only reader of a mockup file, so
 * the tests of the compiler rely on this list.
 */
final class MockupTest extends TestCase
{
    public function testParsesRegionsInOrderOfAppearance(): void
    {
        $mockup = Mockup::parse('mockups/home.html', <<<'HTML'
            <!doctype html>
            <!-- #region hero -->
            <section class="hero">
              <h1>{{ title|text }}</h1>
            </section>
            <!-- #endregion hero -->

            <!--#region posts-->
            <ul>{{ include "partials/post-item" }}</ul>
            <!--#endregion posts-->
            HTML);

        self::assertSame('home', $mockup->name);
        self::assertSame(
            [
                'hero' => "<section class=\"hero\">\n  <h1>{{ title|text }}</h1>\n</section>\n",
                'posts' => "<ul>{{ include \"partials/post-item\" }}</ul>\n",
            ],
            $mockup->regions,
        );
        self::assertSame([], $mockup->errors);
        self::assertSame([], $mockup->warnings);
    }

    /**
     * The markers are dropped with their whole line, so the body always ends with one "\n"
     * and keeps the indentation it has in the mockup (section 29.4).
     */
    public function testBodyKeepsIndentationAndEmptyLines(): void
    {
        $mockup = Mockup::parse('mockups/post.html', implode("\n", [
            '<!-- #region body -->',
            '  <p>text</p>',
            '',
            '  <p>more</p>',
            '<!-- #endregion body -->',
            'dropped',
        ]));

        self::assertSame(["  <p>text</p>\n\n  <p>more</p>\n"], array_values($mockup->regions));
    }

    public function testCrlfIsFoldedAndLineNumbersStayOnTheFile(): void
    {
        $mockup = Mockup::parse(
            'mockups/home.html',
            "<!-- #region hero -->\r\n<h1>A</h1>\r\n<!-- #endregion hero -->\r\n"
            . "<!-- #region posts -->\r\n<!-- #endregion posts -->\r\n",
        );

        self::assertSame(
            [
                'hero' => "<h1>A</h1>\n",
                'posts' => '',
            ],
            $mockup->regions,
        );
        self::assertSame(['region "posts" of "home" is empty'], $mockup->warnings);
    }

    public function testMockupWithoutRegionsIsAWarningNotAnError(): void
    {
        $mockup = Mockup::parse('mockups/home.html', "<p>draft</p>\n");

        self::assertSame([], $mockup->regions);
        self::assertSame([], $mockup->errors);
        self::assertSame(['mockup "home" has no regions'], $mockup->warnings);
    }

    public function testInvalidMockupNameIsReported(): void
    {
        $mockup = Mockup::parse('mockups/Home.html', "<!-- #region hero -->\n<!-- #endregion hero -->\n");

        self::assertSame(
            ['Invalid mockup name "Home" in "mockups/Home.html": only lowercase letters, digits, "-" and "_" are allowed.'],
            $mockup->errors,
        );
    }

    public function testRegionWithoutNameIsReported(): void
    {
        $mockup = Mockup::parse('mockups/home.html', "<!-- #region -->\n<p>x</p>\n<!-- #endregion -->\n");

        self::assertSame(
            [
                '"#region" requires a name in "mockups/home.html" (line 1).',
                '"#endregion" without "#region" in "mockups/home.html" (line 3).',
            ],
            $mockup->errors,
        );
    }

    public function testInvalidRegionNameIsReported(): void
    {
        $mockup = Mockup::parse('mockups/home.html', "<!-- #region Hero -->\n<p>x</p>\n<!-- #endregion Hero -->\n");

        self::assertSame(
            [
                'Invalid region name "Hero" in "mockups/home.html" (line 1): only lowercase letters, '
                . 'digits, "-" and "_" are allowed, starting with a letter.',
            ],
            $mockup->errors,
        );
    }

    public function testMalformedMarkerLineIsReported(): void
    {
        $mockup = Mockup::parse('mockups/home.html', "<!-- #region: hero -->\n<p>x</p>\n");

        self::assertSame(
            ['Malformed region marker "<!-- #region: hero -->" in "mockups/home.html" (line 1).'],
            $mockup->errors,
        );
        self::assertSame([], $mockup->regions);
    }

    public function testMarkerWordInsideTextIsMalformed(): void
    {
        $mockup = Mockup::parse('mockups/home.html', "<p>write #region to start</p>\n");

        self::assertSame(
            ['Malformed region marker "<p>write #region to start</p>" in "mockups/home.html" (line 1).'],
            $mockup->errors,
        );
    }

    public function testMismatchedEndRegionIsReported(): void
    {
        $mockup = Mockup::parse(
            'mockups/home.html',
            "<!-- #region hero -->\n<p>x</p>\n<!-- #endregion posts -->\n",
        );

        self::assertSame(
            ['Mismatched "#endregion posts" in "mockups/home.html" (line 3): it closes "#region hero".'],
            $mockup->errors,
        );
        self::assertSame(['hero' => "<p>x</p>\n"], $mockup->regions);
    }

    public function testUnclosedRegionIsReportedWithTheOpeningLine(): void
    {
        $mockup = Mockup::parse('mockups/home.html', "<p>x</p>\n<!-- #region hero -->\n<p>y</p>\n");

        self::assertSame(
            ['Unclosed region "hero" in "mockups/home.html" (line 2).'],
            $mockup->errors,
        );
    }

    public function testEndRegionWithoutRegionIsReported(): void
    {
        $mockup = Mockup::parse('mockups/home.html', "<p>x</p>\n<!-- #endregion hero -->\n");

        self::assertSame(
            ['"#endregion" without "#region" in "mockups/home.html" (line 2).'],
            $mockup->errors,
        );
    }

    public function testNestedRegionIsReportedOnce(): void
    {
        $mockup = Mockup::parse('mockups/home.html', implode("\n", [
            '<!-- #region hero -->',
            '<!-- #region posts -->',
            '<p>x</p>',
            '<!-- #endregion posts -->',
            '<!-- #endregion hero -->',
        ]));

        self::assertSame(
            [
                'Nested region "posts" in "mockups/home.html" (line 2): a region cannot contain a region, '
                . 'compose templates with an include.',
            ],
            $mockup->errors,
        );
        self::assertSame(['hero' => "<p>x</p>\n"], $mockup->regions);
    }

    public function testDuplicateRegionKeepsTheFirstBody(): void
    {
        $mockup = Mockup::parse('mockups/home.html', implode("\n", [
            '<!-- #region hero -->',
            'first',
            '<!-- #endregion hero -->',
            '<!-- #region hero -->',
            'second',
            '<!-- #endregion hero -->',
        ]));

        self::assertSame(['Duplicate region "hero" in "mockups/home.html" (line 4).'], $mockup->errors);
        self::assertSame(['hero' => "first\n"], $mockup->regions);
    }
}
