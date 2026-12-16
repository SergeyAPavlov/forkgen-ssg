<?php

declare(strict_types=1);

namespace ForkGen\Tests\Generate;

use ForkGen\Config\SiteConfig;
use ForkGen\Config\UrlStyle;
use ForkGen\Content\Data;
use ForkGen\Content\Page;
use ForkGen\Content\SiteTreeLoader;
use ForkGen\Generate\PageFingerprint;
use ForkGen\Hook\Asset;
use ForkGen\Hook\FieldText;
use ForkGen\Hook\Hooks;
use ForkGen\Hook\PageResult;
use ForkGen\Log\Logger;
use ForkGen\Schema\SchemaLoader;
use ForkGen\Tests\Support\TempDirectory;
use PHPUnit\Framework\TestCase;

/**
 * Content key of docs/spec.md, section 19.3: the key covers the page fields, the block
 * sources, the repeater items, the templates with their include closure and routes.yaml;
 * pages that render the build moment get no key at all.
 */
final class PageFingerprintTest extends TestCase
{
    use TempDirectory;

    protected function tearDown(): void
    {
        $this->cleanupTemporaryDirectory();
    }

    public function testKeyIsStableAndFollowsThePageFields(): void
    {
        $this->writeSite();

        $first = $this->fingerprintOf('blog/hello');

        self::assertTrue($first['cacheable']);
        self::assertSame(64, strlen($first['key']));
        self::assertSame($first, $this->fingerprintOf('blog/hello'));

        $this->write('content/blog/hello/title.md', "# Hello again\n");

        self::assertNotSame($first['key'], $this->fingerprintOf('blog/hello')['key']);
    }

    public function testKeyCoversTheIncludeClosure(): void
    {
        $this->writeSite();

        $before = $this->fingerprintOf('blog/hello')['key'];

        $this->write('templates/partials/site-nav.html', '<nav>changed</nav>');

        self::assertNotSame($before, $this->fingerprintOf('blog/hello')['key']);
    }

    public function testKeyCoversRoutesAndUsedTemplatesOnly(): void
    {
        $this->writeSite();

        $before = $this->fingerprintOf('blog/hello')['key'];

        $this->write('templates/unused.html', 'unused');

        self::assertSame($before, $this->fingerprintOf('blog/hello')['key']);

        $this->write('routes.yaml', $this->read('routes.yaml') . "\n# changed\n");

        self::assertNotSame($before, $this->fingerprintOf('blog/hello')['key']);
    }

    public function testKeyCoversRepeaterItems(): void
    {
        $this->writeSite();

        $before = $this->fingerprintOf('blog')['key'];

        $this->write('content/blog/bye/title.md', "# Bye again\n");

        $after = $this->fingerprintOf('blog')['key'];

        self::assertNotSame($before, $after);

        $this->write('content/blog/extra/title.md', "# Extra\n");

        self::assertNotSame($after, $this->fingerprintOf('blog')['key']);
    }

    public function testPagesThatRenderNowAreNotCacheable(): void
    {
        $this->writeSite();
        $this->write('templates/page.html', '{{ now }}');

        self::assertFalse($this->fingerprintOf('blog/hello')['cacheable']);
    }

    public function testPagesThatRenderADirectoryMtimeAreNotCacheable(): void
    {
        $this->writeSite();
        $this->write('templates/item.html', '{{ dir.mtime|text }}');

        self::assertFalse($this->fingerprintOf('blog')['cacheable']);
        self::assertTrue($this->fingerprintOf('blog/hello')['cacheable']);
    }

