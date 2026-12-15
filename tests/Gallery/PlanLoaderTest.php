<?php

declare(strict_types=1);

namespace ForkGen\Tests\Gallery;

use ForkGen\Exceptions\ForkGenException;
use ForkGen\Gallery\Plan;
use ForkGen\Gallery\PlanLoader;
use ForkGen\Tests\Support\TempDirectory;
use PHPUnit\Framework\TestCase;

/**
 * Parsing and validation of gallery plans (docs/spec.md, section 34): unknown keys, wrong
 * types, broken regexes, placeholders, album rules and the checks of source and target.
 */
final class PlanLoaderTest extends TestCase
{
    use TempDirectory;

    protected function tearDown(): void
    {
        $this->cleanupTemporaryDirectory();
    }

    public function testLoadsAFullAlbumPlan(): void
    {
        $this->write('import/photos/photo.jpg', '40x20');

        $plan = $this->load(<<<'YAML'
            source: photos
            target: ../content/gallery/eda
            layout: album
            order: exif
            skip: '^\.|thumb'
            parse: '^(?<date>\d{4}-\d{2}-\d{2})_(?<slug>[^.]+)$'
            image:
              name: cover
              resize: { max_width: 1600, max_height: 1200, quality: 80 }
              format: keep
              background: '#ffffff'
            thumbs:
              - { name: thumb, size: 480, quality: 70 }
            fields:
              - { name: date, from: 'exif.DateTimeOriginal', format: date }
              - { name: caption, from: sidecar }
              - { name: title, from: 'name.slug' }
              - { name: num, from: '{n:02}' }
            alt: sidecar
            album:
              cover: first
              cover_resize: { max_width: 800, quality: 75 }
              title: Эда
              date: min
            YAML);

        self::assertSame('album', $plan->layout);
        self::assertSame('exif', $plan->order);
        self::assertSame('cover', $plan->imageName);
        self::assertSame(1600, $plan->maxWidth);
        self::assertSame(1200, $plan->maxHeight);
        self::assertSame(80, $plan->quality);
        self::assertSame('keep', $plan->imageFormat);
        self::assertSame('#ffffff', $plan->background);
        self::assertSame([['name' => 'thumb', 'size' => 480, 'quality' => 70]], $plan->thumbs);
        self::assertSame([
            ['name' => 'date', 'from' => 'exif.DateTimeOriginal', 'format' => 'date'],
            ['name' => 'caption', 'from' => 'sidecar', 'format' => 'raw'],
            ['name' => 'title', 'from' => 'name.slug', 'format' => 'raw'],
            ['name' => 'num', 'from' => '{n:02}', 'format' => 'raw'],
        ], $plan->fields);
        self::assertSame('sidecar', $plan->alt);
        self::assertSame(1, $plan->albumCover);
        self::assertSame(800, $plan->coverMaxWidth);
        self::assertNull($plan->coverMaxHeight);
        self::assertSame(75, $plan->coverQuality);
        self::assertSame('Эда', $plan->albumTitle);
        self::assertSame('min', $plan->albumDate);
        self::assertSame([$this->path('import/photos')], $plan->sources);
        self::assertSame($this->path('content/gallery/eda'), $plan->target);
        self::assertSame('../content/gallery/eda', $plan->targetLabel);

        self::assertNotNull($plan->skip);
        self::assertSame(1, preg_match($plan->skip, '.hidden'));
        self::assertSame(0, preg_match($plan->skip, 'photo.jpg'));
        self::assertNotNull($plan->parse);
        self::assertSame(1, preg_match($plan->parse, '2026-05-01_eda', $matches));
        self::assertSame('eda', $matches['slug']);
    }

