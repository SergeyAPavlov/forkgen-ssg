<?php

declare(strict_types=1);

namespace ForkGen\Tests\Content;

use ForkGen\Config\SiteConfig;
use ForkGen\Content\Data;
use ForkGen\Content\FieldResolver;
use ForkGen\Content\FieldScope;
use ForkGen\Content\SiteTree;
use ForkGen\Content\SiteTreeLoader;
use ForkGen\Exceptions\ForkGenException;
use ForkGen\Hook\FieldText;
use ForkGen\Hook\Hooks;
use ForkGen\Log\Logger;
use ForkGen\Schema\SchemaLoader;
use ForkGen\Tests\Support\TempDirectory;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Data files of docs/spec.md, section 37: the "data_dir" of the config becomes the built-in
 * values "data.<path>", rendered by the rules of the field formats; bad names, bad formats
 * and collisions are validation errors, and "data" is reserved everywhere.
 */
final class DataTest extends TestCase
{
    use TempDirectory;

    private ?SiteTree $tree = null;

    protected function tearDown(): void
    {
        $this->cleanupTemporaryDirectory();
    }

    /**
     * The name of a data file is its path without the extension, the segments joined with
     * dots. Hidden (".") and service ("_") directories and files are skipped, as in the
     * content tree, and the entries are sorted by name (section 37.3).
     */
    public function testDataDirectoryGivesDottedNamesAndSkipsServiceAndHiddenEntries(): void
    {
        $this->write('data/faq.md', "FAQ\n");
        $this->write('data/nav/items.txt', "Items\n");
        $this->write('data/nav/sub/deep.html', "<b>deep</b>\n");
        $this->write('data/zeta.md', "Z\n");
        $this->write('data/_service/x.md', "Service\n");
        $this->write('data/_skip.md', "Skip\n");
        $this->write('data/.hidden.md', "Hidden\n");

        $data = Data::load($this->config());

        self::assertSame(['faq', 'nav.items', 'nav.sub.deep', 'zeta'], array_keys($data->entries()));
        self::assertTrue($data->has('nav.items'));
        self::assertFalse($data->has('_service.x'));

        $entry = $data->entry('nav.items');

        self::assertNotNull($entry);
        self::assertSame('data/nav/items.txt', $entry['display']);
        self::assertSame('txt', $entry['format']);
        self::assertSame("Items\n", $entry['text']);
    }

    /**
     * Every problem of the directory is collected and thrown as one message with one line
     * per file, like the other content errors of section 12.1 (section 37.3).
     */
    public function testDataDirectoryErrorsAreCollectedTogether(): void
    {
        $this->write('data/My-FAQ.md', "Bad name\n");
        $this->write('data/faq.html', "<b>one</b>\n");
        $this->write('data/faq.md', "two\n");
        $this->write('data/logo.png', "png\n");
        $this->write('data/notes', "no extension\n");

        try {
            Data::load($this->config());
            self::fail('Broken data files must stop the validation.');
        } catch (ForkGenException $error) {
            self::assertSame(
                [
                    'Invalid data name "data/My-FAQ.md": the segment "My-FAQ" must start with a lowercase letter and contain only lowercase letters, digits, "_" and "-".',
                    'Duplicate data value "data.faq": "data/faq.html" and "data/faq.md".',
                    'Invalid data file "data/logo.png": only ".md", ".html" and ".txt" files are allowed.',
                    'Invalid data file "data/notes": only ".md", ".html" and ".txt" files are allowed.',
                ],
                explode(PHP_EOL, $error->getMessage()),
            );
        }
    }

    /**
     * A data file renders by the rules of the field formats of section 6.3: Markdown with
     * GFM, ".html" as it is, ".txt" in paragraphs; "data.<path>" is a built-in value of
     * section 8, so "|text" strips its tags and "|links" refuses it.
     */
    public function testDataValuesRenderByTheRulesOfTheirFormat(): void
    {
        $this->write('data/faq.md', "**Question**: *answer*\n");
        $this->write('data/nav/items.html', "<b>Menu</b>\n");
        $this->write('data/note.txt', "First\n\nSecond & <third>\n");

        $resolver = $this->resolver();
        $scope = $this->scope();

        self::assertTrue($resolver->has('data.faq', $scope));
        self::assertSame("<p><strong>Question</strong>: <em>answer</em></p>\n", $resolver->html('data.faq', $scope));
        self::assertSame('Question: answer', $resolver->text('data.faq', $scope));
        self::assertSame('<b>Menu</b>' . "\n", $resolver->html('data.nav.items', $scope));
        self::assertSame(
            "<p>First</p>\n<p>Second &amp; &lt;third&gt;</p>",
            $resolver->html('data.note', $scope),
        );
        self::assertContains('data.*', $resolver->known($scope));
    }