    public function testRepeaterSortedByMtimeIsNotCacheable(): void
    {
        $this->writeSite();
        $this->write('routes.yaml', <<<'YAML'
            vars:
              title: Test
            routes:
              - path: /blog
                blocks:
                  - name: posts
                    path: "[]"
                    repeat: all
                    template: item
                    sort: dir.mtime
              - path: /**
                blocks:
                  - { name: hero, template: page }
            YAML);

        self::assertFalse($this->fingerprintOf('blog')['cacheable']);
        self::assertTrue($this->fingerprintOf('about')['cacheable']);
    }

    /**
     * The link addressing of section 22 changes the HTML of every page, so it has to
     * change the content key; otherwise a rebuild after switching "url_style" would
     * reuse pages in the old form.
     */
    public function testKeyCoversTheLinkAddressing(): void
    {
        $this->writeSite();

        $absolute = $this->fingerprintOf('blog/hello')['key'];
        $relative = $this->fingerprintOf('blog/hello', UrlStyle::Relative)['key'];
        $file = $this->fingerprintOf('blog/hello', UrlStyle::File)['key'];
        $basePath = $this->fingerprintOf('blog/hello', UrlStyle::Absolute, '/my-site/')['key'];

        self::assertSame($absolute, $this->fingerprintOf('blog/hello')['key']);
        self::assertNotSame($absolute, $relative);
        self::assertNotSame($absolute, $file);
        self::assertNotSame($absolute, $basePath);
    }

    /**
     * The name of "assets_dir" is the URL segment of "site.assets_url", so renaming the
     * directory changes the HTML and must change the key (docs/spec.md, sections 19.3
     * and 22.4).
     */
    public function testKeyCoversTheAssetsName(): void
    {
        $this->writeSite();

        $without = $this->fingerprintOf('blog/hello')['key'];
        $static = $this->fingerprintOf('blog/hello', assetsDir: 'static')['key'];
        $media = $this->fingerprintOf('blog/hello', assetsDir: 'media')['key'];

        self::assertSame($static, $this->fingerprintOf('blog/hello', assetsDir: 'static')['key']);
        self::assertNotSame($without, $static);
        self::assertNotSame($static, $media);
    }

    /**
     * Values of the "env" allowlist are read by the render, so they belong to the content
     * key (docs/spec.md, section 23.3): changing a value rebuilds the page without
     * "--clean", and a variable outside the allowlist never changes the key.
     */
    public function testKeyCoversTheAllowlistedEnvironment(): void
    {
        $this->writeSite();

        putenv('FORKGEN_KEY_ENV=one');

        try {
            $before = $this->fingerprintOf('blog/hello', env: ['FORKGEN_KEY_ENV'])['key'];

            self::assertSame($before, $this->fingerprintOf('blog/hello', env: ['FORKGEN_KEY_ENV'])['key']);

            putenv('FORKGEN_KEY_ENV=two');

            self::assertNotSame($before, $this->fingerprintOf('blog/hello', env: ['FORKGEN_KEY_ENV'])['key']);

            $without = $this->fingerprintOf('blog/hello')['key'];

            putenv('FORKGEN_KEY_ENV=three');

            self::assertSame($without, $this->fingerprintOf('blog/hello')['key']);
        } finally {
            putenv('FORKGEN_KEY_ENV');
        }
    }

    /**
     * A variable of the allowlist that is not set is marked "unset" in the material, so
     * setting it later changes the key as well.
     */
    public function testKeyCoversAnAllowlistedVariableThatAppears(): void
    {
        $this->writeSite();
        putenv('FORKGEN_UNSET_KEY_ENV');

        try {
            $unset = $this->fingerprintOf('blog/hello', env: ['FORKGEN_UNSET_KEY_ENV'])['key'];

            putenv('FORKGEN_UNSET_KEY_ENV=value');

            self::assertNotSame($unset, $this->fingerprintOf('blog/hello', env: ['FORKGEN_UNSET_KEY_ENV'])['key']);
        } finally {
            putenv('FORKGEN_UNSET_KEY_ENV');
        }
    }

    /**
     * Two values of one collection keep different keys even when they share a record: the
     * material names the value, and the key stays stable while the content does not change
     * (docs/spec.md, section 26.8).
     */
    public function testKeysOfTwoValuesOfOneCollectionDiffer(): void
    {
        $this->writeSite();

        $php = $this->fingerprintOf('tags/php');
        $tools = $this->fingerprintOf('tags/tools');

        self::assertTrue($php['cacheable']);
        self::assertSame($php, $this->fingerprintOf('tags/php'));
        self::assertNotSame($php['key'], $tools['key']);
        // 12 since the hooks of section 36 and the data files of section 37 are material of every page
        self::assertSame(12, PageFingerprint::VERSION);
    }

    /**
     * A record that leaves one value and joins another changes both pages: the material is
     * computed from the current index, so no "--clean" is needed (docs/spec.md, section 26.8).
     */
    public function testEditingTheValueFieldChangesTheOldAndTheNewValue(): void
    {
        $this->writeSite();

        $php = $this->fingerprintOf('tags/php')['key'];
        $tools = $this->fingerprintOf('tags/tools')['key'];

        $this->write('content/blog/hello/tags.md', "tools\n");

        self::assertNotSame($php, $this->fingerprintOf('tags/php')['key']);
        self::assertNotSame($tools, $this->fingerprintOf('tags/tools')['key']);
    }

    /**
     * The page that lists the values names every record of every value in its material: a
     * record that joins a value rebuilds the index, while an edit of a record body does not,
     * because the index reads the names and the count only (docs/spec.md, section 26.8).
     */
    public function testKeyOfAValueListingCoversTheRecordsOfTheValues(): void
    {
        $this->writeSite();

        $index = $this->fingerprintOf('tags')['key'];

        $this->write('content/blog/newcomer/title.md', "# Newcomer\n");
        $this->write('content/blog/newcomer/tags.md', "php\n");

        $afterJoin = $this->fingerprintOf('tags')['key'];

        self::assertNotSame($index, $afterJoin);

        $value = $this->fingerprintOf('tags/php')['key'];

        $this->write('content/blog/newcomer/body.md', "Newcomer text\n");

        self::assertSame($afterJoin, $this->fingerprintOf('tags')['key']);
        self::assertNotSame($value, $this->fingerprintOf('tags/php')['key']);
    }

    /**
     * A declared value has no records (section 26.4), so "page.value" is the only material of
     * its page: renaming the value without changing the slug rebuilds it (section 26.8).
     */
    public function testKeyOfADeclaredValueCoversItsSpelling(): void
    {
        $this->writeSite('"PHP 8"');

        $before = $this->fingerprintOf('tags/php-8')['key'];

        $this->writeSite('php-8');

        self::assertNotSame($before, $this->fingerprintOf('tags/php-8')['key']);
    }

    /**
     * A site block is rendered on every page (section 32), so the field its "where" reads is
     * material of every page: editing the "menu" field of one directory rebuilds the site.
     */
    public function testEditingTheMenuFieldRebuildsEveryPage(): void
    {
        $this->writeMenuSite();

        $before = $this->fingerprintOf('blog/hello')['key'];

        $this->write('content/about/menu.md', "# About us\n");

        self::assertNotSame($before, $this->fingerprintOf('blog/hello')['key']);
        self::assertNotSame($before, $this->fingerprintOf('about')['key']);
    }

    /**
     * The material of a site block is the fields it can read, not the whole directory: editing
     * the title of a menu directory rebuilds the page of that title only. A field the item
     * template starts to name becomes material at once.
     */
    public function testKeyOfASiteBlockCoversOnlyTheFieldsItReads(): void
    {
        $this->writeMenuSite();

        $before = $this->fingerprintOf('blog/hello')['key'];

        $this->write('content/about/title.md', "# About again\n");

        self::assertSame($before, $this->fingerprintOf('blog/hello')['key']);

        $this->write('templates/menu-item.html', '<a href="{{ dir.url }}">{{ title|text }}</a>');

        $named = $this->fingerprintOf('blog/hello')['key'];

        self::assertNotSame($before, $named);

        $this->write('content/about/title.md', "# About third\n");

        self::assertNotSame($named, $this->fingerprintOf('blog/hello')['key']);
    }

    /**
     * A directory joins the candidates of a site block only when it has the filter field: a
     * new directory without "menu.md" changes no key, adding "menu.md" to it changes every
     * key. A markdown field of such a directory still counts, because the filter field may
     * live in a fenced div of it (section 6.4) and the fingerprint does not parse markdown.
     */
    public function testKeyFollowsTheMenuDirectories(): void
    {
        $this->writeMenuSite();

        $before = $this->fingerprintOf('blog/hello')['key'];

        $this->write('content/shop/title.html', 'Shop');

        self::assertSame($before, $this->fingerprintOf('blog/hello')['key']);

        $this->write('content/shop/details.md', "Details\n");

        self::assertNotSame($before, $this->fingerprintOf('blog/hello')['key']);

        $this->write('content/shop/menu.md', "# Shop\n");

        self::assertNotSame($before, $this->fingerprintOf('blog/hello')['key']);
    }

    /**
     * A site block template that renders the build moment cannot be predicted from content,
     * like any other template (sections 19.3 and 32).
     */
    public function testSiteBlockThatRendersNowIsNotCacheable(): void
    {
        $this->writeMenuSite();
        $this->write('templates/menu-item.html', '{{ now }}');

        self::assertFalse($this->fingerprintOf('blog/hello')['cacheable']);
    }

    /**
     * The "|links" filter prints a link only for a value the collection index knows, so the
     * composition of a collection decides the HTML (docs/spec.md, section 30.6): a record that
     * joins a value turns the plain text of a page into a link and rebuilds it, while a page
     * whose values were in the index all along keeps its key.
     */
    public function testKeyCoversTheCollectionCompositionBehindTheLinksFilter(): void
    {
        $this->writeSite();
        $this->write('templates/page.html', '{{ tags|links }}');
        $this->write('content/about/tags.md', "rust\n");

        $linked = $this->fingerprintOf('blog/hello')['key'];
        $plain = $this->fingerprintOf('about')['key'];

        $this->write('content/blog/extra/tags.md', "php\n");

        // "php" and "tools" were values of the collection already: no line of "blog/hello"
        // changed, so the page stays cached.
        self::assertSame($linked, $this->fingerprintOf('blog/hello')['key']);

        $this->write('content/blog/rust/tags.md', "rust\n");

        // "rust" now has a record: "links tags rust out" became "links tags rust in".
        self::assertNotSame($plain, $this->fingerprintOf('about')['key']);
        self::assertSame($linked, $this->fingerprintOf('blog/hello')['key']);
    }

    /**
     * An image field is a field of its directory (docs/spec.md, section 33): the hash of the
     * picture is part of the material of every page that reads the directory, so replacing
     * the file or its size changes the key without a line of its own.
     */
    public function testEditingAnImageFieldChangesTheKey(): void
    {
        $this->writeSite();
        $this->write('content/blog/hello/cover.jpg', 'jpeg');

        $before = $this->fingerprintOf('blog/hello')['key'];

        self::assertSame($before, $this->fingerprintOf('blog/hello')['key']);

        $this->write('content/blog/hello/cover.jpg', 'other jpeg');

        self::assertNotSame($before, $this->fingerprintOf('blog/hello')['key']);
    }

    /**
     * The "alt" of an image field is the text field "<name>-alt" or "alt" of the same
     * directory (docs/spec.md, section 33.3): the route block hashes every field of its
     * directory, but a site block hashes only the fields its item template names, so the two
     * description names of an image it prints are added to the material of the item.
     */
    public function testKeyOfASiteBlockCoversTheAltOfAnImageField(): void
    {
        $this->writeMenuSite();
        $this->write('templates/menu-item.html', '{{ cover }}');
        $this->write('content/about/cover.jpg', 'jpeg');
        $this->write('content/about/alt.md', 'About picture');

        $before = $this->fingerprintOf('blog/hello')['key'];

        $this->write('content/about/alt.md', 'About picture again');

        self::assertNotSame($before, $this->fingerprintOf('blog/hello')['key']);

        $withAlt = $this->fingerprintOf('blog/hello')['key'];

        $this->write('content/about/cover-alt.md', 'Cover of about');

        self::assertNotSame($withAlt, $this->fingerprintOf('blog/hello')['key']);
    }

    /**
     * "dir.count" of an ordinary directory counts its direct subdirectories (docs/spec.md,
     * section 8): an empty subdirectory has no field to hash, so a page whose templates print
     * the value adds the names of the children to the material. A page that never counts them
     * keeps its key when a subdirectory appears.
     */
    public function testKeyCoversTheSubdirectoriesTheTemplateCounts(): void
    {
        $this->writeSite();

        $before = $this->fingerprintOf('about')['key'];

        $this->write('content/about/notes/note.md', "A note\n");

        self::assertSame($before, $this->fingerprintOf('about')['key']);

        $this->write('templates/page.html', '{{ dir.count }}');
        $counted = $this->fingerprintOf('about')['key'];

        $this->write('content/about/more/note.md', "More\n");

        self::assertNotSame($counted, $this->fingerprintOf('about')['key']);
    }

    /**
     * A site block whose item template counts subdirectories depends on them as well: the
     * "children" lines of every item are material of every page that renders the block.
     */
    public function testKeyOfASiteBlockCoversTheSubdirectoriesItCounts(): void
    {
        $this->writeMenuSite();
        $this->write('templates/menu-item.html', '{{ dir.count }}');

        $before = $this->fingerprintOf('blog/hello')['key'];

        $this->write('content/about/sub/note.md', "Sub\n");

        self::assertNotSame($before, $this->fingerprintOf('blog/hello')['key']);
    }

    /**
     * A "children" submenu (section 35) repeats the subdirectories of an item and is rendered
     * on every page, so the fields its item template names are material of every page too:
     * editing "href.md" of a sub-item rebuilds the site, editing a title it never names keeps
     * every key. A sub-item joins the candidates when it has the filter field, and a submenu
     * template is a template of the block.
     */
    public function testKeyOfASiteBlockFollowsTheSubmenu(): void
    {
        $this->writeChildrenMenuSite();

        $before = $this->fingerprintOf('blog/hello')['key'];

        $this->write('content/_menu/docs/install/title.md', "# Install again\n");

        self::assertSame($before, $this->fingerprintOf('blog/hello')['key']);

        $this->write('content/_menu/docs/install/href.md', "/install-again/\n");

        self::assertNotSame($before, $this->fingerprintOf('blog/hello')['key']);

        $withHref = $this->fingerprintOf('blog/hello')['key'];

        $this->write('content/_menu/docs/extra/note.txt', 'A note');

        self::assertSame($withHref, $this->fingerprintOf('blog/hello')['key']);

        $this->write('content/_menu/docs/extra/menu.md', "Extra\n");

        self::assertNotSame($withHref, $this->fingerprintOf('blog/hello')['key']);

        $withItem = $this->fingerprintOf('blog/hello')['key'];

        $this->write('templates/menu-group.html', '<details><summary>{{ menu|text }}</summary>{{ items }}</details>');

        self::assertNotSame($withItem, $this->fingerprintOf('blog/hello')['key']);
    }

    /**
     * A submenu sorted by "dir.mtime" renders the build moment like any repeater (sections
     * 19.3 and 35): the page is not cacheable.
     */
    public function testSubmenuSortedByMtimeIsNotCacheable(): void
    {
        $this->writeChildrenMenuSite('dir.mtime');

        self::assertFalse($this->fingerprintOf('blog/hello')['cacheable']);
    }

    /**
     * The description fields of an image field are ordinary fields of the directory of a
     * route block (section 33.3): editing "alt.md" or "cover-alt.md" rebuilds the page.
     */
    public function testEditingTheAltFieldChangesTheKey(): void
    {
        $this->writeSite();
        $this->write('content/blog/hello/cover.jpg', 'jpeg');
        $this->write('content/blog/hello/alt.md', 'Hello picture');

        $before = $this->fingerprintOf('blog/hello')['key'];

        $this->write('content/blog/hello/alt.md', 'Hello picture again');

        self::assertNotSame($before, $this->fingerprintOf('blog/hello')['key']);

        $withAlt = $this->fingerprintOf('blog/hello')['key'];

        $this->write('content/blog/hello/cover-alt.md', 'Cover of hello');

        self::assertNotSame($withAlt, $this->fingerprintOf('blog/hello')['key']);
    }

    /**
     * The hooks of section 36 are material of every page: the hash of each hook file enters
     * the key, so editing "field_text" or "page_rendered" rebuilds the site. "after_build"
     * writes nothing into a page and has no line: its presence does not change the key
     * (docs/spec.md, section 36.7).
     */
    public function testKeyCoversTheHookFiles(): void
    {
        $this->writeSite();

        $plain = $this->fingerprintOf('blog/hello')['key'];
        $fieldText = $this->fingerprintOf('blog/hello', hooks: $this->hooks('h1'))['key'];
        $pageRendered = $this->fingerprintOf('blog/hello', hooks: $this->hooks('h1', 'h2'))['key'];

        self::assertNotSame($plain, $fieldText);
        self::assertNotSame($fieldText, $pageRendered);
        // another hash of the same hook file is another value of the material
        self::assertNotSame($fieldText, $this->fingerprintOf('blog/hello', hooks: $this->hooks('h3'))['key']);
        // "after_build" is not part of the material of a page
        self::assertSame($pageRendered, $this->fingerprintOf('blog/hello', hooks: $this->hooks('h1', 'h2', true))['key']);
        // "asset" is not either: the HTML of a page never depends on the bytes of an asset
        // (docs/spec.md, section 38.6)
        self::assertSame($pageRendered, $this->fingerprintOf('blog/hello', hooks: $this->hooks('h1', 'h2', asset: true))['key']);
    }

    /**
     * The data files of section 37 are material of every page: any template may print
     * "data.<path>", so editing, adding or removing a file of data_dir rebuilds the site
     * (docs/spec.md, section 37.6).
     */
    public function testKeyCoversTheDataFiles(): void
    {
        $this->writeSite();
        $this->write('data/faq.md', "Question\n");
        $this->write('data/nav/label.txt', "Menu\n");

        $withoutData = $this->fingerprintOf('blog/hello')['key'];
        $withData = $this->fingerprintOf('blog/hello', dataDir: 'data')['key'];

        self::assertNotSame($withoutData, $withData);

        $this->write('data/faq.md', "Question again\n");

        $edited = $this->fingerprintOf('blog/hello', dataDir: 'data')['key'];

        self::assertNotSame($withData, $edited);

        $this->write('data/footer.html', "<p>Footer</p>\n");

        self::assertNotSame($edited, $this->fingerprintOf('blog/hello', dataDir: 'data')['key']);
    }

    /**
     * Hooks object of the fingerprint tests: a hash stands for the file, the closures do
     * nothing, because the fingerprint hashes files and never calls a hook.
     */
    private function hooks(
        ?string $fieldText = null,
        ?string $pageRendered = null,
        bool $afterBuild = false,
        bool $asset = false,
    ): Hooks {
        return new Hooks(
            Logger::silent(),
            $fieldText === null ? null : static fn(FieldText $field, Logger $logger): string => $field->text,
            $fieldText,
            $pageRendered === null ? null : static function (PageResult $page, Logger $logger): void {},
            $pageRendered,
            $asset ? static function (Asset $asset, Logger $logger): void {} : null,
            $afterBuild ? static function (SiteConfig $config, Logger $logger): void {} : null,
        );
    }

    /**
     * @return array{key: string, cacheable: bool}
     */
    private function fingerprintOf(
        string $relative,
        UrlStyle $urlStyle = UrlStyle::Absolute,
        string $basePath = '/',
        ?string $assetsDir = null,
        array $env = [],
        ?Hooks $hooks = null,
        ?string $dataDir = null,
    ): array {
        $config = $this->config($urlStyle, $basePath, $assetsDir, $env, $dataDir);
        $schema = (new SchemaLoader($config))->load();
        $tree = (new SiteTreeLoader($config, hooks: $hooks))->load($schema);
        $data = $dataDir === null ? null : Data::load($config, $hooks);

        $page = null;

        foreach ($tree->pages as $candidate) {
            if ($candidate->relative === $relative) {
                $page = $candidate;

                break;
            }
        }

        self::assertInstanceOf(Page::class, $page, sprintf('Page "%s" was not found.', $relative));

        $route = $schema->routeFor($page->path);

        self::assertNotNull($route, sprintf('Page "%s" has no route.', $relative));

        return (new PageFingerprint($config, $tree, $schema->blocks, $schema, $hooks, $data))->of($page, $route);
    }

    /**
     * @param list<string> $env
     */
    private function config(
        UrlStyle $urlStyle = UrlStyle::Absolute,
        string $basePath = '/',
        ?string $assetsDir = null,
        array $env = [],
        ?string $dataDir = null,
    ): SiteConfig {
        return new SiteConfig(
            contentDir: $this->path('content'),
            templatesDir: $this->path('templates'),
            outputDir: $this->path('build'),
            routesFile: $this->path('routes.yaml'),
            assetsDir: $assetsDir === null ? null : $this->path($assetsDir),
            env: $env,
            basePath: $basePath,
            urlStyle: $urlStyle,
            dataDir: $dataDir === null ? null : $this->path($dataDir),
        );
    }

    /**
     * Site of the fingerprint tests: a page template with a partial, a repeater over two
     * posts and a tags collection with two values (docs/spec.md, section 26.8). $values is the
     * "values" list of the collection (section 26.4), for example '"PHP 8"'.
     */
    private function writeSite(string $values = ''): void
    {
        $this->write('templates/page.html', <<<'HTML'
            {{ include "partials/site-nav" }}<h1>{{ title|text }}</h1>{{ body }}
            HTML);
        $this->write('templates/partials/site-nav.html', '<nav>{{ site.title|text }}</nav>');
        $this->write('templates/item.html', '<a href="{{ dir.url }}">{{ title|text }}</a>');
        $this->write('templates/list.html', '{{ items }}');

        $routes = <<<'YAML'
            vars:
              title: Test
            collections:
              tags:
                source: /blog/*
                field: tags
            routes:
              - path: /blog
                blocks:
                  - name: posts
                    path: "[]"
                    repeat: all
                    template: item
                    wrap: list
              - path: /tags
                blocks:
                  - name: values
                    path: "[]"
                    repeat: all
                    template: item
              - path: /**
                blocks:
                  - { name: hero, template: page }
              - path: /tags/*
                collection: tags
                blocks:
                  - { name: posts, collection: tags, repeat: all, template: item }
            YAML;

        if ($values !== '') {
            $routes = preg_replace(
                '/^(    field: tags)(\R)/m',
                '${1}${2}    values: [' . $values . ']${2}',
                $routes,
                1,
            ) ?? $routes;
        }

        $this->write('routes.yaml', $routes);

        $this->write('content/title.md', "# Home\n");
        $this->write('content/body.md', "Welcome\n");
        $this->write('content/about/title.md', "# About\n");
        $this->write('content/about/body.md', "About us\n");
        $this->write('content/blog/title.md', "# Blog\n");
        $this->write('content/tags/title.md', "# Tags\n");
        $this->write('content/tags/body.md', "Values of the blog\n");
        $this->write('content/blog/hello/title.md', "# Hello\n");
        $this->write('content/blog/hello/body.md', "Hello there\n");
        $this->write('content/blog/hello/tags.md', "php, tools\n");
        $this->write('content/blog/bye/title.md', "# Bye\n");
        $this->write('content/blog/bye/body.md', "Bye there\n");
        $this->write('content/blog/bye/tags.md', "php\n");
    }

    /**
     * Site of the fingerprint tests with the menu site block of section 32: the directories
     * of the content root that have a "menu" field are the items, the item template names the
     * field it shows.
     */
    private function writeMenuSite(): void
    {
        $this->writeSite();
        $this->write('templates/menu-item.html', '<a href="{{ dir.url }}{{ page.index }}">{{ menu|text }}</a>');
        $this->write('content/about/menu.md', "# About\n");
        $this->write('content/blog/menu.md', "# Blog\n");
        $this->write('content/tags/menu.md', "# Tags\n");
        $this->write('routes.yaml', str_replace(
            "routes:\n",
            "blocks:\n  menu:\n    path: \"/[]\"\n    repeat: all\n    where: { field: menu }\n"
                . "    template: menu-item\n    separator: \"\\n\"\nroutes:\n",
            $this->read('routes.yaml'),
        ));
    }

    /**
     * Site of the fingerprint tests with a nested menu (section 35): the menu directories
     * live in the service tree "content/_menu", a group is an item with sub-items, a leaf
     * links with its "href" field. "$submenuSort" is the sort key of the submenu.
     */
    private function writeChildrenMenuSite(string $submenuSort = 'order'): void
    {
        $this->writeSite();
        $this->write('templates/menu-item.html', '{{ children }}');
        $this->write('templates/menu-link.html', '<a href="{{ href|text }}">{{ menu|text }}</a>');
        $this->write('templates/menu-group.html', '[{{ menu|text }}:{{ items }}]');
        $this->write('content/_menu/about/menu.md', "# About\n");
        $this->write('content/_menu/about/href.md', "/about/\n");
        $this->write('content/_menu/about/order.md', "1\n");
        $this->write('content/_menu/docs/menu.md', "Docs\n");
        $this->write('content/_menu/docs/order.md', "2\n");
        $this->write('content/_menu/docs/install/menu.md', "Install\n");
        $this->write('content/_menu/docs/install/href.md', "/install/\n");
        $this->write('content/_menu/docs/install/order.md', "1\n");
        $this->write('routes.yaml', str_replace(
            "routes:\n",
            "blocks:\n  menu:\n    path: \"/_menu[]\"\n    repeat: all\n    where: { field: menu }\n"
                . "    template: menu-item\n    separator: \"\\n\"\n"
                . "    children:\n      template: menu-link\n      wrap: menu-group\n      empty: menu-link\n"
                . "      where: { field: menu }\n      sort: " . $submenuSort . "\n"
                . "routes:\n",
            $this->read('routes.yaml'),
        ));
    }

    private function read(string $relative): string
    {
        return (string) file_get_contents($this->path($relative));
    }

    private function path(string $relative): string
    {
        return $this->temporaryDirectory() . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
    }
}