    public function testDefaultsOfAMinimalFramesPlan(): void
    {
        $this->write('import/photos/a.jpg', '10x10');

        $plan = $this->load("source: photos\ntarget: ../content/blog/hello\nlayout: frames\n");

        self::assertSame('name', $plan->order);
        self::assertSame('cover', $plan->imageName);
        self::assertNull($plan->maxWidth);
        self::assertNull($plan->maxHeight);
        self::assertSame(82, $plan->quality);
        self::assertSame('jpg', $plan->imageFormat);
        self::assertSame('#ffffff', $plan->background);
        self::assertSame([], $plan->thumbs);
        self::assertSame([], $plan->fields);
        self::assertNull($plan->alt);
        self::assertNull($plan->albumCover);
        self::assertNull($plan->albumTitle);
        self::assertNull($plan->albumDate);
    }

    public function testSourceMayBeAListOfDirectories(): void
    {
        $this->write('import/a/one.jpg', '10x10');
        $this->write('import/b/two.jpg', '10x10');

        $plan = $this->load("source: [a, b]\ntarget: ../content/gallery/eda\nlayout: frames\n");

        self::assertSame([$this->path('import/a'), $this->path('import/b')], $plan->sources);
    }

    public function testUnknownKeyIsRejected(): void
    {
        $this->write('import/photos/a.jpg', '10x10');

        $message = $this->message("sorce: photos\nsource: photos\ntarget: ../content/gallery/eda\nlayout: frames\n");

        self::assertStringContainsString('Unknown key "sorce" in plan "', $message);
        self::assertStringContainsString(
            '(known: album, alt, fields, image, layout, order, parse, skip, source, target, thumbs).',
            $message,
        );
    }

    public function testMissingRequiredKeyIsRejected(): void
    {
        $this->write('import/photos/a.jpg', '10x10');

        self::assertStringContainsString(
            'requires "layout".',
            $this->message("source: photos\ntarget: ../content/gallery/eda\n"),
        );
    }

    public function testWrongTypesAreRejected(): void
    {
        $this->write('import/photos/a.jpg', '10x10');
        $base = "source: photos\ntarget: ../content/gallery/eda\n";

        self::assertStringContainsString('Key "layout" in plan', $this->message($base . "layout: wide\n"));
        self::assertStringContainsString('Key "order" in plan', $this->message($base . "layout: frames\norder: size\n"));
        self::assertStringContainsString('Key "thumbs" in plan', $this->message($base . "layout: frames\nthumbs: { name: thumb }\n"));
        self::assertStringContainsString(
            'Unknown key "height" in "thumbs[1]" of plan',
            $this->message($base . "layout: frames\nthumbs:\n  - { name: thumb, size: 100, height: 50 }\n"),
        );
        self::assertStringContainsString(
            'Key "thumbs[1].size" in plan',
            $this->message($base . "layout: frames\nthumbs:\n  - { name: thumb }\n"),
        );
        self::assertStringContainsString(
            'Key "image.resize" in plan',
            $this->message($base . "layout: frames\nimage: { resize: { quality: 80 } }\n"),
        );
        self::assertStringContainsString(
            'Key "image.background" in plan',
            $this->message($base . "layout: frames\nimage: { background: white }\n"),
        );
        self::assertStringContainsString(
            'Key "album.cover" in plan',
            $this->message($base . "layout: album\nalbum: { cover: last }\n"),
        );
    }

    public function testBrokenRegexIsRejected(): void
    {
        $this->write('import/photos/a.jpg', '10x10');
        $base = "source: photos\ntarget: ../content/gallery/eda\nlayout: frames\n";

        self::assertStringContainsString('Invalid "skip" regex in plan', $this->message($base . "skip: '('\n"));
        self::assertStringContainsString('Invalid "parse" regex in plan', $this->message($base . "parse: '['\n"));
        self::assertStringContainsString('The "parse" regex in plan', $this->message($base . "parse: '^a'\n"));
    }

