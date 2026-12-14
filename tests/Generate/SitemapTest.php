<?php

declare(strict_types=1);

namespace ForkGen\Tests\Generate;

use ForkGen\Generate\Sitemap;
use PHPUnit\Framework\TestCase;

/**
 * "sitemap.xml" of docs/spec.md, section 24.3: one "<url><loc>" per page, in model order,
 * byte-identical for identical input — no "<lastmod>", because mtime is not reproducible.
 */
final class SitemapTest extends TestCase
{
    public function testRendersOneUrlPerPageInOrder(): void
    {
        $xml = Sitemap::render(['https://example.test/', 'https://example.test/about/']);

        self::assertSame(
            "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
            . "<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n"
            . "  <url>\n"
            . "    <loc>https://example.test/</loc>\n"
            . "  </url>\n"
            . "  <url>\n"
            . "    <loc>https://example.test/about/</loc>\n"
            . "  </url>\n"
            . "</urlset>\n",
            $xml,
        );
    }

    public function testOutputIsReproducible(): void
    {
        $urls = ['https://example.test/', 'https://example.test/blog/'];

        self::assertSame(Sitemap::render($urls), Sitemap::render($urls));
        self::assertStringNotContainsString('lastmod', Sitemap::render($urls));
    }

    public function testEscapesXmlCharacters(): void
    {
        $xml = Sitemap::render(['https://example.test/search/?q=a&b=<c>']);

        self::assertStringContainsString(
            '<loc>https://example.test/search/?q=a&amp;b=&lt;c&gt;</loc>',
            $xml,
        );
        self::assertNotFalse(simplexml_load_string($xml), 'The sitemap must stay well-formed XML.');
    }

    public function testEmptyListIsAValidDocument(): void
    {
        $xml = Sitemap::render([]);

        self::assertStringStartsWith('<?xml version="1.0" encoding="UTF-8"?>', $xml);
        self::assertSame(0, substr_count($xml, '<loc>'));
        self::assertNotFalse(simplexml_load_string($xml));
    }
}
