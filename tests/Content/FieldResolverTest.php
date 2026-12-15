<?php

declare(strict_types=1);

namespace ForkGen\Tests\Content;

use ForkGen\Config\SiteConfig;
use ForkGen\Content\FieldResolver;
use ForkGen\Content\FieldScope;
use ForkGen\Content\Pagination;
use ForkGen\Content\Page;
use ForkGen\Content\SiteTree;
use ForkGen\Content\SiteTreeLoader;
use ForkGen\Exceptions\ForkGenException;
use ForkGen\Schema\SchemaLoader;
use ForkGen\Tests\Support\TempDirectory;
use PHPUnit\Framework\TestCase;

final class FieldResolverTest extends TestCase
{
    use TempDirectory;

    /** A 2x3 grayscale PNG: getimagesize() reads the size from the header, no GD needed. */
    private const PNG_2X3 = 'iVBORw0KGgoAAAANSUhEUgAAAAIAAAADCAAAAACcgYFdAAAAC0lEQVR4nGNggAIAAAkAAftSuKkAAAAASUVORK5CYII=';

    private const GIF_1X1 = 'R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7';

    private const JPEG_1X1 = '/9j/4AAQSkZJRgABAQEAYABgAAD/2wBDAAgGBgcGBQgHBwcJCQgKDBQNDAsLDBkSEw8UHRofHh0aHBwgJC4nICIsIxwcKDcpLDAxNDQ0Hyc5PTgyPC4zNDL/wAALCAABAAEBAREA/8QAFAABAAAAAAAAAAAAAAAAAAAACf/EABQQAQAAAAAAAAAAAAAAAAAAAAD/2gAIAQEAAD8AKp//2Q==';

    private const WEBP_1X1 = 'UklGRiIAAABXRUJQVlA4IBYAAAAwAQCdASoBAAEADsD+JaQAA3AAAAAA';

    private ?SiteTree $tree = null;

    protected function tearDown(): void
    {
        $this->cleanupTemporaryDirectory();
    }

    public function testRendersMarkdownField(): void
    {
        $this->write('site/content/post/title.md', "# Hello\n");
        $resolver = $this->resolver();

        self::assertSame("<h1>Hello</h1>\n", $resolver->html('title', $this->scope('post')));
        self::assertSame('Hello', $resolver->text('title', $this->scope('post')));
    }

    public function testKeepsHtmlAsIsAndNormalizesIt(): void
    {
        $this->write('site/content/post/body.html', "\xEF\xBB\xBF<p>Raw &amp; done</p>\r\n");
        $resolver = $this->resolver();

        self::assertSame("<p>Raw &amp; done</p>\n", $resolver->html('body', $this->scope('post')));
        self::assertSame('Raw &amp; done', $resolver->text('body', $this->scope('post')));
    }

    public function testTxtBecomesEscapedParagraphs(): void
    {
        $this->write('site/content/post/note.txt', "First <b>para</b>\n\nSecond & \"quoted\"");
        $resolver = $this->resolver();
        $scope = $this->scope('post');

        self::assertSame(
            "<p>First &lt;b&gt;para&lt;/b&gt;</p>\n<p>Second &amp; &quot;quoted&quot;</p>",
            $resolver->html('note', $scope),
        );
        self::assertSame(
            "First &lt;b&gt;para&lt;/b&gt;\nSecond &amp; &quot;quoted&quot;",
            $resolver->text('note', $scope),
        );
    }

    public function testFencedDivIsAFieldWithoutWrapper(): void
    {
        $this->write('site/content/post/body.md', "# Post\n\n::: note\nInner **markdown**.\n:::\n");
        $resolver = $this->resolver();
        $scope = $this->scope('post');

        $note = $resolver->html('note', $scope);

        self::assertStringContainsString('<strong>markdown</strong>', $note);
        self::assertStringNotContainsString('<div class="note">', $note);
        self::assertStringContainsString('<div class="note">', $resolver->html('body', $scope));
    }

    public function testFieldIsReadOnce(): void
    {
        $this->write('site/content/post/title.md', "# First\n");
        $resolver = $this->resolver();
        $scope = $this->scope('post');

        self::assertSame("<h1>First</h1>\n", $resolver->html('title', $scope));

        $this->write('site/content/post/title.md', "# Second\n");

        self::assertSame("<h1>First</h1>\n", $resolver->html('title', $scope));
    }

    public function testUndefinedFieldListsKnownNames(): void
    {
        $this->write('site/content/about/title.md', 'About');
        $this->write('site/content/about/body.md', 'Body');
        $resolver = $this->resolver();

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage(
            'Undefined field "intro" in "content/about" (known: body, title, dir.*, site.*, now, page.*).',
        );

        $resolver->html('intro', $this->scope('about'));
    }

    public function testSiteVariablesIncludeBoolsAndNestedLeaves(): void
    {
        $this->write('site/content/post/title.md', 'Post');
        $resolver = $this->resolver();
        $scope = $this->scope('post');

        self::assertSame('ForkGen demo', $resolver->html('site.title', $scope));
        self::assertSame('Sergey', $resolver->html('site.author.name', $scope));
        self::assertSame('true', $resolver->html('site.published', $scope));
        self::assertSame('/', $resolver->html('site.base_path', $scope));
    }

    public function testSiteBasePathComesFromTheConfig(): void
    {
        $this->write('site/content/post/title.md', 'Post');
        $resolver = $this->resolver([], ["'base_path' => 'demo',"]);
        $scope = $this->scope('post');

        self::assertSame('/demo/', $resolver->html('site.base_path', $scope));
        self::assertSame('/demo/', $resolver->text('site.base_path', $scope));
    }

    public function testUndefinedSiteVariableThrows(): void
    {
        $this->write('site/content/post/title.md', 'Post');

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Undefined site variable "site.missing".');

        $this->resolver()->html('site.missing', $this->scope('post'));
    }