    public function testUnknownDataValueNamesTheKnownOnes(): void
    {
        $this->write('data/faq.md', "FAQ\n");
        $this->write('data/nav/items.md', "Items\n");

        $resolver = $this->resolver();

        try {
            $resolver->html('data.nope', $this->scope());
            self::fail('An unknown data value must be an error.');
        } catch (ForkGenException $error) {
            self::assertSame(
                'Undefined data value "data.nope" (known: data.faq, data.nav.items).',
                $error->getMessage(),
            );
        }

        unlink($this->path('data/faq.md'));
        unlink($this->path('data/nav/items.md'));

        $empty = $this->resolver();

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Undefined data value "data.faq" (data_dir holds no data files).');

        $empty->html('data.faq', $this->scope());
    }

    public function testDataWithoutDataDirIsAnError(): void
    {
        $resolver = $this->resolver(withDataDir: false);
        $scope = $this->scope();

        // the "data." prefix counts as a built-in group around, so the resolver reports it
        self::assertTrue($resolver->has('data.faq', $scope));
        self::assertNotContains('data.*', $resolver->known($scope));

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Built-in value "data.faq" requires "data_dir" in the config.');

        $resolver->html('data.faq', $scope);
    }

    public function testLinksFilterRefusesDataValues(): void
    {
        $this->write('data/faq.md', "FAQ\n");

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('The filter "links" is not available for built-in value "data.faq".');

        $this->resolver()->links('data.faq', $this->scope());
    }

    /**
     * A data file passes the "field_text" hook of section 36.4 like any other text: the hook
     * gets the dotted name, the path of the file, the format, no language and normalized
     * text, and its failure is a validation error of the data directory.
     */
    public function testDataFileTextPassesTheFieldTextHook(): void
    {
        $this->write('data/faq.md', "Year {{year}}\r\n");
        $seen = [];
        $hooks = new Hooks(Logger::silent(), static function (FieldText $field, Logger $logger) use (&$seen): string {
            if (str_starts_with($field->name, 'data.')) {
                $seen[] = [$field->name, $field->file, $field->format, $field->lang, $field->text];
            }

            return str_replace('{{year}}', '2026', $field->text);
        }, 'h1');

        $resolver = $this->resolver(hooks: $hooks);

        self::assertSame("<p>Year 2026</p>\n", $resolver->html('data.faq', $this->scope()));
        self::assertSame([['data.faq', 'data/faq.md', 'md', null, "Year {{year}}\n"]], $seen);

        $throwing = new Hooks(Logger::silent(), static function (FieldText $field, Logger $logger): string {
            if (str_starts_with($field->name, 'data.')) {
                throw new RuntimeException('boom');
            }

            return $field->text;
        }, 'h1');

        try {
            $this->resolver(hooks: $throwing);
            self::fail('A hook failure of a data file must stop the validation.');
        } catch (ForkGenException $error) {
            self::assertSame('Hook "field_text" failed for "data/faq.md": boom', $error->getMessage());
        }
    }

    private function resolver(?Hooks $hooks = null, bool $withDataDir = true): FieldResolver
    {
        $this->directory('site/content');
        $this->directory('site/templates');
        $this->directory('data');

        $this->write('site/content/title.md', "# Home\n");
        $this->write('site/routes.yaml', <<<'YAML'
            routes:
              - path: /**
                blocks:
                  - { name: body }
            YAML);

        $lines = [
            "'content_dir' => __DIR__ . '/content',",
            "'templates_dir' => __DIR__ . '/templates',",
            "'output_dir' => __DIR__ . '/../build',",
        ];

        if ($withDataDir) {
            $lines[] = "'data_dir' => __DIR__ . '/../data',";
        }

        $this->write('site/config.php', "<?php\n\nreturn [\n    " . implode("\n    ", $lines) . "\n];\n");

        $config = SiteConfig::fromFile($this->path('site/config.php'));
        $schema = (new SchemaLoader($config))->load();
        $this->tree = (new SiteTreeLoader($config, null, null, $hooks))->load($schema);
        $data = Data::load($config, $hooks);

        return new FieldResolver(
            $config,
            $schema,
            '2026-01-15T00:00:00Z',
            collections: $this->tree->collections,
            hooks: $hooks,
            data: $data,
        );
    }

    private function scope(): FieldScope
    {
        self::assertNotNull($this->tree);

        $entry = $this->tree->directory('');

        self::assertNotNull($entry);

        return new FieldScope($entry, $entry);
    }

    private function config(): SiteConfig
    {
        return new SiteConfig(
            contentDir: $this->path('site/content'),
            templatesDir: $this->path('site/templates'),
            outputDir: $this->path('build'),
            routesFile: $this->path('site/routes.yaml'),
            dataDir: $this->path('data'),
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