    public function testPlaceholdersOfNamesAreValidated(): void
    {
        $this->write('import/photos/a.jpg', '10x10');
        $base = "source: photos\ntarget: ../content/gallery/eda\nlayout: fields\n";

        self::assertStringContainsString(
            'Unknown placeholder "{x}" in "image.name" of plan',
            $this->message($base . "image: { name: 'photo-{x}' }\n"),
        );
        self::assertStringContainsString(
            'Placeholder "{slug}" in "image.name" of plan',
            $this->message($base . "image: { name: 'photo-{slug}' }\n"),
        );
        self::assertStringContainsString(
            'Unclosed "{" in "image.name" of plan',
            $this->message($base . "image: { name: 'photo-{n' }\n"),
        );

        $this->write('import/photos/2026_a.jpg', '10x10');
        $plan = $this->load(
            $base . "parse: '^(?<date>\\d{4})_(?<slug>[^.]+)$'\n"
            . "image: { name: 'photo-{n:02}' }\nfields:\n  - { name: title, from: 'name.slug' }\n",
        );

        self::assertSame('photo-{n:02}', $plan->imageName);
    }

    public function testFieldSourceIsValidated(): void
    {
        $this->write('import/photos/a.jpg', '10x10');
        $base = "source: photos\ntarget: ../content/gallery/eda\nlayout: frames\n";

        self::assertStringContainsString(
            'Field "title" of plan',
            $this->message($base . "fields:\n  - { name: title, from: 'name.slug' }\n"),
        );
        self::assertStringContainsString(
            'The "parse" regex of plan',
            $this->message($base . "parse: '^(?<date>\\d{4})$'\nfields:\n  - { name: title, from: 'name.slug' }\n"),
        );
        self::assertStringContainsString(
            'has an empty EXIF tag',
            $this->message($base . "fields:\n  - { name: date, from: 'exif.' }\n"),
        );
        self::assertStringContainsString(
            'Field name "title" is used twice in plan',
            $this->message($base . "fields:\n  - { name: title, from: x }\n  - { name: title, from: y }\n"),
        );
    }

    public function testAlbumKeyBelongsToTheAlbumLayout(): void
    {
        $this->write('import/photos/a.jpg', '10x10');

        self::assertStringContainsString(
            'Key "album" is allowed only with "layout: album" in plan',
            $this->message("source: photos\ntarget: ../content/gallery/eda\nlayout: frames\nalbum: { title: Eda }\n"),
        );
    }

    public function testAlbumDateRequiresADateField(): void
    {
        $this->write('import/photos/a.jpg', '10x10');

        self::assertStringContainsString(
            'Key "album.date" in plan',
            $this->message("source: photos\ntarget: ../content/gallery/eda\nlayout: album\nalbum: { date: min }\n"),
        );
    }

    public function testSourceAndTargetAreChecked(): void
    {
        $this->write('import/photos/a.jpg', '10x10');

        self::assertStringContainsString(
            'Source directory "nope" does not exist.',
            $this->message("source: nope\ntarget: ../content/gallery/eda\nlayout: frames\n"),
        );
        self::assertStringContainsString(
            'Target directory name "Эда" is not valid',
            $this->message("source: photos\ntarget: ../content/gallery/Эда\nlayout: frames\n"),
        );

        $this->write('content/note.md', 'Note');

        self::assertStringContainsString(
            'Target directory "../content/gallery/eda" is inside source "../content".',
            $this->message("source: ../content\ntarget: ../content/gallery/eda\nlayout: frames\n"),
        );

        $this->write('import/file.txt', 'x');

        self::assertStringContainsString(
            'Target "file.txt" is a file, not a directory.',
            $this->message("source: photos\ntarget: file.txt\nlayout: frames\n"),
        );
    }

    public function testMissingPlanFileIsReported(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Plan file "missing.yaml" does not exist.');

        PlanLoader::load('missing.yaml');
    }

    public function testBrokenYamlIsReportedWithTheFile(): void
    {
        $this->write('import/plan.yaml', "source: [\n");

        self::assertStringContainsString('Cannot parse "', $this->message("source: [\n"));
    }

    /**
     * @throws ForkGenException when the plan is invalid
     */
    private function load(string $yaml): Plan
    {
        return PlanLoader::load($this->write('import/plan.yaml', $yaml));
    }

    private function message(string $yaml): string
    {
        try {
            $this->load($yaml);
        } catch (ForkGenException $error) {
            return $error->getMessage();
        }

        self::fail('The plan was expected to fail.');
    }

    private function path(string $relative): string
    {
        return $this->temporaryDirectory() . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
    }
}