    public function testDirBuiltins(): void
    {
        $this->write('site/content/post/title.md', 'Post');
        $resolver = $this->resolver();
        $scope = $this->scope('post');

        self::assertSame('post', $resolver->html('dir.name', $scope));
        self::assertSame('/post', $resolver->html('dir.path', $scope));
        self::assertSame('/post/', $resolver->html('dir.url', $scope));
        self::assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/',
            $resolver->html('dir.mtime', $scope),
        );
    }

    public function testPageDirBuiltinsPointAtThePage(): void
    {
        $this->write('site/content/_shared/body.md', 'Shared');
        $this->write('site/content/blog/hello/title.md', 'Hello');
        $resolver = $this->resolver();
        $scope = $this->scope('_shared', 'blog/hello');

        self::assertSame('hello', $resolver->html('page.dir.name', $scope));
        self::assertSame('/blog/hello', $resolver->html('page.dir.path', $scope));
        self::assertSame('/blog/hello/', $resolver->html('page.dir.url', $scope));
    }

    public function testNowIsTheBuildTime(): void
    {
        $this->write('site/content/post/title.md', 'Post');
        $resolver = $this->resolver();

        self::assertSame('2026-01-15T00:00:00Z', $resolver->html('now', $this->scope('post')));
    }

    public function testItemBuiltinsInsideRepeater(): void
    {
        $this->write('site/content/blog/hello/title.md', 'Hello');
        $resolver = $this->resolver();

        $second = $this->scope('blog/hello', null, 2, 3);
        self::assertSame('2', $resolver->html('item.index', $second));
        self::assertSame('false', $resolver->html('item.first', $second));
        self::assertSame('false', $resolver->html('item.last', $second));

        $first = $this->scope('blog/hello', null, 1, 1);
        self::assertSame('true', $resolver->html('item.first', $first));
        self::assertSame('true', $resolver->html('item.last', $first));
    }

    public function testItemOutsideRepeaterThrows(): void
    {
        $this->write('site/content/post/title.md', 'Post');

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Built-in value "item.index" is available only inside a repeater.');

        $this->resolver()->html('item.index', $this->scope('post'));
    }

    public function testPageBuiltinsOnAPaginatedRoute(): void
    {
        $this->write('site/content/blog/title.md', 'Blog');
        $resolver = $this->resolver();
        $scope = $this->scope('blog', null, null, null, new Pagination(2, 3, 'blog'));

        self::assertSame('2', $resolver->html('page.number', $scope));
        self::assertSame('3', $resolver->html('page.total', $scope));
        self::assertSame('/blog/', $resolver->html('page.prev_url', $scope));
        self::assertSame('/blog/page/3/', $resolver->html('page.next_url', $scope));
        self::assertTrue($resolver->has('page.number', $scope));
        self::assertContains('page.*', $resolver->known($scope));
    }

    public function testPageBaseAndIndexExistOnEveryPage(): void
    {
        $this->write('site/content/post/title.md', 'Post');
        $resolver = $this->resolver();
        $scope = $this->scope('post');

        self::assertSame('/', $resolver->html('page.base', $scope));
        self::assertSame('', $resolver->html('page.index', $scope));
        self::assertSame('/post/', $resolver->html('dir.url', $scope));
        self::assertTrue($resolver->has('page.base', $scope));
        self::assertContains('page.*', $resolver->known($scope));
    }

    /**
     * "page.url" is the canonical URL of docs/spec.md, section 24.2: "base_url" of the vars
     * plus "base_path" of the config plus the page URL.
     */
    public function testPageUrlIsTheAbsoluteCanonicalUrl(): void
    {
        $this->write('site/content/title.md', 'Home');
        $this->write('site/content/blog/hello/title.md', 'Hello');
        $resolver = $this->resolver();

        self::assertSame('https://example.test/', $resolver->html('page.url', $this->scope('')));
        self::assertSame(
            'https://example.test/blog/hello/',
            $resolver->html('page.url', $this->scope('blog/hello')),
        );

        $prefixed = $this->resolver([], ["'base_path' => '/my-site/',"]);

        self::assertSame(
            'https://example.test/my-site/blog/hello/',
            $prefixed->html('page.url', $this->scope('blog/hello')),
        );
    }

    /**
     * The canonical link does not follow the form of the HTML: a relative build writes
     * "../" links and still points at the absolute URL of the page (section 24.2).
     */
    public function testPageUrlStaysAbsoluteInTheRelativeStyle(): void
    {
        $this->write('site/content/blog/hello/title.md', 'Hello');
        $resolver = $this->resolver([], ["'url_style' => 'relative',"]);
        $scope = $this->scope('blog/hello');

        self::assertSame('../../', $resolver->html('page.base', $scope));
        self::assertSame('https://example.test/blog/hello/', $resolver->html('page.url', $scope));
    }

    /**
     * A page with "page_file" is served from its file, so its canonical URL is the file URL
     * and its base is the output root (docs/spec.md, sections 22.4 and 24.1).
     */
    public function testPageUrlOfAFilePageIsTheFileUrl(): void
    {
        $this->write('site/content/not-found/title.md', 'Missing');
        $resolver = $this->resolver([], ["'url_style' => 'relative',"]);

        self::assertNotNull($this->tree);

        $directory = $this->tree->directory('not-found');

        self::assertNotNull($directory);

        $scope = new FieldScope($directory, $directory, null, null, null, '/404.html');

        self::assertSame('https://example.test/404.html', $resolver->html('page.url', $scope));
        // the file lives in the output root, one level above nothing: links start at "./"
        self::assertSame('./', $resolver->html('page.base', $scope));
        self::assertSame('', $resolver->html('page.index', $scope));
        self::assertSame('./not-found/', $resolver->html('dir.url', $scope));
    }

    public function testPageUrlRequiresBaseUrl(): void
    {
        $this->write('site/content/post/title.md', 'Post');

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Built-in value "page.url" requires "base_url" in vars.');

        $this->resolver([], [], null)->html('page.url', $this->scope('post'));
    }

    public function testPageUrlRejectsARelativeBaseUrl(): void
    {
        $this->write('site/content/post/title.md', 'Post');

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage(
            'Variable "base_url" must be an absolute URL (http:// or https://), "example.test" given.',
        );

        $this->resolver([], [], 'example.test')->html('page.url', $this->scope('post'));
    }

    public function testRelativeStyleConvertsUrlsFromThePage(): void
    {
        $this->write('site/content/blog/hello/title.md', 'Hello');
        $this->write('site/content/about/title.md', 'About');
        $resolver = $this->resolver([], ["'url_style' => 'relative',"]);
        $scope = $this->scope('blog/hello', 'about');

        self::assertSame('../', $resolver->html('page.base', $scope));
        self::assertSame('', $resolver->html('page.index', $scope));
        self::assertSame('../blog/hello/', $resolver->html('dir.url', $scope));
        self::assertSame('../about/', $resolver->html('page.dir.url', $scope));
        self::assertSame('/blog/hello', $resolver->html('dir.path', $scope));
        self::assertSame('/', $resolver->html('site.base_path', $scope));
    }

    public function testFileStylePageLinksCarryTheFileName(): void
    {
        $this->write('site/content/blog/title.md', 'Blog');
        $resolver = $this->resolver([], ["'url_style' => 'file',"]);
        $scope = $this->scope('blog', null, null, null, new Pagination(2, 3, 'blog'));

        self::assertSame('../../../', $resolver->html('page.base', $scope));
        self::assertSame('index.html', $resolver->html('page.index', $scope));
        self::assertSame('../../../blog/', $resolver->html('dir.url', $scope));
        self::assertSame('../../../blog/index.html', $resolver->html('page.prev_url', $scope));
        self::assertSame('../../../blog/page/3/index.html', $resolver->html('page.next_url', $scope));

        $first = $this->scope('blog', null, null, null, new Pagination(1, 3, 'blog'));

        self::assertSame('', $resolver->html('page.prev_url', $first));
        self::assertSame('../blog/page/2/index.html', $resolver->html('page.next_url', $first));
    }

    /**
     * "site.assets_url" points at the directory of section 10.3 in the form of the page:
     * the name comes from the config, the base from the page (docs/spec.md, section 22.4).
     */
    public function testAssetsUrlFollowsTheLinkStyle(): void
    {
        $this->write('site/content/blog/hello/title.md', 'Hello');
        $this->write('site/static/css/site.css', "body {}\n");

        $assets = ["'assets_dir' => __DIR__ . '/static',"];

        $absolute = $this->resolver([], $assets);
        self::assertSame('/static/', $absolute->html('site.assets_url', $this->scope('blog/hello')));

        $prefixed = $this->resolver([], [...$assets, "'base_path' => '/my-site/',"]);
        self::assertSame('/my-site/static/', $prefixed->html('site.assets_url', $this->scope('blog/hello')));

        $relative = $this->resolver([], [...$assets, "'url_style' => 'relative',"]);
        self::assertSame('../../static/', $relative->html('site.assets_url', $this->scope('blog/hello')));
        self::assertSame('../static/', $relative->html('site.assets_url', $this->scope('blog')));

        $file = $this->resolver([], [...$assets, "'url_style' => 'file',"]);
        self::assertSame('../../static/', $file->html('site.assets_url', $this->scope('blog/hello')));
    }

    public function testAssetsUrlRequiresAssetsDir(): void
    {
        $this->write('site/content/post/title.md', 'Post');

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Built-in value "site.assets_url" requires "assets_dir" in the config.');

        $this->resolver()->html('site.assets_url', $this->scope('post'));
    }

    public function testPageBuiltinsRequireAPaginatedRoute(): void
    {
        $this->write('site/content/post/title.md', 'Post');

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Built-in value "page.number" is available only on a paginated route.');

        $this->resolver()->html('page.number', $this->scope('post'));
    }

    public function testUndefinedPageBuiltinThrows(): void
    {
        $this->write('site/content/blog/title.md', 'Blog');

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage(
            'Undefined built-in value "page.foo" (known: page.number, page.total, page.prev_url, page.next_url, page.base, page.index, page.url, page.lang, page.lang_prefix, page.alternate.<code>).',
        );

        $this->resolver()->html('page.foo', $this->scope('blog', null, null, null, new Pagination(1, 2, 'blog')));
    }

    public function testUndefinedDirBuiltinThrows(): void
    {
        $this->write('site/content/post/title.md', 'Post');

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage(
            'Undefined built-in value "dir.foo" (known: dir.name, dir.path, dir.url, dir.mtime).',
        );

        $this->resolver()->html('dir.foo', $this->scope('post'));
    }

    public function testEnvironmentVariableFromAllowlist(): void
    {
        $this->write('site/content/post/title.md', 'Post');
        putenv('FORKGEN_TEST_ENV=production');

        try {
            $resolver = $this->resolver(['FORKGEN_TEST_ENV']);

            self::assertSame('production', $resolver->html('env.FORKGEN_TEST_ENV', $this->scope('post')));
        } finally {
            putenv('FORKGEN_TEST_ENV');
        }
    }

    public function testEnvironmentVariableOutsideAllowlistThrows(): void
    {
        $this->write('site/content/post/title.md', 'Post');

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage(
            'Environment variable "HOME" is not in the "env" allowlist of the site config.',
        );

        $this->resolver()->html('env.HOME', $this->scope('post'));
    }

    public function testEnvironmentVariableThatIsNotSetThrows(): void
    {
        $this->write('site/content/post/title.md', 'Post');
        putenv('FORKGEN_UNSET_VAR');

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Environment variable "FORKGEN_UNSET_VAR" is not set.');

        $this->resolver(['FORKGEN_UNSET_VAR'])->html('env.FORKGEN_UNSET_VAR', $this->scope('post'));
    }

    public function testDuplicateDivInTwoFilesThrows(): void
    {
        $this->write('site/content/post/body.md', "::: note\nOne\n:::\n");
        $this->write('site/content/post/other.md', "::: note\nTwo\n:::\n");

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Duplicate field "note" in "content/post".');

        $this->resolver()->html('note', $this->scope('post'));
    }

    public function testDivAndFieldFileWithTheSameNameThrows(): void
    {
        $this->write('site/content/post/body.md', "::: note\nOne\n:::\n");
        $this->write('site/content/post/note.md', 'File note');

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Duplicate field "note" in "content/post".');

        $this->resolver()->html('note', $this->scope('post'));
    }

    public function testReservedDivNameThrows(): void
    {
        $this->write('site/content/post/body.md', "::: site\nOne\n:::\n");

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Field name "site" is reserved in "content/post".');

        $this->resolver()->html('site', $this->scope('post'));
    }

    /**
     * A page of a collection shows the value it belongs to and the size of its value
     * directory (docs/spec.md, section 26.6).
     */
    public function testValueBuiltinsOfACollectionPage(): void
    {
        $resolver = $this->collectionResolver();
        $scope = $this->collectionScope('php', $this->tree?->page('/tags/php'));

        self::assertSame('PHP', $resolver->html('page.value', $scope));
        self::assertSame('PHP', $resolver->html('dir.value', $scope));
        self::assertSame('2', $resolver->html('dir.count', $scope));
    }

    public function testPageValueOnAnOrdinaryPageThrows(): void
    {
        $this->write('site/content/post/title.md', 'Post');

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Built-in value "page.value" is available only on a collection page.');

        $this->resolver()->html('page.value', $this->scope('post'));
    }

    public function testDirValueOnAnOrdinaryDirectoryThrows(): void
    {
        $this->write('site/content/post/title.md', 'Post');

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage(
            'Undefined built-in value "dir.value" (known: dir.name, dir.path, dir.url, dir.mtime).',
        );

        $this->resolver()->html('dir.value', $this->scope('post'));
    }

    /**
     * "dir.count" of an ordinary directory is the number of its direct subdirectories
     * (docs/spec.md, section 8): files do not count, service ("_") subdirectories do not
     * count, and a mirror counts only the subdirectories that have a version in its language.
     */
    public function testDirCountOnAnOrdinaryDirectoryCountsSubdirectories(): void
    {
        $this->write('site/content/gallery/title.md', 'Gallery');
        $this->write('site/content/gallery/eda/title.md', 'Eda');
        $this->write('site/content/gallery/eda/date.txt', '2026-01-01');
        $this->write('site/content/gallery/eda/frame-01/cover.png', self::bytes(self::PNG_2X3));
        $this->write('site/content/gallery/eda/frame-02/cover.png', self::bytes(self::PNG_2X3));
        $this->write('site/content/gallery/eda/_draft/note.md', 'Draft');
        $resolver = $this->resolver();

        self::assertSame('1', $resolver->html('dir.count', $this->scope('gallery')));
        self::assertSame('2', $resolver->html('dir.count', $this->scope('gallery/eda')));
        self::assertSame('0', $resolver->html('dir.count', $this->scope('gallery/eda/frame-01')));
    }

    /**
     * In a repeater item "page.dir.count" still counts the subdirectories of the page
     * directory (section 8), and in a language version the mirror counts only the
     * subdirectories that have a version of their own (section 27.4).
     */
    public function testDirCountOfAPageAndOfALanguageVersion(): void
    {
        $this->write('site/content/gallery/title.md', 'Gallery');
        $this->write('site/content/gallery/title.de.md', 'Galerie');
        $this->write('site/content/gallery/album/title.md', 'Album');
        $this->write('site/content/gallery/album/title.de.md', 'Album');
        $this->write('site/content/gallery/album/frame-01/cover.png', self::bytes(self::PNG_2X3));
        $this->write('site/content/gallery/album/frame-02/cover.png', self::bytes(self::PNG_2X3));
        $this->write('site/content/gallery/album/frame-02/alt.de.md', 'Bild zwei');
        $resolver = $this->resolver([], ["'languages' => ['en', 'de'],"]);

        self::assertSame(
            '2',
            $resolver->html('page.dir.count', $this->scope('gallery/album/frame-01', 'gallery/album')),
        );
        self::assertSame('2', $resolver->html('dir.count', $this->scope('gallery/album')));
        self::assertSame('1', $resolver->html('dir.count', $this->scope('de/gallery/album')));
    }

    /**
     * The translated file wins in a version, the base file stays the field of the default
     * language, and a field without a translation falls back to the base file
     * (docs/spec.md, section 27.6).
     */
    public function testTranslationWinsOverTheBaseField(): void
    {
        $this->write('site/content/blog/hello/title.md', "# Hello\n");
        $this->write('site/content/blog/hello/title.de.md', "# Hallo\n");
        $this->write('site/content/blog/hello/body.md', "Body\n");
        $resolver = $this->resolver([], ["'languages' => ['en', 'de'],"]);
        $base = $this->scope('blog/hello');
        $german = $this->scope('de/blog/hello');

        self::assertSame("<h1>Hello</h1>\n", $resolver->html('title', $base));
        self::assertSame('Hello', $resolver->text('title', $base));
        self::assertSame("<h1>Hallo</h1>\n", $resolver->html('title', $german));
        self::assertSame('Hallo', $resolver->text('title', $german));

        // "body.md" has no translation: the version renders the base field
        self::assertSame("<p>Body</p>\n", $resolver->html('body', $german));

        self::assertTrue($resolver->has('title', $german));
        self::assertTrue($resolver->has('body', $german));
    }

    /**
     * A fenced div of a translated field replaces the div of the same name in the base field:
     * both languages may name one section "note" (docs/spec.md, section 27.6).
     */
    public function testTranslatedFencedDivReplacesTheBaseDiv(): void
    {
        $this->write('site/content/blog/hello/body.md', "# Hello\n\n::: note\nEnglish note.\n:::\n");
        $this->write('site/content/blog/hello/body.de.md', "# Hallo\n\n::: note\nDeutscher Hinweis.\n:::\n");
        $resolver = $this->resolver([], ["'languages' => ['en', 'de'],"]);

        self::assertStringContainsString(
            'English note.',
            $resolver->html('note', $this->scope('blog/hello')),
        );
        self::assertStringContainsString(
            'Deutscher Hinweis.',
            $resolver->html('note', $this->scope('de/blog/hello')),
        );
        self::assertStringNotContainsString(
            'English note.',
            $resolver->html('note', $this->scope('de/blog/hello')),
        );
        self::assertStringContainsString('Hallo', $resolver->html('body', $this->scope('de/blog/hello')));
    }

    /**
     * "site.lang" is the default language, "page.lang" the language of the page being
     * rendered (docs/spec.md, section 27.7).
     */
    public function testSiteLangAndPageLang(): void
    {
        $this->write('site/content/title.md', 'Home');
        $this->write('site/content/title.de.md', 'Startseite');
        $resolver = $this->resolver([], ["'languages' => ['en', 'de'],"]);

        $home = $this->scope('', pageObject: $this->tree?->page('/'));
        $german = $this->scope('de', pageObject: $this->tree?->page('/de'));

        self::assertSame('en', $resolver->html('site.lang', $home));
        self::assertSame('en', $resolver->html('page.lang', $home));
        self::assertSame('en', $resolver->html('site.lang', $german));
        self::assertSame('de', $resolver->html('page.lang', $german));
    }

    /**
     * "page.lang_prefix" is the URL prefix of the page language: empty on the default
     * language and without "languages", "<lang>/" on a version, so one navigation template
     * works everywhere (docs/spec.md, section 27.7).
     */
    public function testLangPrefix(): void
    {
        $this->write('site/content/title.md', 'Home');
        $this->write('site/content/title.de.md', 'Startseite');
        $resolver = $this->resolver([], ["'languages' => ['en', 'de'],"]);

        $home = $this->scope('', pageObject: $this->tree?->page('/'));
        $german = $this->scope('de', pageObject: $this->tree?->page('/de'));

        self::assertSame('', $resolver->html('page.lang_prefix', $home));
        self::assertSame('de/', $resolver->html('page.lang_prefix', $german));
    }

    /**
     * "page.lang_prefix" needs no "languages": without them there is no prefix, and an empty
     * string is the correct answer, not a broken attribute (docs/spec.md, section 27.7).
     */
    public function testLangPrefixWithoutLanguagesIsEmpty(): void
    {
        $this->write('site/content/title.md', 'Home');
        $resolver = $this->resolver();

        self::assertSame('', $resolver->html('page.lang_prefix', $this->scope('')));
    }

    /**
     * "page.alternate.<code>" is the link to the version of the page in another language, and
     * empty where the page has no version (docs/spec.md, section 27.9).
     */
    public function testAlternateLinksOfAPage(): void
    {
        $this->write('site/content/title.md', 'Home');
        $this->write('site/content/title.de.md', 'Startseite');
        $this->write('site/content/about/title.md', 'About');
        $resolver = $this->resolver([], ["'languages' => ['en', 'de'],"]);

        $home = $this->scope('', pageObject: $this->tree?->page('/'));
        $german = $this->scope('de', pageObject: $this->tree?->page('/de'));
        $about = $this->scope('about', pageObject: $this->tree?->page('/about'));

        self::assertSame('/de/', $resolver->html('page.alternate.de', $home));
        self::assertSame('/', $resolver->html('page.alternate.en', $home));
        self::assertSame('/', $resolver->html('page.alternate.en', $german));
        self::assertSame('/de/', $resolver->html('page.alternate.de', $german));

        // "about" is not translated: the German switcher gets no link for it
        self::assertSame('/about/', $resolver->html('page.alternate.en', $about));
        self::assertSame('', $resolver->html('page.alternate.de', $about));
    }

    public function testAlternateRequiresAConfiguredLanguage(): void
    {
        $this->write('site/content/title.md', 'Home');
        $resolver = $this->resolver([], ["'languages' => ['en', 'de'],"]);

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage(
            'Undefined built-in value "page.alternate.fr" (known: page.alternate.en, page.alternate.de).',
        );

        $resolver->html('page.alternate.fr', $this->scope('', pageObject: $this->tree?->page('/')));
    }

    public function testAlternateRequiresALanguage(): void
    {
        $this->write('site/content/title.md', 'Home');
        $resolver = $this->resolver([], ["'languages' => ['en', 'de'],"]);

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage(
            'Built-in value "page.alternate" requires a language (known: page.alternate.en, page.alternate.de).',
        );

        $resolver->html('page.alternate', $this->scope('', pageObject: $this->tree?->page('/')));
    }

    public function testLanguageBuiltinsRequireLanguages(): void
    {
        $this->write('site/content/title.md', 'Home');
        $resolver = $this->resolver();

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Built-in value "site.lang" requires "languages" in the config.');

        $resolver->html('site.lang', $this->scope(''));
    }

    public function testAlternateWithoutLanguagesInTheConfigThrows(): void
    {
        $this->write('site/content/title.md', 'Home');
        $resolver = $this->resolver();

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Built-in value "page.alternate" requires "languages" in the config.');

        $resolver->html('page.alternate.de', $this->scope(''));
    }

    /**
     * The "|links" filter prints the values of a value field as links to the pages of their
     * collection: the name is the normalized one of the index — the spelling of the first
     * record in "source" order — and the values are joined with ", " in file order
     * (docs/spec.md, section 30.3).
     */
    public function testLinksPrintValuesAsLinks(): void
    {
        $resolver = $this->collectionResolver();

        self::assertSame(
            '<a href="/tags/php/">PHP</a>, <a href="/tags/tools/">tools</a>',
            $resolver->links('tags', $this->scope('blog/a')),
        );
        // "blog/b" spells the same value "php": the link still prints the name of the index.
        self::assertSame(
            '<a href="/tags/php/">PHP</a>',
            $resolver->links('tags', $this->scope('blog/b')),
        );
    }

    /**
     * Commas, line breaks and extra spaces read alike, empty entries are dropped — the one
     * parser of CollectionIndex::names() serves "/tags/" and "|links" (section 30.3, step 2).
     */
    public function testLinksReadSeparatorsLikeTheIndex(): void
    {
        $resolver = $this->collectionResolver([
            'content/blog/c/tags.md' => "  PHP ,,\ntools \n\n",
        ]);

        self::assertSame(
            '<a href="/tags/php/">PHP</a>, <a href="/tags/tools/">tools</a>',
            $resolver->links('tags', $this->scope('blog/c')),
        );
    }

    /**
     * The name of a value is escaped like any other text: "&" and "<" never become markup
     * (docs/spec.md, section 30.3, step 7).
     */
    public function testLinksEscapeTheNameOfAValue(): void
    {
        $resolver = $this->collectionResolver([
            'content/blog/c/tags.md' => "R&D, <b>bold</b>\n",
        ]);

        self::assertSame(
            '<a href="/tags/r-d/">R&amp;D</a>, <a href="/tags/b-bold-b/">&lt;b&gt;bold&lt;/b&gt;</a>',
            $resolver->links('tags', $this->scope('blog/c')),
        );
    }

    /**
     * A field of separators only has no values: an empty string, not an error (section 30.3,
     * step 8).
     */
    public function testLinksOfSeparatorsOnlyAreEmpty(): void
    {
        $resolver = $this->collectionResolver([
            'content/blog/c/tags.md' => ", ,\n,\n",
        ]);

        self::assertSame('', $resolver->links('tags', $this->scope('blog/c')));
    }

    /**
     * A value the index does not know — a record outside the "source" of the collection, or a
     * value that appeared a moment ago — stays plain text instead of a broken link
     * (docs/spec.md, section 30.3, step 9).
     */
    public function testLinksKeepAValueOutsideTheIndexAsText(): void
    {
        $resolver = $this->collectionResolver([
            'content/about/tags.md' => "rust, PHP\n",
        ]);

        self::assertSame(
            'rust, <a href="/tags/php/">PHP</a>',
            $resolver->links('tags', $this->scope('about')),
        );
    }

    /**
     * The link is converted like "dir.url" and "page.prev_url" (docs/spec.md, section 30.3,
     * step 6): "url_style: file" builds a relative link to "index.html", "base_path" is
     * prepended in the "absolute" style.
     */
    public function testLinksFollowTheLinkAddressing(): void
    {
        $file = $this->collectionResolver([], ["'url_style' => 'file',"]);
        $basePath = $this->collectionResolver([], ["'base_path' => '/my-site/',"]);

        self::assertSame(
            '<a href="../../tags/php/index.html">PHP</a>, <a href="../../tags/tools/index.html">tools</a>',
            $file->links('tags', $this->scope('blog/a')),
        );
        self::assertSame(
            '<a href="/my-site/tags/php/">PHP</a>, <a href="/my-site/tags/tools/">tools</a>',
            $basePath->links('tags', $this->scope('blog/a')),
        );
    }

    /**
     * The origin of the link is the page, not the item of a repeater (docs/spec.md, section
     * 30.4): the card reads the field of the record's directory, but the link is converted
     * from the page the card is rendered on, so every card of "/tags/php/page/2/" gets the
     * same prefix.
     */
    public function testLinksOfARepeaterItemUseTheAddressOfThePage(): void
    {
        $file = $this->collectionResolver([], ["'url_style' => 'file',"]);
        $item = $this->tree?->directory('blog/a');

        self::assertNotNull($item);

        $scope = new FieldScope($item, $item, 1, 2, pageUrl: '/tags/php/page/2/');

        self::assertSame(
            '<a href="../../../../tags/php/index.html">PHP</a>, <a href="../../../../tags/tools/index.html">tools</a>',
            $file->links('tags', $scope),
        );
    }

    /**
     * A language version keeps its values under the prefix of its language, and a value the
     * index does not know stays text there too (docs/spec.md, section 30.7).
     */
    public function testLinksCarryTheLanguagePrefix(): void
    {
        $resolver = $this->collectionResolver(
            ['content/blog/a/tags.de.md' => "PHP, Werkzeuge\n"],
            ["'languages' => ['en', 'de'],"],
        );

        self::assertSame(
            '<a href="/de/tags/php/">PHP</a>, Werkzeuge',
            $resolver->links('tags', $this->scope('de/blog/a')),
        );
    }

    /**
     * "|links" is available for a field of a directory only: a built-in value has neither a
     * collection nor a list of values (docs/spec.md, sections 30.2 and 30.5).
     */
    public function testLinksOfABuiltinValueThrows(): void
    {
        $resolver = $this->collectionResolver();

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('The filter "links" is not available for built-in value "dir.url".');

        $resolver->links('dir.url', $this->scope('blog/a'));
    }

    /**
     * The same for the built-in values of the page, of the site and of a repeat (section
     * 30.5): the filter refuses the name before it looks at any collection.
     */
    public function testLinksOfPageAndSiteValuesThrows(): void
    {
        $resolver = $this->collectionResolver();

        foreach (['page.value', 'site.title', 'now', 'item.index'] as $name) {
            try {
                $resolver->links($name, $this->scope('blog/a'));
            } catch (ForkGenException $error) {
                self::assertSame(
                    sprintf('The filter "links" is not available for built-in value "%s".', $name),
                    $error->getMessage(),
                );

                continue;
            }

            self::fail(sprintf('Expected a ForkGenException for "%s".', $name));
        }
    }

    /**
     * A field no collection claims has no pages to link to: the message points at "|text"
     * (docs/spec.md, section 30.5).
     */
    public function testLinksOfAFieldWithoutACollectionThrows(): void
    {
        $resolver = $this->collectionResolver();

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage(
            'Field "title" is not the "field" of any collection: use "|text" for plain text.',
        );

        $resolver->links('title', $this->scope('blog/a'));
    }

    /**
     * Two collections with the same field are ambiguous: the filter takes no argument, so the
     * message names both collections in a predictable order (docs/spec.md, section 30.5).
     */
    public function testLinksOfAnAmbiguousFieldThrows(): void
    {
        $resolver = $this->collectionResolver([], [], <<<'YAML'
            vars:
              base_url: https://example.test
            collections:
              themes:
                source: /blog/*
                field: tags
              tags:
                source: /blog/*
                field: tags
            routes:
              - path: /**
                blocks:
                  - { name: body }
            YAML);

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage(
            'Field "tags" is the "field" of collections "tags" and "themes": links are ambiguous.',
        );

        $resolver->links('tags', $this->scope('blog/a'));
    }

    /**
     * A collection without a route has no pages of values, so there is nothing to link to
     * (docs/spec.md, section 30.5).
     */
    public function testLinksOfACollectionWithoutARouteThrows(): void
    {
        $resolver = $this->collectionResolver([], [], <<<'YAML'
            vars:
              base_url: https://example.test
            collections:
              tags:
                source: /blog/*
                field: tags
            routes:
              - path: /**
                blocks:
                  - { name: body }
            YAML);

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage(
            'Collection "tags" has no route with "collection: tags": links cannot be built.',
        );

        $resolver->links('tags', $this->scope('blog/a'));
    }

    /**
     * A collection that groups dates has periods for values, not tags: "|links" refuses it
     * (docs/spec.md, sections 30.3 and 30.5).
     */
    public function testLinksOfAGroupingCollectionThrows(): void
    {
        $resolver = $this->collectionResolver(
            ['content/blog/a/date.md' => "2026-01-11\n"],
            [],
            <<<'YAML'
            vars:
              base_url: https://example.test
            collections:
              archive:
                source: /blog/*
                field: date
                group: month
            routes:
              - path: /**
                blocks:
                  - { name: body }
              - path: /archive/*/*
                collection: archive
                blocks:
                  - { name: posts, collection: archive, repeat: all }
            YAML,
        );

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage(
            'Collection "archive" groups dates: "|links" needs a value collection.',
        );

        $resolver->links('date', $this->scope('blog/a'));
    }

    /**
     * Without the index the filter cannot tell a value of the collection from a value outside
     * it, so it fails instead of printing a link to a page that may not exist (section 30.6).
     */
    public function testLinksWithoutTheIndexThrows(): void
    {
        $resolver = $this->collectionResolver(withIndex: false);

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage(
            'The filter "links" requires the collection index: none was built for this render.',
        );

        $resolver->links('tags', $this->scope('blog/a'));
    }

    /**
     * An image field of section 33 prints the tag with the size of the file itself, and its
     * text form is the URL of the file: the scheme knows the field by its file name alone,
     * without reading the picture (has() and known() do not open it).
     */
    public function testImageFieldRendersAnImgTagWithTheFileSize(): void
    {
        $this->write('site/content/blog/hello/title.md', 'Hello');
        $this->write('site/content/blog/hello/cover.png', self::bytes(self::PNG_2X3));
        $resolver = $this->resolver();
        $scope = $this->scope('blog/hello');

        self::assertTrue($resolver->has('cover', $scope));
        self::assertContains('cover', $resolver->known($scope));
        self::assertSame(
            '<img src="/blog/hello/cover.png" width="2" height="3" alt="" loading="lazy" decoding="async">',
            $resolver->html('cover', $scope),
        );
        self::assertSame('/blog/hello/cover.png', $resolver->text('cover', $scope));
        self::assertSame('/blog/hello/cover.png', $resolver->plainText('cover', $scope));
    }

    /**
     * The size comes from the file, whatever its format: JPEG, PNG, GIF and WebP are the
     * formats of section 33, and getimagesize() reads each of them without GD.
     *
     * @dataProvider imageFormats
     */
    public function testImageFieldReadsTheSizeOfEveryFormat(string $file, string $bytes, string $size): void
    {
        $this->write('site/content/blog/hello/title.md', 'Hello');
        $this->write('site/content/blog/hello/' . $file, self::bytes($bytes));
        $resolver = $this->resolver();

        self::assertSame(
            sprintf('<img src="/blog/hello/%s" width="%d" height="%d" alt="" loading="lazy" decoding="async">', $file, ...self::dimensions($size)),
            $resolver->html('cover', $this->scope('blog/hello')),
        );
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function imageFormats(): iterable
    {
        yield 'jpeg' => ['cover.jpg', self::JPEG_1X1, '1x1'];
        yield 'png' => ['cover.png', self::PNG_2X3, '2x3'];
        yield 'gif' => ['cover.gif', self::GIF_1X1, '1x1'];
        yield 'webp' => ['cover.webp', self::WEBP_1X1, '1x1'];
    }

    /**
     * The URL of an image is converted from the page address, like "dir.url" (section 22):
     * the same field under "relative", "base_path" and "file", where a file URL gets no
     * "index.html" (section 22.5).
     */
    public function testImageFieldFollowsTheLinkAddressing(): void
    {
        $this->write('site/content/blog/hello/title.md', 'Hello');
        $this->write('site/content/blog/hello/cover.png', self::bytes(self::PNG_2X3));
        $this->write('site/content/about/title.md', 'About');

        $relative = $this->resolver([], ["'url_style' => 'relative',"]);
        $file = $this->resolver([], ["'url_style' => 'file',"]);
        $prefixed = $this->resolver([], ["'base_path' => '/my-site/',"]);

        $page = $this->scope('blog/hello', 'about');

        self::assertSame(
            '<img src="../blog/hello/cover.png" width="2" height="3" alt="" loading="lazy" decoding="async">',
            $relative->html('cover', $page),
        );
        self::assertSame('../blog/hello/cover.png', $relative->text('cover', $page));

        self::assertSame(
            '<img src="../../blog/hello/cover.png" width="2" height="3" alt="" loading="lazy" decoding="async">',
            $file->html('cover', $this->scope('blog/hello')),
        );

        self::assertSame(
            '<img src="/my-site/blog/hello/cover.png" width="2" height="3" alt="" loading="lazy" decoding="async">',
            $prefixed->html('cover', $page),
        );
    }

    /**
     * A card of a repeater prints the image of its item directory, but the address is still
     * counted from the page: the same rule as for "|links" (section 30.4).
     */
    public function testImageFieldOfARepeaterItemUsesThePageAddress(): void
    {
        $this->write('site/content/blog/title.md', 'Blog');
        $this->write('site/content/blog/a/title.md', 'A');
        $this->write('site/content/blog/a/cover.png', self::bytes(self::PNG_2X3));
        $resolver = $this->resolver([], ["'url_style' => 'relative',"]);

        self::assertSame(
            '<img src="../blog/a/cover.png" width="2" height="3" alt="" loading="lazy" decoding="async">',
            $resolver->html('cover', $this->scope('blog/a', 'blog', 1, 2)),
        );
    }

    /**
     * A language version keeps the image under its prefix (section 27.8): the file is copied
     * with the assets of the mirror, and the tag points at the copy of its own version.
     */
    public function testImageFieldCarriesTheLanguagePrefix(): void
    {
        $this->write('site/content/blog/hello/title.md', 'Hello');
        $this->write('site/content/blog/hello/title.de.md', 'Hallo');
        $this->write('site/content/blog/hello/cover.png', self::bytes(self::PNG_2X3));
        $resolver = $this->resolver([], ["'languages' => ['en', 'de'],"]);
        $scope = $this->scope('de/blog/hello');

        self::assertTrue($resolver->has('cover', $scope));
        self::assertSame(
            '<img src="/de/blog/hello/cover.png" width="2" height="3" alt="" loading="lazy" decoding="async">',
            $resolver->html('cover', $scope),
        );
        self::assertSame('/de/blog/hello/cover.png', $resolver->text('cover', $scope));
    }

    /**
     * A file that is not a readable image fails the page whose template prints it, not the
     * tree: the field is known by its name, and its bytes are read only by the render
     * (section 33.4).
     */
    public function testABrokenImageFailsWhenTheTemplatePrintsIt(): void
    {
        $this->write('site/content/blog/hello/title.md', 'Hello');
        $this->write('site/content/blog/hello/cover.jpg', 'not a jpeg');
        $resolver = $this->resolver();
        $scope = $this->scope('blog/hello');

        self::assertTrue($resolver->has('cover', $scope));

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Image "content/blog/hello/cover.jpg" is not a readable image file.');

        $resolver->html('cover', $scope);
    }

    /**
     * An image has no values to link: "|links" refuses it like a built-in value (section 33.5).
     */
    public function testLinksOfAnImageFieldThrows(): void
    {
        $resolver = $this->collectionResolver([
            'content/blog/a/cover.png' => self::bytes(self::PNG_2X3),
        ]);

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage(
            'Field "cover" is an image: the filter "links" needs a value field.',
        );

        $resolver->links('cover', $this->scope('blog/a'));
    }

    /**
     * The "alt" of an image field comes from the text field "alt" of the same directory
     * (docs/spec.md, section 33.3): tags are stripped, line breaks and runs of spaces become
     * one space. "{{ alt }}" in the figcaption of a frame is that same field.
     */
    public function testImageAltComesFromTheAltField(): void
    {
        $this->write('site/content/blog/hello/title.md', 'Hello');
        $this->write('site/content/blog/hello/cover.png', self::bytes(self::PNG_2X3));
        $this->write('site/content/blog/hello/alt.md', "A **sunny**\nmorning\n");
        $resolver = $this->resolver();

        self::assertSame(
            '<img src="/blog/hello/cover.png" width="2" height="3" alt="A sunny morning" loading="lazy" decoding="async">',
            $resolver->html('cover', $this->scope('blog/hello')),
        );
        self::assertSame(
            "<p>A <strong>sunny</strong>\nmorning</p>\n",
            $resolver->html('alt', $this->scope('blog/hello')),
        );
    }

    /**
     * "<name>-alt" wins over "alt" (section 33.3): a directory with two pictures keeps one
     * description for all ("alt.md") or one per picture ("cover-alt.md", "hero-alt.md").
     */
    public function testCoverAltWinsOverAlt(): void
    {
        $this->write('site/content/blog/hello/title.md', 'Hello');
        $this->write('site/content/blog/hello/cover.png', self::bytes(self::PNG_2X3));
        $this->write('site/content/blog/hello/alt.md', 'Shared description');
        $this->write('site/content/blog/hello/cover-alt.md', 'Cover description');
        $resolver = $this->resolver();
        $scope = $this->scope('blog/hello');

        self::assertStringContainsString(
            'alt="Cover description" loading="lazy" decoding="async">',
            $resolver->html('cover', $scope),
        );
    }

    /**
     * The description is plain text escaped for the attribute: entities are decoded, then
     * "& < > \"" are escaped again, so no markup can leave the attribute.
     */
    public function testImageAltIsEscapedAndCollapsed(): void
    {
        $this->write('site/content/blog/hello/title.md', 'Hello');
        $this->write('site/content/blog/hello/cover.png', self::bytes(self::PNG_2X3));
        $this->write('site/content/blog/hello/alt.txt', "Tom & \"Jerry\" <b>  \n  friend\n");
        $resolver = $this->resolver();

        self::assertStringContainsString(
            'alt="Tom &amp; &quot;Jerry&quot; &lt;b&gt; friend" loading="lazy" decoding="async">',
            $resolver->html('cover', $this->scope('blog/hello')),
        );
    }

    /**
     * A fenced div named "alt" (or "<name>-alt") is a text field too (section 6.4): the
     * description lives in the article body next to the picture.
     */
    public function testImageAltFallsBackToAFencedDiv(): void
    {
        $this->write('site/content/blog/hello/title.md', 'Hello');
        $this->write('site/content/blog/hello/cover.png', self::bytes(self::PNG_2X3));
        $this->write('site/content/blog/hello/body.md', "::: alt\nInner *text*\n:::\n");
        $resolver = $this->resolver();

        self::assertStringContainsString(
            'alt="Inner text" loading="lazy" decoding="async">',
            $resolver->html('cover', $this->scope('blog/hello')),
        );
    }

    /**
     * An image qualifies as a description only as a text field: "cover-alt.jpg" is an image
     * field of its own (section 33.2), never the "alt" of "cover.png". "alt" is empty when
     * the directory has no description at all.
     */
    public function testImageAltIgnoresImageFields(): void
    {
        $this->write('site/content/blog/hello/title.md', 'Hello');
        $this->write('site/content/blog/hello/cover.png', self::bytes(self::PNG_2X3));
        $this->write('site/content/blog/hello/cover-alt.jpg', 'not a jpeg');
        $resolver = $this->resolver();

        self::assertSame(
            '<img src="/blog/hello/cover.png" width="2" height="3" alt="" loading="lazy" decoding="async">',
            $resolver->html('cover', $this->scope('blog/hello')),
        );

        $this->write('site/content/blog/hello/alt.md', 'Real description');
        $resolver = $this->resolver();

        self::assertStringContainsString(
            'alt="Real description" loading="lazy" decoding="async">',
            $resolver->html('cover', $this->scope('blog/hello')),
        );
    }

    /**
     * The language rules of section 27.6 apply to the description: the translation of the
     * scope language wins, the base field is the fallback, and "<name>-alt" still comes
     * before "alt".
     */
    public function testImageAltFollowsTheLanguages(): void
    {
        $this->write('site/content/blog/hello/title.md', 'Hello');
        $this->write('site/content/blog/hello/title.de.md', 'Hallo');
        $this->write('site/content/blog/hello/cover.png', self::bytes(self::PNG_2X3));
        $this->write('site/content/blog/hello/alt.md', 'Base description');
        $resolver = $this->resolver([], ["'languages' => ['en', 'de'],"]);

        self::assertStringContainsString(
            'alt="Base description" loading="lazy" decoding="async">',
            $resolver->html('cover', $this->scope('de/blog/hello')),
        );

        $this->write('site/content/blog/hello/alt.de.md', 'Deutsche Beschreibung');
        $resolver = $this->resolver([], ["'languages' => ['en', 'de'],"]);

        self::assertStringContainsString(
            'alt="Deutsche Beschreibung" loading="lazy" decoding="async">',
            $resolver->html('cover', $this->scope('de/blog/hello')),
        );

        $this->write('site/content/blog/hello/cover-alt.de.md', 'Titelbild');
        $resolver = $this->resolver([], ["'languages' => ['en', 'de'],"]);

        self::assertStringContainsString(
            'alt="Titelbild" loading="lazy" decoding="async">',
            $resolver->html('cover', $this->scope('de/blog/hello')),
        );
        self::assertStringContainsString(
            'alt="Base description" loading="lazy" decoding="async">',
            $resolver->html('cover', $this->scope('blog/hello')),
        );
    }

    /**
     * An image of a repeater item takes the description of the item directory: every frame
     * of a gallery carries its own "alt.md".
     */
    public function testImageAltOfARepeaterItemComesFromItsDirectory(): void
    {
        $this->write('site/content/blog/title.md', 'Blog');
        $this->write('site/content/blog/a/title.md', 'A');
        $this->write('site/content/blog/a/cover.png', self::bytes(self::PNG_2X3));
        $this->write('site/content/blog/a/alt.md', 'Picture A');
        $this->write('site/content/blog/b/title.md', 'B');
        $this->write('site/content/blog/b/cover.png', self::bytes(self::PNG_2X3));
        $this->write('site/content/blog/b/alt.md', 'Picture B');
        $resolver = $this->resolver();

        self::assertStringContainsString(
            'alt="Picture A" loading="lazy" decoding="async">',
            $resolver->html('cover', $this->scope('blog/a', 'blog', 1, 2)),
        );
        self::assertStringContainsString(
            'alt="Picture B" loading="lazy" decoding="async">',
            $resolver->html('cover', $this->scope('blog/b', 'blog', 2, 2)),
        );
    }

    /**
     * Bytes of a test image from its base64 form of the constants of the class.
     */
    private static function bytes(string $base64): string
    {
        return base64_decode($base64, true) ?: '';
    }

    /**
     * @return array{int, int}
     */
    private static function dimensions(string $size): array
    {
        [$width, $height] = explode('x', $size);

        return [(int) $width, (int) $height];
    }

    /**
     * Site with a tags collection and the pages of its values (docs/spec.md, section 26.4):
     * "blog/a" carries "PHP" and "tools", "blog/b" spells the same first value "php", so the
     * normalized name of that value is the spelling of the first record in "source" order.
     *
     * @param array<string, string> $files  relative to "site/" => contents, written with the
     *                                      base content of the site (section 30)
     * @param list<string>          $config extra config lines
     * @param string|null           $routes routes.yaml; null is the tags site of the helper
     * @param bool                  $withIndex false builds the resolver without the index
     */
    private function collectionResolver(
        array $files = [],
        array $config = [],
        ?string $routes = null,
        bool $withIndex = true,
    ): FieldResolver {
        $this->write('site/content/blog/a/title.md', 'Hello');
        $this->write('site/content/blog/a/tags.md', 'PHP, tools');
        $this->write('site/content/blog/b/tags.md', 'php');

        foreach ($files as $relative => $contents) {
            $this->write('site/' . $relative, $contents);
        }

        $this->directory('site/content');
        $this->directory('site/templates');

        $lines = [
            "'content_dir' => __DIR__ . '/content',",
            "'templates_dir' => __DIR__ . '/templates',",
            "'output_dir' => __DIR__ . '/../build',",
        ];

        foreach ($config as $line) {
            $lines[] = $line;
        }

        $this->write('site/config.php', "<?php\n\nreturn [\n    " . implode("\n    ", $lines) . "\n];\n");
        $this->write('site/routes.yaml', $routes ?? <<<'YAML'
            vars:
              base_url: https://example.test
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

        $config = SiteConfig::fromFile($this->path('site/config.php'));
        $schema = (new SchemaLoader($config))->load();
        $this->tree = (new SiteTreeLoader($config))->load($schema);

        return new FieldResolver(
            $config,
            $schema,
            '2026-01-15T00:00:00Z',
            collections: $withIndex ? $this->tree->collections : null,
        );
    }

    private function collectionScope(string $slug, ?Page $page = null): FieldScope
    {
        self::assertNotNull($this->tree);

        $directory = $this->tree->directory('tags/' . $slug);
        self::assertNotNull($directory);

        return new FieldScope(
            $directory,
            $directory,
            pageUrl: '/tags/' . $slug . '/',
            page: $page,
        );
    }

    /**
     * @param list<string> $env     names of the "env" allowlist
     * @param list<string> $config  extra config lines
     * @param string|null  $baseUrl value of "base_url" in the vars; null leaves the var out
     */
    private function resolver(
        array $env = [],
        array $config = [],
        ?string $baseUrl = 'https://example.test',
    ): FieldResolver {
        $this->directory('site/content');
        $this->directory('site/templates');

        $vars = "vars:\n  title: ForkGen demo\n  author:\n    name: Sergey\n  published: true\n";

        if ($baseUrl !== null) {
            $vars .= '  base_url: ' . $baseUrl . "\n";
        }

        $this->write('site/routes.yaml', $vars . <<<'YAML'

            routes:
              - path: /
                blocks:
                  - { name: body }
              - path: /about
                blocks:
                  - { name: body }
              - path: /blog/**
                blocks:
                  - { name: body }
            YAML);

        $lines = [
            "'content_dir' => __DIR__ . '/content',",
            "'templates_dir' => __DIR__ . '/templates',",
            "'output_dir' => __DIR__ . '/../build',",
            "'env' => " . var_export($env, true) . ',',
        ];

        foreach ($config as $line) {
            $lines[] = $line;
        }

        $this->write('site/config.php', "<?php\n\nreturn [\n    " . implode("\n    ", $lines) . "\n];\n");

        $config = SiteConfig::fromFile($this->path('site/config.php'));
        $schema = (new SchemaLoader($config))->load();
        $this->tree = (new SiteTreeLoader($config))->load($schema);

        return new FieldResolver($config, $schema, '2026-01-15T00:00:00Z', collections: $this->tree->collections);
    }

    private function scope(
        string $directory,
        ?string $page = null,
        ?int $index = null,
        ?int $count = null,
        ?Pagination $pagination = null,
        ?Page $pageObject = null,
    ): FieldScope {
        self::assertNotNull($this->tree);

        $blockDirectory = $this->tree->directory($directory);
        $pageDirectory = $this->tree->directory($page ?? $directory);

        self::assertNotNull($blockDirectory);
        self::assertNotNull($pageDirectory);

        return new FieldScope(
            $blockDirectory,
            $pageDirectory,
            $index,
            $count,
            $pagination,
            page: $pageObject,
        );
    }

    private function directory(string $relative): string
    {
        $directory = $this->path($relative);

        if (!is_dir($directory)) {
            mkdir($directory, 0777, true);
        }

        return $directory;
    }

    private function path(string $relative): string
    {
        return $this->temporaryDirectory() . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
    }
}
