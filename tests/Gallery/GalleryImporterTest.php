<?php

declare(strict_types=1);

namespace ForkGen\Tests\Gallery;

use ForkGen\Exceptions\ForkGenException;
use ForkGen\Gallery\GalleryImporter;
use ForkGen\Gallery\ImportReport;
use ForkGen\Gallery\PlanLoader;
use ForkGen\Tests\Support\TempDirectory;
use PHPUnit\Framework\TestCase;

/**
 * The gallery importer with the fake driver (docs/spec.md, section 34): the layouts
 * "frames", "album" and "fields", ordering, skip, parse groups, sidecars, the description,
 * "validate then write" and the output collisions.
 */
final class GalleryImporterTest extends TestCase
{
    use TempDirectory;

    protected function tearDown(): void
    {
        $this->cleanupTemporaryDirectory();
    }

    public function testFramesLayoutWritesImageThumbsFieldsAndAlt(): void
    {
        $this->write('import/photos/a.jpg', '40x20');
        $this->write('import/photos/b.jpg', '20x10');
        $this->write('import/photos/thumb-a.jpg', '10x10');
        $this->write('import/photos/notes.txt', 'not a picture');

        $report = $this->import(<<<'YAML'
            source: photos
            target: ../content/blog/hello
            layout: frames
            order: name
            skip: '^thumb'
            image: { name: cover, resize: { max_width: 10, max_height: 10, quality: 70 } }
            thumbs:
              - { name: thumb, size: 8, quality: 60 }
            fields:
              - { name: date, from: '2026-05-01' }
              - { name: num, from: '{n:02}' }
            alt: 'Frame {n}'
            YAML);

        self::assertSame(2, $report->frames);
        self::assertSame('fake', $report->driver);
        self::assertSame(['thumb-a.jpg'], $report->skipped);
        self::assertSame([
            'frame-01/alt.md',
            'frame-01/cover.jpg',
            'frame-01/date.txt',
            'frame-01/num.txt',
            'frame-01/thumb.jpg',
            'frame-02/alt.md',
            'frame-02/cover.jpg',
            'frame-02/date.txt',
            'frame-02/num.txt',
            'frame-02/thumb.jpg',
        ], $report->files);

        self::assertSame('40x20|jpg|10x5|70|#ffffff', $this->file('content/blog/hello/frame-01/cover.jpg'));
        self::assertSame('40x20|jpg|8x4|60|#ffffff', $this->file('content/blog/hello/frame-01/thumb.jpg'));
        self::assertSame("2026-05-01\n", $this->file('content/blog/hello/frame-01/date.txt'));
        self::assertSame("01\n", $this->file('content/blog/hello/frame-01/num.txt'));
        self::assertSame("Frame 1\n", $this->file('content/blog/hello/frame-01/alt.md'));
        self::assertSame("02\n", $this->file('content/blog/hello/frame-02/num.txt'));
        self::assertSame("Frame 2\n", $this->file('content/blog/hello/frame-02/alt.md'));
        self::assertFileDoesNotExist($this->path('content/blog/hello/frame-01/thumb-a.jpg'));

        $lines = $report->lines();

        self::assertSame(
            'Imported 2 frame(s), 10 file(s) into "../content/blog/hello" (driver: fake).',
            $lines[0],
        );
        self::assertContains('skipped:', $lines);
        self::assertContains('  thumb-a.jpg (skip)', $lines);
        self::assertSame('- name: photos', $report->routes[1]);
    }

