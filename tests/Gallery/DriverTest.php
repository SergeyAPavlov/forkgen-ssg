<?php

declare(strict_types=1);

namespace ForkGen\Tests\Gallery;

use ForkGen\Exceptions\ForkGenException;
use ForkGen\Gallery\DriverFactory;
use ForkGen\Gallery\Exif;
use ForkGen\Tests\Support\TempDirectory;
use PHPUnit\Framework\TestCase;

/**
 * The real drivers of the gallery loader (docs/spec.md, section 34). Every test skips when
 * the extension it needs is not loaded: the build and the rest of the suite stay free of
 * GD, Imagick and exif.
 */
final class DriverTest extends TestCase
{
    use TempDirectory;

    /** A 2x3 grayscale PNG: getimagesize() and GD read it without any other extension. */
    private const PNG_2X3 = 'iVBORw0KGgoAAAANSUhEUgAAAAIAAAADCAAAAACcgYFdAAAAC0lEQVR4nGNggAIAAAkAAftSuKkAAAAASUVORK5CYII=';

    private const JPEG_1X1 = '/9j/4AAQSkZJRgABAQEAYABgAAD/2wBDAAgGBgcGBQgHBwcJCQgKDBQNDAsLDBkSEw8UHRofHh0aHBwgJC4nICIsIxwcKDcpLDAxNDQ0Hyc5PTgyPC4zNDL/wAALCAABAAEBAREA/8QAFAABAAAAAAAAAAAAAAAAAAAACf/EABQQAQAAAAAAAAAAAAAAAAAAAAD/2gAIAQEAAD8AKp//2Q==';

    protected function tearDown(): void
    {
        $this->cleanupTemporaryDirectory();
    }

    public function testGdReadsAndRendersARealPng(): void
    {
        if (!extension_loaded('gd')) {
            self::markTestSkipped('The "gd" extension is not loaded.');
        }

        $file = $this->write('photo.png', (string) base64_decode(self::PNG_2X3, true));
        $driver = DriverFactory::create('gd');

        self::assertSame([2, 3], $driver->dimensions($file));

        $jpeg = $driver->render($file, null, null, 'jpg', 80, '#ffffff');

        self::assertSame([2, 3], [$jpeg['width'], $jpeg['height']]);
        self::assertStringStartsWith("\xFF\xD8", $jpeg['bytes']);

        // A 1x1 box: ImageFile::fit() scales by 1/3 and rounds both sides to one pixel. A 1x2 box
        // keeps the aspect: scale 1/2, round(2 * 1/2) = 1 and round(3 * 1/2) = 2.
        $thumb = $driver->render($file, 1, 1, 'jpg', 70, '#ffffff');

        self::assertSame([1, 1], [$thumb['width'], $thumb['height']]);

        $tall = $driver->render($file, 1, 2, 'jpg', 70, '#ffffff');

        self::assertSame([1, 2], [$tall['width'], $tall['height']]);

        $png = $driver->render($file, null, null, 'keep', 80, '#ffffff');

        self::assertStringStartsWith("\x89PNG", $png['bytes']);
    }

    public function testImagickReadsAndRendersARealJpeg(): void
    {
        if (!extension_loaded('imagick')) {
            self::markTestSkipped('The "imagick" extension is not loaded.');
        }

        $file = $this->write('photo.jpg', (string) base64_decode(self::JPEG_1X1, true));
        $driver = DriverFactory::create('imagick');

        self::assertSame([1, 1], $driver->dimensions($file));

        $jpeg = $driver->render($file, null, null, 'jpg', 80, '#ffffff');

        self::assertSame([1, 1], [$jpeg['width'], $jpeg['height']]);
        self::assertStringStartsWith("\xFF\xD8", $jpeg['bytes']);
    }

    public function testExifReadsARealJpeg(): void
    {
        if (!Exif::available()) {
            self::markTestSkipped('The "exif" extension is not loaded.');
        }

        $file = $this->write('photo.jpg', (string) base64_decode(self::JPEG_1X1, true));
        $tags = Exif::read($file);

        self::assertIsArray($tags);
        self::assertArrayHasKey('FileName', $tags);
    }

    public function testGdRejectsAFileThatIsNotAPicture(): void
    {
        if (!extension_loaded('gd')) {
            self::markTestSkipped('The "gd" extension is not loaded.');
        }

        $file = $this->write('photo.jpg', 'not a picture');

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('is not a readable image file.');

        DriverFactory::create('gd')->dimensions($file);
    }
}
