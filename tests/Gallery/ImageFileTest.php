<?php

declare(strict_types=1);

namespace ForkGen\Tests\Gallery;

use ForkGen\Exceptions\ForkGenException;
use ForkGen\Gallery\DriverFactory;
use ForkGen\Gallery\ImageFile;
use PHPUnit\Framework\TestCase;

final class ImageFileTest extends TestCase
{
    public function testImageExtensionIsCaseInsensitive(): void
    {
        self::assertTrue(ImageFile::isImage('photo.JPG'));
        self::assertTrue(ImageFile::isImage('photo.jpeg'));
        self::assertTrue(ImageFile::isImage('photo.webp'));
        self::assertFalse(ImageFile::isImage('photo.svg'));
        self::assertFalse(ImageFile::isImage('photo.txt'));
        self::assertFalse(ImageFile::isImage('photo'));
    }

    /**
     * "format: jpg" always writes ".jpg"; "format: keep" keeps the source extension, so a
     * ".jpeg" source stays ".jpeg" and a WebP stays WebP.
     */
    public function testExtensionFollowsTheFormat(): void
    {
        self::assertSame('jpg', ImageFile::extension('photo.jpeg', 'jpg'));
        self::assertSame('jpeg', ImageFile::extension('photo.JPEG', 'keep'));
        self::assertSame('webp', ImageFile::extension('photo.webp', 'keep'));
    }

    /**
     * Resizing fits the picture into the box without upscaling (section 34).
     */
    public function testFitKeepsTheAspectAndNeverUpscales(): void
    {
        self::assertSame([4000, 3000], ImageFile::fit(4000, 3000, null, null));
        self::assertSame([4000, 3000], ImageFile::fit(4000, 3000, 5000, 5000));
        self::assertSame([1600, 1200], ImageFile::fit(4000, 3000, 1600, 1600));
        self::assertSame([800, 600], ImageFile::fit(4000, 3000, null, 600));
        self::assertSame([1, 1], ImageFile::fit(1, 1, 1, 1));
    }

    public function testRgbAcceptsShortAndLongHex(): void
    {
        self::assertSame([255, 255, 255], ImageFile::rgb('#fff'));
        self::assertSame([16, 32, 48], ImageFile::rgb('#102030'));
        self::assertSame([0, 0, 0], ImageFile::rgb('#000000'));
    }

    public function testUnknownDriverIsRejected(): void
    {
        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Unknown image driver "vips" (known: auto, gd, imagick).');

        DriverFactory::create('vips');
    }

    public function testMissingDriverExtensionIsReported(): void
    {
        if (extension_loaded('gd')) {
            self::markTestSkipped('The "gd" extension is loaded.');
        }

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Image driver "gd" requires the "gd" extension.');

        DriverFactory::create('gd');
    }

    public function testMissingImagickExtensionIsReported(): void
    {
        if (extension_loaded('imagick')) {
            self::markTestSkipped('The "imagick" extension is loaded.');
        }

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('Image driver "imagick" requires the "imagick" extension.');

        DriverFactory::create('imagick');
    }

    public function testAutoWithoutAnyExtensionIsReported(): void
    {
        if (extension_loaded('gd') || extension_loaded('imagick')) {
            self::markTestSkipped('An image extension is loaded.');
        }

        $this->expectException(ForkGenException::class);
        $this->expectExceptionMessage('No image driver is available: install the "imagick" or "gd" extension.');

        DriverFactory::create('auto');
    }
}