    public function testAlbumLayoutWritesCoverTitleDateAndFrames(): void
    {
        $this->write('import/photos/2026-05-02_sea.jpg', '30x20');
        $this->write('import/photos/2026-05-02_sea.txt', "Sea text\r\n");
        $this->write('import/photos/2026-05-01_eda.jpg', '30x20');
        $this->write('import/photos/2026-05-01_eda.md', "Eda *text*\n");

        $report = $this->import(<<<'YAML'
            source: photos
            target: ../content/gallery/eda
            layout: album
            parse: '^(?<date>\d{4}-\d{2}-\d{2})_(?<slug>[^.]+)$'
            image: { name: cover, resize: { max_width: 20, max_height: 20 } }
            fields:
              - { name: date, from: 'name.date', format: date }
              - { name: caption, from: sidecar }
            alt: sidecar
            album:
              cover: 2
              cover_resize: { max_width: 20, max_height: 10, quality: 75 }
              title: Eda
              date: min
            YAML);

        self::assertSame(2, $report->frames);
        self::assertSame([
            'cover.jpg',
            'date.txt',
            'frame-01/alt.md',
            'frame-01/caption.md',
            'frame-01/cover.jpg',
            'frame-01/date.txt',
            'frame-02/alt.md',
            'frame-02/caption.txt',
            'frame-02/cover.jpg',
            'frame-02/date.txt',
            'title.md',
        ], $report->files);

        self::assertSame('30x20|jpg|15x10|75|#ffffff', $this->file('content/gallery/eda/cover.jpg'));
        self::assertSame("Eda\n", $this->file('content/gallery/eda/title.md'));
        self::assertSame("2026-05-01\n", $this->file('content/gallery/eda/date.txt'));
        self::assertSame("Eda *text*\n", $this->file('content/gallery/eda/frame-01/caption.md'));
        self::assertSame("Eda *text*\n", $this->file('content/gallery/eda/frame-01/alt.md'));
        self::assertSame("Sea text\n", $this->file('content/gallery/eda/frame-02/caption.txt'));
        self::assertSame("Sea text\n", $this->file('content/gallery/eda/frame-02/alt.md'));
        self::assertSame("2026-05-02\n", $this->file('content/gallery/eda/frame-02/date.txt'));

        $routes = implode("\n", $report->routes);

        self::assertStringContainsString('gallery-teaser:', $routes);
        self::assertStringContainsString('  - path: /gallery', $routes);
        self::assertStringContainsString('  - path: /gallery/*', $routes);
    }

    public function testFieldsLayoutWritesNamesFromTheSlugAndTheNumber(): void
    {
        $this->write('import/photos/pic.png', '20x10');
        $this->write('import/photos/pic.md', "Sidecar caption\n");

        $report = $this->import(<<<'YAML'
            source: photos
            target: ../content/about
            layout: fields
            parse: '^(?<slug>[^.]+)$'
            image: { name: '{slug}', format: keep }
            thumbs:
              - { name: '{slug}-thumb', size: 10 }
            fields:
              - { name: caption, from: sidecar }
              - { name: note, from: 'frame {n:02}' }
            alt: 'Alt {n}'
            YAML);

        self::assertSame(['alt.md', 'caption.md', 'note.txt', 'pic-thumb.png', 'pic.png'], $report->files);
        self::assertSame('20x10|png|20x10|82|#ffffff', $this->file('content/about/pic.png'));
        self::assertSame('20x10|png|10x5|80|#ffffff', $this->file('content/about/pic-thumb.png'));
        self::assertSame("Sidecar caption\n", $this->file('content/about/caption.md'));
        self::assertSame("frame 01\n", $this->file('content/about/note.txt'));
        self::assertSame("Alt 1\n", $this->file('content/about/alt.md'));
        self::assertStringContainsString('# The files are fields of the target page', $report->routes[0]);
    }

    /**
     * --dry-run lists the files and writes nothing, not even the target directory.
     */
    public function testDryRunWritesNothing(): void
    {
        $this->write('import/photos/a.jpg', '10x10');

        $report = $this->import(
            "source: photos\ntarget: ../content/blog/hello\nlayout: frames\n",
            dryRun: true,
        );

        self::assertTrue($report->dryRun);
        self::assertSame(['frame-01/cover.jpg'], $report->files);
        self::assertStringStartsWith('Dry run: 1 frame(s), 1 file(s) would be written', $report->lines()[0]);
        self::assertContains('would write:', $report->lines());
        self::assertDirectoryDoesNotExist($this->path('content/blog/hello'));
    }

    /**
     * A non-empty target is refused without --force (nothing is written and nothing is
     * deleted); --force overwrites the files of the plan and leaves other files alone. The
     * same driver gives the same bytes on a repeated import.
     */
    public function testNonEmptyTargetIsRefusedWithoutForce(): void
    {
        $this->write('import/photos/a.jpg', '10x10');
        $this->write('content/blog/hello/keep.md', 'Keep me');
        $yaml = "source: photos\ntarget: ../content/blog/hello\nlayout: frames\n";

        $this->assertImportFails($yaml, 'Target directory "../content/blog/hello" is not empty.');

        $report = $this->import($yaml, force: true);

        self::assertSame(['frame-01/cover.jpg'], $report->files);
        self::assertSame('10x10|jpg|10x10|82|#ffffff', $this->file('content/blog/hello/frame-01/cover.jpg'));
        self::assertSame('Keep me', $this->file('content/blog/hello/keep.md'));

        $first = $this->file('content/blog/hello/frame-01/cover.jpg');

        $this->import($yaml, force: true);

        self::assertSame($first, $this->file('content/blog/hello/frame-01/cover.jpg'));
    }

