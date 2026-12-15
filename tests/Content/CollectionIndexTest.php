<?php

declare(strict_types=1);

namespace ForkGen\Tests\Content;

use ForkGen\Config\SiteConfig;
use ForkGen\Content\CollectionIndex;
use ForkGen\Content\ContentDirectory;
use ForkGen\Content\FieldFile;
use ForkGen\Content\SiteTree;
use ForkGen\Content\SiteTreeLoader;
use ForkGen\Exceptions\ForkGenException;
use ForkGen\Schema\Collection;
use ForkGen\Schema\Route;
use ForkGen\Schema\Schema;
use ForkGen\Schema\SchemaLoader;
use ForkGen\Tests\Support\TempDirectory;
use PHPUnit\Framework\TestCase;

final class CollectionIndexTest extends TestCase
{
    use TempDirectory;

    protected function tearDown(): void
    {
        $this->cleanupTemporaryDirectory();
    }

    /**
     * Slugs of section 26.3: lowercase Latin, Cyrillic transliterated, every run of other
     * characters becomes "-".
     *
     * @dataProvider slugs
     */
    public function testSlugOfAValue(string $value, string $slug): void
    {
        self::assertSame($slug, CollectionIndex::slug($value));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function slugs(): iterable
    {
        yield 'uppercase' => ['PHP', 'php'];
        yield 'space' => ['fork join', 'fork-join'];
        yield 'punctuation' => ['C++', 'c'];
        yield 'cyrillic' => ['Теги', 'tegi'];
        yield 'cyrillic tag' => ['Депутаты', 'deputaty'];
        yield 'cyrillic phrase' => ['Фото 4 апреля 2005 года', 'foto-4-aprelja-2005-goda'];
        yield 'cyrillic letter й' => ['Юбилей', 'jubilej'];
        yield 'ukrainian letters' => ['Їжа', 'izha'];
        yield 'digits' => ['2026', '2026'];
        yield 'runs of separators' => ['  Fork   Join ', 'fork-join'];
        yield 'already a slug' => ['fork-join', 'fork-join'];
        yield 'nothing left' => ['+++', ''];
    }

    /**
     * Section 26.2: a field holds a list of values separated by commas and line breaks, and
     * one value may be spelled differently in different records.
     */
    public function testReadsValuesSeparatedByCommasAndLineBreaks(): void
    {
        $this->write('site/content/blog/hello/tags.md', "PHP, fork join\n tools ");
        $this->write('site/content/blog/bye/tags.md', 'PHP');

        $tree = $this->tree();

        self::assertSame(['fork-join', 'php', 'tools'], $tree->collections?->slugs('tags'));
        self::assertSame('fork join', $tree->collections?->value('tags', 'fork-join'));
        self::assertSame('PHP', $tree->collections?->value('tags', 'php'));
        self::assertSame(
            ['blog/bye', 'blog/hello'],
            array_map(
                static fn(ContentDirectory $record): string => $record->relative,
                $tree->collections?->records('tags', 'php') ?? [],
            ),
        );
        self::assertSame([], $tree->warnings);
    }

    public function testVirtualDirectoryOfAValue(): void
    {
        $this->write('site/content/blog/hello/title.md', 'Hello');
        $this->write('site/content/blog/hello/tags.md', 'php, tools');
        $this->write('site/content/blog/hello/cover.jpg', 'jpeg');
        $this->write('site/content/blog/bye/tags.md', 'PHP');

        $tree = $this->tree();

        $directory = $tree->collections?->directory('tags', 'php');

        self::assertNotNull($directory);
        self::assertSame('tags/php', $directory->relative);
        self::assertSame('/tags/php', $directory->path());
        self::assertSame('/tags/php/', $directory->url());
        self::assertSame('php', $directory->name());
        self::assertTrue($directory->virtual);
        self::assertFalse($directory->service);
        self::assertSame('PHP', $directory->value);
        self::assertSame(2, $directory->count);
        self::assertSame([], $directory->fields);
        self::assertSame([], $directory->assets);
        self::assertSame($this->config()->contentDir, $directory->source);
        self::assertSame($directory, $tree->directory('tags/php'));
    }

    /**
     * Section 26.8: the timestamp of a value page is the newest timestamp of its records, so
     * a change of any record moves the page.
     */
    public function testVirtualDirectoryCarriesTheNewestTimestampOfItsRecords(): void
    {
        $older = $this->write('content/blog/a/tags.md', 'php');
        $newer = $this->write('content/blog/b/tags.md', 'php');

        $schema = new Schema(
            [],
            [new Route('/tags/*', [], null, null, 'tags')],
            [],
            ['tags' => new Collection('tags', '/blog/*', 'tags')],
        );

        $content = [
            'blog/a' => $this->record('blog/a', $older, '2026-01-02T03:04:05Z'),
            'blog/b' => $this->record('blog/b', $newer, '2026-02-03T04:05:06Z'),
        ];
        $errors = [];
        $index = CollectionIndex::build($schema, $content, $this->path('content'), $errors);

        self::assertSame([], $errors);
        self::assertSame(['php'], $index->slugs('tags'));
        self::assertSame('2026-02-03T04:05:06Z', $index->directory('tags', 'php')?->mtime());
        self::assertSame(2, $index->directory('tags', 'php')?->count);
    }

    public function testCollectionWithoutValuesHasNoPages(): void
    {
        $this->write('site/content/blog/hello/tags.md', " , \n");
        $this->write('site/content/blog/hello/title.md', 'Hello');

        $tree = $this->tree();

        self::assertSame([], $tree->collections?->slugs('tags') ?? []);
        self::assertNull($tree->collections?->directory('tags', 'php'));
        self::assertSame([], $tree->collections?->directories() ?? []);
        self::assertSame(['collection "tags" matched no directories'], $tree->warnings);
    }

    public function testDeclaredValueGetsAnEmptyPage(): void
    {
        $this->write('site/content/blog/hello/tags.md', " , \n");

        $tree = $this->load(<<<'YAML'
            collections:
              tags:
                source: /blog/*
                field: tags
                values:
                  - Депутаты
                  - "2017"
            routes:
              - path: /**
                blocks:
                  - { name: body }
              - path: /tags/*
                collection: tags
                blocks:
                  - { name: posts, collection: tags, repeat: all }
            YAML);

        self::assertSame(['2017', 'deputaty'], $tree->collections?->slugs('tags'));
        self::assertSame('Депутаты', $tree->collections?->value('tags', 'deputaty'));
        self::assertSame(0, $tree->collections?->directory('tags', 'deputaty')?->count);
        self::assertSame([], $tree->collections?->records('tags', 'deputaty'));
        self::assertNotNull($tree->page('/tags/deputaty'));
        self::assertSame([], $tree->warnings);
    }

    /**
     * Section 26.4: a declared value is checked like a tag of a record, and the message names
     * the "values" list instead of a record that does not exist.
     *
     * @dataProvider declaredValueErrors
     *
     * @param list<string> $values
     */
    public function testDeclaredValueErrors(string $record, array $values, string $expected): void
    {
        $file = $this->write('content/blog/a/tags.md', $record);
        $schema = new Schema(
            [],
            [new Route('/tags/*', [], null, null, 'tags')],
            [],
            ['tags' => new Collection('tags', '/blog/*', 'tags', null, $values)],
        );
        $content = ['blog/a' => $this->record('blog/a', $file, '2026-01-02T03:04:05Z')];
        $errors = [];

        CollectionIndex::build($schema, $content, $this->path('content'), $errors);

        self::assertSame([$expected], $errors);
    }

    /**
     * @return iterable<string, array{string, list<string>, string}>
     */
    public static function declaredValueErrors(): iterable
    {
        yield 'empty slug' => [
            'PHP 8',
            ['++'],
            'Declared value "++" of collection "tags" normalizes to an empty slug.',
        ];
        yield 'collides with a record' => [
            'PHP 8',
            ['php-8'],
            'Declared value "php-8" of collection "tags" collides with "PHP 8" in "blog/a/tags.md" (slug "php-8").',
        ];
        yield 'collides with another declared value' => [
            'other',
            ['PHP 8', 'php-8'],
            'Declared value "php-8" of collection "tags" collides with "PHP 8" (slug "php-8").',
        ];
    }

    public function testServiceDirectoriesAreNotRecords(): void
    {
        $this->write('site/content/blog/hello/tags.md', 'php');
        $this->write('site/content/_drafts/post/tags.md', 'secret');

        $tree = $this->tree();

        self::assertSame(['php'], $tree->collections?->slugs('tags'));
    }

    public function testOneValueSpelledDifferentlyGivesOnePageNamedAfterTheFirstRecord(): void
    {
        $this->write('site/content/blog/a/tags.md', 'PHP');
        $this->write('site/content/blog/b/tags.md', '  php ');

        $tree = $this->tree();

        self::assertSame(['php'], $tree->collections?->slugs('tags'));
        self::assertSame('PHP', $tree->collections?->value('tags', 'php'));
        self::assertCount(2, $tree->collections?->records('tags', 'php') ?? []);
    }

    public function testArchiveGroupsRecordsByMonth(): void
    {
        $this->write('site/content/blog/a/date.md', '2026-01-11');
        $this->write('site/content/blog/b/date.md', '2026-01-03');
        $this->write('site/content/blog/c/date.md', '2025-12-20');

        $tree = $this->load($this->archiveYaml('/archive/*/*', 'month'));

        self::assertSame(['2025-12', '2026-01'], $tree->collections?->slugs('archive'));
        self::assertSame('2026-01', $tree->collections?->value('archive', '2026-01'));

        $directory = $tree->collections?->directory('archive', '2026-01');

        self::assertNotNull($directory);
        self::assertSame('archive/2026/01', $directory->relative);
        self::assertSame('/archive/2026/01/', $directory->url());
        self::assertSame('01', $directory->name());
        self::assertSame(2, $directory->count);
        self::assertSame(
            ['blog/a', 'blog/b'],
            array_map(
                static fn(ContentDirectory $record): string => $record->relative,
                $tree->collections?->records('archive', '2026-01') ?? [],
            ),
        );
    }

    public function testArchiveGroupsRecordsByYear(): void
    {
        $this->write('site/content/blog/a/date.md', '2026-01-11');
        $this->write('site/content/blog/b/date.md', '2025-12-20');

        $tree = $this->load($this->archiveYaml('/archive/*', 'year'));

        self::assertSame(['2025', '2026'], $tree->collections?->slugs('archive'));

        $directory = $tree->collections?->directory('archive', '2026');

        self::assertNotNull($directory);
        self::assertSame('archive/2026', $directory->relative);
        self::assertSame(1, $directory->count);
    }

    public function testMalformedDateIsAContentError(): void
    {
        $this->write('site/content/blog/a/date.md', '11.12.2025');

        self::assertSame(
            'Invalid date "11.12.2025" in "blog/a/date.md": expected YYYY-MM-DD.',
            $this->errors($this->archiveYaml('/archive/*/*', 'month')),
        );
    }

    public function testTagThatNormalizesToNothingIsRejected(): void
    {
        $this->write('site/content/blog/a/tags.md', '+++');

        self::assertSame(
            'Tag "+++" in "blog/a/tags.md" normalizes to an empty slug.',
            $this->errors($this->tagsYaml()),
        );
    }

    public function testDuplicateTagOfOneRecordIsRejected(): void
    {
        $this->write('site/content/blog/a/tags.md', 'php, php');

        self::assertSame(
            'Duplicate tag "php" in "blog/a/tags.md".',
            $this->errors($this->tagsYaml()),
        );
    }

    public function testTwoTagsOfOneRecordWithTheSameSlugAreRejected(): void
    {
        $this->write('site/content/blog/a/tags.md', 'C++, C#');

        self::assertSame(
            'Tags "C++" and "C#" in "blog/a/tags.md" collide in slug "c".',
            $this->errors($this->tagsYaml()),
        );
    }

    public function testTagsOfDifferentRecordsWithTheSameSlugAreRejected(): void
    {
        $this->write('site/content/blog/a/tags.md', 'PHP 8');
        $this->write('site/content/blog/b/tags.md', 'php-8');

        self::assertSame(
            'Tag "php-8" in "blog/b/tags.md" collides with "PHP 8" in "blog/a/tags.md" (slug "php-8").',
            $this->errors($this->tagsYaml()),
        );
    }

    public function testValueDirectoryThatExistsInTheContentIsRejected(): void
    {
        $this->write('site/content/blog/a/tags.md', 'php');
        $this->write('site/content/tags/php/title.md', 'Handwritten');

        self::assertSame(
            'Directory "tags/php" is generated by collection "tags" and exists in the content root.',
            $this->errors($this->tagsYaml()),
        );
    }

    /**
     * A collection reads the field of every record as text: an image field with the same name
     * is a content error, not tags made of the bytes of a picture (docs/spec.md, section 33).
     */
    public function testAnImageFieldIsNotAValueField(): void
    {
        $this->write('site/content/blog/a/cover.jpg', 'jpeg');

        $yaml = <<<'YAML'
            collections:
              tags:
                source: /blog/*
                field: cover
            routes:
              - path: /**
                blocks:
                  - { name: body }
              - path: /tags/*
                collection: tags
                blocks:
                  - { name: posts, collection: tags, repeat: all }
            YAML;

        self::assertSame(
            'Collection "tags": field "cover" in "blog/a/cover.jpg" is an image, not a value field.',
            $this->errors($yaml),
        );
    }

    private function tree(): SiteTree
    {
        return $this->load($this->tagsYaml());
    }

    private function load(string $yaml): SiteTree
    {
        $this->directory('site/content');

        return (new SiteTreeLoader($this->config()))->load($this->schema($yaml));
    }

    private function errors(string $yaml): string
    {
        try {
            $this->load($yaml);
        } catch (ForkGenException $error) {
            return $error->getMessage();
        }

        self::fail('Expected a ForkGenException.');
    }

    private function tagsYaml(): string
    {
        return <<<'YAML'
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
    }

    private function archiveYaml(string $path, string $group): string
    {
        return <<<YAML
            collections:
              archive:
                source: /blog/*
                field: date
                group: {$group}
            routes:
              - path: /**
                blocks:
                  - { name: body }
              - path: {$path}
                collection: archive
                blocks:
                  - { name: posts, collection: archive, repeat: all }
            YAML;
    }

    private function record(string $relative, string $file, string $mtime): ContentDirectory
    {
        return new ContentDirectory(
            relative: $relative,
            source: dirname($file),
            service: false,
            fields: ['tags' => new FieldFile('tags', $file, FieldFile::FORMAT_TEXT)],
            assets: [],
            mtime: $mtime,
        );
    }

    private function schema(string $yaml): Schema
    {
        $this->write('site/routes.yaml', $yaml);

        return (new SchemaLoader($this->config()))->load();
    }

    private function config(): SiteConfig
    {
        if (!is_file($this->path('site/config.php'))) {
            $this->directory('site/content');
            $this->directory('site/templates');
            $this->write('site/config.php', <<<'PHP'
                <?php

                return [
                    'content_dir' => __DIR__ . '/content',
                    'templates_dir' => __DIR__ . '/templates',
                    'output_dir' => __DIR__ . '/build',
                ];
                PHP);
        }

        return SiteConfig::fromFile($this->path('site/config.php'));
    }

    private function contentDir(): string
    {
        return $this->path('site/content');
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
