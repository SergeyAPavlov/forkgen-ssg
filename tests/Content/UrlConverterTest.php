<?php

declare(strict_types=1);

namespace ForkGen\Tests\Content;

use ForkGen\Config\UrlStyle;
use ForkGen\Content\UrlConverter;
use PHPUnit\Framework\TestCase;

/**
 * Link forms of docs/spec.md, sections 22.4 and 22.5: a canonical URL of the model becomes
 * an absolute path, a path relative to the page, or a path with the file name. Directory
 * URLs stay directories, so "{{ dir.url }}pic.png" keeps working; page links carry
 * "index.html" in the "file" style, where a directory opens a listing.
 */
final class UrlConverterTest extends TestCase
{
    public function testBasePerStyle(): void
    {
        $cases = [
            [UrlStyle::Absolute, '/', '/blog/hello/', '/'],
            [UrlStyle::Absolute, '/', '/', '/'],
            [UrlStyle::Absolute, '/my-site/', '/blog/hello/', '/my-site/'],
            [UrlStyle::Relative, '/', '/blog/hello/', '../../'],
            [UrlStyle::Relative, '/', '/blog/page/2/', '../../../'],
            [UrlStyle::Relative, '/', '/', './'],
            [UrlStyle::File, '/', '/blog/hello/', '../../'],
            [UrlStyle::File, '/', '/', './'],
        ];

        foreach ($cases as [$style, $basePath, $pageUrl, $expected]) {
            $converter = new UrlConverter($style, $basePath);

            self::assertSame($expected, $converter->base($pageUrl), $style->value . ' ' . $pageUrl);
        }
    }

    public function testIndexPerStyle(): void
    {
        self::assertSame('', (new UrlConverter(UrlStyle::Absolute))->index());
        self::assertSame('', (new UrlConverter(UrlStyle::Relative))->index());
        self::assertSame('index.html', (new UrlConverter(UrlStyle::File))->index());
    }

    public function testDirectoryUrlStaysADirectory(): void
    {
        $cases = [
            // style, page URL, target => directory URL
            [UrlStyle::Absolute, '/blog/', '/blog/hello/', '/blog/hello/'],
            [UrlStyle::Absolute, '/', '/', '/'],
            [UrlStyle::Relative, '/blog/', '/blog/hello/', '../blog/hello/'],
            [UrlStyle::Relative, '/blog/hello/', '/', '../../'],
            [UrlStyle::Relative, '/', '/about/', './about/'],
            [UrlStyle::Relative, '/blog/hello/', '/static/', '../../static/'],
            [UrlStyle::File, '/blog/', '/blog/hello/', '../blog/hello/'],
            [UrlStyle::File, '/', '/about/', './about/'],
        ];

        foreach ($cases as [$style, $pageUrl, $target, $expected]) {
            $converter = new UrlConverter($style);

            self::assertSame(
                $expected,
                $converter->directory($target, $pageUrl),
                $style->value . ' ' . $pageUrl . ' -> ' . $target,
            );
        }

        $basePath = new UrlConverter(UrlStyle::Absolute, '/my-site/');

        self::assertSame('/my-site/blog/hello/', $basePath->directory('/blog/hello/', '/'));
        self::assertSame('/my-site/static/', $basePath->directory('/static/', '/blog/hello/'));
    }

    public function testPageLinkCarriesTheFileNameOnlyInFileStyle(): void
    {
        $cases = [
            // style, page URL, target => link
            [UrlStyle::Absolute, '/blog/', '/blog/page/2/', '/blog/page/2/'],
            [UrlStyle::Relative, '/blog/', '/blog/page/2/', '../blog/page/2/'],
            [UrlStyle::Relative, '/', '/', './'],
            [UrlStyle::File, '/blog/page/2/', '/blog/', '../../../blog/index.html'],
            [UrlStyle::File, '/', '/', './index.html'],
            [UrlStyle::File, '/blog/', '/blog/page/2/', '../blog/page/2/index.html'],
        ];

        foreach ($cases as [$style, $pageUrl, $target, $expected]) {
            $converter = new UrlConverter($style);

            self::assertSame(
                $expected,
                $converter->link($target, $pageUrl),
                $style->value . ' ' . $pageUrl . ' -> ' . $target,
            );
        }

        $basePath = new UrlConverter(UrlStyle::Absolute, '/my-site/');

        self::assertSame('/my-site/blog/', $basePath->link('/blog/', '/blog/page/2/'));
    }

    /**
     * A file page ("/404.html") lives in the output root, so its base is the root of the
     * site and not one level up (docs/spec.md, sections 22.4 and 24.1).
     */
    public function testFilePageUrlCountsItsDirectoryOnly(): void
    {
        $relative = new UrlConverter(UrlStyle::Relative);

        self::assertSame('./', $relative->base('/404.html'));
        self::assertSame('../', $relative->base('/docs/page.html'));
        self::assertSame('./about/', $relative->directory('/about/', '/404.html'));
    }

    /**
     * The empty link of the pager on the first and the last page stays empty: the "file"
     * style must not turn it into a link to the current page (section 19.1).
     */
    public function testEmptyTargetStaysEmpty(): void
    {
        foreach ([UrlStyle::Absolute, UrlStyle::Relative, UrlStyle::File] as $style) {
            $converter = new UrlConverter($style);

            self::assertSame('', $converter->directory('', '/blog/'), $style->value);
            self::assertSame('', $converter->link('', '/blog/'), $style->value);
        }
    }
}