    /**
     * Everything is validated before the first byte is written: a broken picture fails the
     * import without creating the target directory.
     */
    public function testValidationHappensBeforeWriting(): void
    {
        $this->write('import/photos/a.jpg', '10x10');
        $this->write('import/photos/b.jpg', 'not a picture');

        $this->assertImportFails(
            "source: photos\ntarget: ../content/blog/hello\nlayout: frames\n",
            'is not a readable image file.',
        );
        self::assertDirectoryDoesNotExist($this->path('content/blog/hello'));
    }

    /**
     * "order: mtime" takes the older file first; ties fall back to the natural name order.
     */
    public function testOrderByMtime(): void
    {
        $newer = $this->write('import/photos/a.jpg', '10x10');
        $older = $this->write('import/photos/b.jpg', '20x20');
        touch($newer, 2_000_000_200);
        touch($older, 2_000_000_100);

        $this->import("source: photos\ntarget: ../content/blog/hello\nlayout: frames\norder: mtime\n");

        self::assertSame('20x20|jpg|20x20|82|#ffffff', $this->file('content/blog/hello/frame-01/cover.jpg'));
        self::assertSame('10x10|jpg|10x10|82|#ffffff', $this->file('content/blog/hello/frame-02/cover.jpg'));
    }

    public function testOutputCollisionIsReported(): void
    {
        $this->write('import/photos/a.jpg', '10x10');

        $this->assertImportFails(
            "source: photos\ntarget: ../content/blog/hello\nlayout: frames\nimage: { name: thumb }\n"
                . "thumbs:\n  - { name: thumb, size: 10 }\n",
            'Output collision: "frame-01/thumb.jpg" in plan',
        );
    }

    public function testImageThatDoesNotMatchParseIsReported(): void
    {
        $this->write('import/photos/photo.jpg', '10x10');

        $this->assertImportFails(
            "source: photos\ntarget: ../content/blog/hello\nlayout: frames\nparse: '^(?<date>\\d{4})$'\n",
            'Image "photo.jpg" does not match the "parse" regex of plan',
        );
    }

    /**
     * A "sidecar" field without a sidecar is an error, two sidecars of one picture are
     * ambiguous, and "alt: sidecar" simply writes no alt.md when there is no sidecar.
     */
    public function testSidecarRules(): void
    {
        $this->write('import/photos/a.jpg', '10x10');

        $this->assertImportFails(
            "source: photos\ntarget: ../content/blog/hello\nlayout: frames\n"
                . "fields:\n  - { name: caption, from: sidecar }\n",
            'Sidecar for "a.jpg" was not found',
        );

        $report = $this->import("source: photos\ntarget: ../content/blog/hello\nlayout: frames\nalt: sidecar\n");
        self::assertSame(['frame-01/cover.jpg'], $report->files);

        $this->write('import/photos/a.md', 'Markdown');
        $this->write('import/photos/a.txt', 'Text');

        $this->assertImportFails(
            "source: photos\ntarget: ../content/blog/other\nlayout: frames\nalt: sidecar\n",
            'Ambiguous sidecar for "a.jpg"',
        );
    }

    public function testResolvedNameMustBeAFieldName(): void
    {
        $this->write('import/photos/Photo.jpg', '10x10');

        $this->assertImportFails(
            "source: photos\ntarget: ../content/about\nlayout: fields\nparse: '^(?<slug>[^.]+)$'\nimage: { name: '{slug}' }\n",
            'Name "Photo" of plan',
        );
    }

    public function testAlbumCoverFrameMustExist(): void
    {
        $this->write('import/photos/a.jpg', '10x10');

        $this->assertImportFails(
            "source: photos\ntarget: ../content/gallery/eda\nlayout: album\nalbum: { cover: 3 }\n",
            'Album cover frame 3 is out of range (1..1) in plan',
        );
    }

    private function import(string $yaml, bool $force = false, bool $dryRun = false): ImportReport
    {
        $file = $this->write('import/plan.yaml', $yaml);

        return (new GalleryImporter(new FakeDriver()))->import(PlanLoader::load($file), $force, $dryRun);
    }

    private function assertImportFails(string $yaml, string $message): void
    {
        try {
            $this->import($yaml);
        } catch (ForkGenException $error) {
            self::assertStringContainsString($message, $error->getMessage());

            return;
        }

        self::fail('The import was expected to fail.');
    }

    private function file(string $relative): string
    {
        $file = $this->path($relative);
        self::assertFileExists($file);

        return (string) file_get_contents($file);
    }

    private function path(string $relative): string
    {
        return $this->temporaryDirectory() . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
    }
}
