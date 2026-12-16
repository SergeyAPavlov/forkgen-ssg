<?php

declare(strict_types=1);

namespace ForkGen\Tests\Hook;

use Closure;
use ForkGen\Config\SiteConfig;
use ForkGen\Content\FieldResolver;
use ForkGen\Content\FieldScope;
use ForkGen\Content\SiteTree;
use ForkGen\Content\SiteTreeLoader;
use ForkGen\Exceptions\ForkGenException;
use ForkGen\Generate\BuildCache;
use ForkGen\Hook\FieldText;
use ForkGen\Hook\Hooks;
use ForkGen\Log\Logger;
use ForkGen\Schema\SchemaLoader;
use ForkGen\Tests\Support\TempDirectory;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The "field_text" hook of docs/spec.md, section 36.4: every text reader of the build — the
 * field renderer, the fence validation, the collection index and the "|links" filter — sees
 * the text the hook returned, and the hook sees normalized text with the name, the file, the
 * format and the language of the field.
 */
final class FieldTextHookTest extends TestCase
{
    use TempDirectory;

    private const ROUTES = <<<'YAML'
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
        YAML;

    private ?SiteTree $tree = null;

    protected function tearDown(): void
    {
        $this->cleanupTemporaryDirectory();
    }

    public function testHookChangesMarkdownHtmlAndTextFields(): void
    {
        $resolver = $this->build(
            [
                'content/blog/a/title.md' => "# Hello\n",
                'content/blog/a/body.md' => "Year {{year}}\n",
                'content/blog/a/note.html' => '<b>{{year}}</b>',
                'content/blog/a/info.txt' => "Year {{year}}\n\nSecond & <third>\n",
            ],
            $this->hooks(static fn(FieldText $field, Logger $logger): string => str_replace('{{year}}', '2026', $field->text)),
        );
        $scope = $this->scope('blog/a');

        self::assertSame("<p>Year 2026</p>\n", $resolver->html('body', $scope));
        self::assertSame('<b>2026</b>', $resolver->html('note', $scope));
        self::assertSame("<p>Year 2026</p>\n<p>Second &amp; &lt;third&gt;</p>", $resolver->html('info', $scope));
        self::assertSame('Year 2026', $resolver->text('body', $scope));
    }

    /**
     * The hook receives the text after the normalization of section 3.2, the path
     * diagnostics show, the format and the language of the file: a base field has no
     * language, a translation file has its code (section 27.3).
     */
    public function testHookReceivesTheNormalizedNameFileFormatAndLanguage(): void
    {
        $seen = [];
        $hook = static function (FieldText $field, Logger $logger) use (&$seen): string {
            $seen[] = [$field->name, $field->file, $field->format, $field->lang, $field->text];

            return $field->text;
        };
        $resolver = $this->build(
            [
                'content/blog/a/body.md' => "Line\r\nNext\r\n",
                'content/blog/a/body.en.md' => "English line\r\n",
            ],
            $this->hooks($hook),
            ["'languages' => ['ru', 'en'],"],
        );

        // validation of section 6.4 already read the files for their fenced divs
        $seen = [];

        $resolver->html('body', $this->scope('blog/a'));
        $resolver->html('body', $this->scope('blog/a', 'en'));

        self::assertSame(
            [
                ['body', 'content/blog/a/body.md', 'md', null, "Line\nNext\n"],
                ['body', 'content/blog/a/body.en.md', 'md', 'en', "English line\n"],
            ],
            $seen,
        );
    }

    /**
     * Fenced divs are parsed from the text the hook returned: a hook may add, name or move a
     * div, and validation of section 6.4 sees the same div the renderer prints.
     */
    public function testFencedDivsAreParsedFromTheHookedText(): void
    {
        $resolver = $this->build(
            ['content/body.md' => "{{div}}\n"],
            $this->hooks(static fn(FieldText $field, Logger $logger): string => str_replace(
                '{{div}}',
                "::: note\nText of note\n:::",
                $field->text,
            )),
        );
        $scope = $this->scope('');

        self::assertSame("<p>Text of note</p>\n", $resolver->html('note', $scope));
        self::assertStringContainsString('<div class="note">', $resolver->html('body', $scope));
    }

    public function testABrokenDivOfTheHookFailsValidation(): void
    {
        try {
            $this->build(
                ['content/body.md' => "{{div}}\n"],
                $this->hooks(static fn(FieldText $field, Logger $logger): string => "::: note\nText\n"),
            );
            self::fail('The tree must reject the div the hook returned.');
        } catch (ForkGenException $error) {
            self::assertSame('Unclosed fenced div "note" in "content/body.md" (line 1).', $error->getMessage());
        }
    }

    /**
     * The collection index and the "|links" filter read the same hooked text: a record whose
     * "tags" file is a template gets its values from the hook, and the links built from the
     * same field agree with the values of the index (sections 30.3 and 36.4).
     */
    public function testCollectionIndexAndLinksReadTheHookedText(): void
    {
        $resolver = $this->build(
            [
                'content/blog/a/title.md' => "# A\n",
                'content/blog/a/tags.md' => "{{tags}}\n",
                'content/blog/b/title.md' => "# B\n",
                'content/blog/b/tags.md' => "php\n",
            ],
            $this->hooks(static fn(FieldText $field, Logger $logger): string => str_replace(
                '{{tags}}',
                'PHP, tools',
                $field->text,
            )),
        );

        self::assertNotNull($this->tree);
        self::assertSame(['php', 'tools'], $this->tree->collections?->slugs('tags'));
        self::assertSame(
            '<a href="/tags/php/">PHP</a>, <a href="/tags/tools/">tools</a>',
            $resolver->links('tags', $this->scope('blog/a')),
        );
    }

