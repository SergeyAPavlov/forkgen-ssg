<?php

declare(strict_types=1);

namespace ForkGen\Tests\Gallery;

use ForkGen\Exceptions\ForkGenException;
use ForkGen\Gallery\Exif;
use ForkGen\Tests\Support\TempDirectory;
use PHPUnit\Framework\TestCase;

final class ExifTest extends TestCase
{
    use TempDirectory;

    protected function tearDown(): void
    {
        $this->cleanupTemporaryDirectory();
    }

    /**
     * exif_read_data() nests tags in sections (IFD0, EXIF, ...); the plan names a tag alone,
     * so the sections are flattened and the first value of a repeated tag wins.
     */
    public function testFlattenMergesSectionsAndKeepsScalars(): void
    {
        $tags = Exif::flatten([
            'FileName' => 'a.jpg',
            'IFD0' => ['Make' => 'ForkCam', 'Orientation' => 6],
            'EXIF' => ['DateTimeOriginal' => '2026:05:01 12:30:00', 'Make' => 'Other'],
            'THUMBNAIL' => ['JPEGInterchangeFormat' => 100],
            'COMPUTED' => ['ApertureFNumber' => 'f/2.8', 'SomeList' => [1, 2]],
            'Numeric' => 7,
        ]);

        self::assertSame('ForkCam', $tags['Make']);
        self::assertSame('6', $tags['Orientation']);
        self::assertSame('2026:05:01 12:30:00', $tags['DateTimeOriginal']);
        self::assertSame('f/2.8', $tags['ApertureFNumber']);
        self::assertSame('100', $tags['JPEGInterchangeFormat']);
        self::assertArrayNotHasKey('SomeList', $tags);
        self::assertSame('7', $tags['Numeric']);
    }

    /**
     * "format: date" turns the EXIF date "YYYY:MM:DD HH:MM:SS" into the "YYYY-MM-DD" form the
     * sort key "date" compares (section 9.3); an ISO date passes as is, anything else is an
     * explicit error.
     */
    public function testDateBecomesTheIsoDay(): void
    {
        self::assertSame('2026-05-01', Exif::date('2026:05:01 12:30:00'));
        self::assertSame('2026-05-01', Exif::date('2026-05-01'));
        self::assertSame('2026-05-01', Exif::date(' 2026-05-01T10:00:00Z '));
    }

    public function testDateRejectsANonDate(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Value "not a date" is not a date');

        Exif::date('not a date');
    }

    public function testDateRejectsAnImpossibleDay(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Value "2026:02:30 00:00:00" is not a date');

        Exif::date('2026:02:30 00:00:00');
    }

    /**
     * Without the "exif" extension the reader fails with a message instead of returning no
     * tags, so a plan with "exif.Tag" or "order: exif" never silently produces empty values.
     */
    public function testReadRequiresTheExtension(): void
    {
        if (Exif::available()) {
            self::markTestSkipped('The "exif" extension is loaded.');
        }

        $file = $this->write('photo.jpg', 'not a picture');

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Reading EXIF tags requires the "exif" extension.');

        Exif::read($file);
    }

    public function testOrientationIsOneWithoutTheExtension(): void
    {
        if (Exif::available()) {
            self::markTestSkipped('The "exif" extension is loaded.');
        }

        self::assertSame(1, Exif::orientation($this->write('photo.jpg', 'not a picture')));
    }
}