    /**
     * A hook failure of a markdown file stops validation like a broken div; a failure of an
     * ".html" or ".txt" field, which validation does not read, fails only the page whose
     * template prints it (section 12.1).
     */
    public function testHookFailureFailsValidationOrOnlyThePage(): void
    {
        $throwing = static function (FieldText $field, Logger $logger): string {
            throw new RuntimeException('boom');
        };

        try {
            $this->build(['content/body.md' => "Body\n"], $this->hooks($throwing));
            self::fail('The tree must report the hook failure of a markdown field.');
        } catch (ForkGenException $error) {
            self::assertSame(
                'Hook "field_text" failed for "content/body.md": boom',
                $error->getMessage(),
            );
        }

        unlink($this->path('site/content/body.md'));

        $resolver = $this->build(
            ['content/title.md' => "# Home\n", 'content/note.html' => '<b>note</b>'],
            $this->hooks(static function (FieldText $field, Logger $logger): string {
                if ($field->format === 'html') {
                    throw new RuntimeException('boom');
                }

                return $field->text;
            }),
        );

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Hook "field_text" failed for "content/note.html": boom');

        $resolver->html('note', $this->scope(''));
    }

    /**
     * A value field that is not markdown is read by the collection index during validation,
     * so a failure of the hook is collected with the other content errors (section 26.5).
     */
    public function testHookFailureOfACollectionValueIsAContentError(): void
    {
        $hook = static function (FieldText $field, Logger $logger): string {
            if ($field->name === 'tags') {
                throw new RuntimeException('boom');
            }

            return $field->text;
        };

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Hook "field_text" failed for "content/blog/a/tags.html": boom');

        $this->build(
            [
                'content/blog/a/title.md' => "# A\n",
                'content/blog/a/tags.html' => "php\n",
            ],
            $this->hooks($hook),
        );
    }

    /**
     * The div cache keeps the names of the hooked text, so the key of a file carries the
     * hash of the "field_text" hook file: editing the hook invalidates the names of every
     * markdown field without touching the content (sections 25.2 and 36.7).
     */
    public function testDivCacheKeyCarriesTheHookHash(): void
    {
        $body = $this->write('site/content/body.md', "abc\n\n\n");
        touch($body, 1700000000);
        clearstatcache(true, $body);

        $cache = BuildCache::load($this->path('var'));
        $this->build(
            ['content/title.md' => "# Home\n"],
            $this->hooks(static fn(FieldText $field, Logger $logger): string => $field->text, 'h1'),
            [],
            null,
            $cache,
        );
        $cache->keepDivs();
        $cache->save();

        $entries = json_decode((string) file_get_contents($this->path('var/cache.json')), true);

        self::assertIsArray($entries);
        self::assertSame(
            ['size' => (int) filesize($body), 'mtime' => 1700000000, 'names' => []],
            $entries['divs']['body.md hook h1'],
        );
        self::assertNull($cache->names('body.md', (int) filesize($body), 1700000000));
    }

    /**
     * @param array<string, string> $files  files relative to the site directory
     * @param list<string>          $config extra config lines
     */
    private function build(
        array $files,
        ?Hooks $hooks = null,
        array $config = [],
        ?string $routes = null,
        ?BuildCache $cache = null,
    ): FieldResolver {
        $this->directory('site/content');
        $this->directory('site/templates');

        foreach ($files as $relative => $contents) {
            $this->write('site/' . $relative, $contents);
        }

        $lines = [
            "'content_dir' => __DIR__ . '/content',",
            "'templates_dir' => __DIR__ . '/templates',",
            "'output_dir' => __DIR__ . '/../build',",
        ];

        foreach ($config as $line) {
            $lines[] = $line;
        }

        $this->write('site/config.php', "<?php\n\nreturn [\n    " . implode("\n    ", $lines) . "\n];\n");
        $this->write('site/routes.yaml', $routes ?? self::ROUTES);

        $loaded = SiteConfig::fromFile($this->path('site/config.php'));
        $schema = (new SchemaLoader($loaded))->load();
        $this->tree = (new SiteTreeLoader($loaded, $cache, null, $hooks))->load($schema);

        return new FieldResolver(
            $loaded,
            $schema,
            '2026-01-15T00:00:00Z',
            collections: $this->tree->collections,
            hooks: $hooks,
        );
    }

    private function hooks(Closure $fieldText, ?string $hash = 'h1'): Hooks
    {
        return new Hooks(Logger::silent(), $fieldText, $hash);
    }

    private function scope(string $directory, ?string $lang = null): FieldScope
    {
        self::assertNotNull($this->tree);

        $entry = $this->tree->directory($directory);

        self::assertNotNull($entry);

        return new FieldScope($entry, $entry, lang: $lang);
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
